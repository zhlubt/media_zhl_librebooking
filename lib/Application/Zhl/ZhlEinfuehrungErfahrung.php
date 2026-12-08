<?php

/**
 * Wer ein Gerät schon kennt, braucht keine Einführung mehr.
 *
 * Bisher zählte für das Einführungs-Gate nur das Zertifikat (zhl_certificate). Wer ein Gerät schon
 * mehrfach ausgeliehen hatte, aber nie ein Zertifikat bekam (Ausleihen vor dem Einführungsmodul, oder
 * Einführung im Rahmen einer Buchung ohne Bestätigung), musste wieder eine Einführung buchen
 * (Fall 01.12.2026: DJI Mic zweimal 2025 ausgeliehen, Buchung ging nur mit Einführungstermin).
 *
 * Regel (Paul, 08.12.2026): Keine Einführung nötig, wenn der Nutzer
 *   (a) ein gültiges Zertifikat für das Gerät hat, oder
 *   (b) dasselbe Medium schon einmal ausgeliehen hat: eine eigene, nicht stornierte Reservierung
 *       (Status „angelegt" oder „wartet auf Genehmigung"), die bereits zu Ende ist und in der
 *       Tagesbestätigung nicht als „nicht abgeholt" markiert wurde.
 *
 * „Wartet auf Genehmigung" zählt mit (Tagesbestätigung, Paul 08.12.2026): Ausgegeben wird auch ohne
 * formale Genehmigung, 32 von 39 Abholterminen hingen an solchen Buchungen. Ob ein Gerät wirklich
 * abgeholt wurde, sagt seit dem 08.12.2026 die Tagesbestätigung (zhl_bestaetigung); alles davor gilt
 * als erfolgreich ausgeliehen.
 *
 * Bewusst „zu Ende" und nicht „begonnen": Eine gerade gespeicherte Buchung, deren Reservierung schon
 * heute früh beginnt, würde sich sonst selbst als frühere Ausleihe zählen (Codex-Review 08.12.2026:
 * die Paketbuchung prüft nach dem Speichern erneut und hätte die Einführungs-Nachbereitung verschluckt).
 *
 * „Dasselbe Medium" = dasselbe Gerät oder ein Gerät desselben Modells (Ressourcen-Attribut „Modell").
 * Ohne gepflegtes Modell gilt der Geräte-Typ. Eine Insta360 X3 macht also nicht erfahren für die X4,
 * DJI mic 2 aber für DJI mic 3.
 *
 * Eine Einführung über eine frühere Buchung ist in (b) enthalten: Sie hängt immer an einer Reservierung
 * desselben Geräts. Einführungen über eine Terminanfrage vergeben ohnehin ein Zertifikat (a).
 *
 * Das native Buchungsrecht (user_resource_permissions) bleibt davon unberührt.
 */
class ZhlEinfuehrungErfahrung
{
    /** Entspricht ReservationStatus::Created (als Zahl, weil der PDO-Pfad das Framework nicht lädt). */
    private const RESERVATION_CREATED = 1;

    /** Entspricht ReservationStatus::Pending. */
    private const RESERVATION_PENDING = 3;

    /** Attributkategorie „Ressource" (CustomAttributeCategory::RESOURCE). */
    private const ATTR_CATEGORY_RESOURCE = 4;

    /**
     * Pro Request zwischengespeichert, weil Pool- und Paketlogik die Prüfung je Kandidat aufrufen:
     * frühere Ausleihen je Nutzer und Medium-Schlüssel je Gerät. Zertifikate werden nicht
     * zwischengespeichert (eine Abfrage je Prüfung, wie vor dieser Regel).
     *
     * @var array<string,int[]>
     */
    private static array $pastCache = [];

    /** @var array<int,?string> resource_id => Medium-Schlüssel (null = keiner gepflegt) */
    private static array $keyCache = [];

    /** Nur für Tests: Zwischenspeicher leeren. */
    public static function ResetCache(): void
    {
        self::$pastCache = [];
        self::$keyCache = [];
    }

    /**
     * Ist für (Nutzer, Gerät) keine Einführung mehr nötig? LibreBooking-Datenbankschicht.
     */
    public static function IstErfahren($db, int $userId, int $rid): bool
    {
        return isset(self::ErfahreneGeraete($db, $userId, [$rid])[$rid]);
    }

    /**
     * @param int[]  $rids       zu prüfende Geräte
     * @param string $excludeRef Reservierung, die nicht als frühere Ausleihe zählt (die gerade angezeigte)
     * @return array<int,true>   resource_id => true für jedes Gerät ohne Einführungsbedarf
     */
    public static function ErfahreneGeraete($db, int $userId, array $rids, string $excludeRef = ''): array
    {
        $run = static function (string $sql, array $params) use ($db): array {
            $cmd = new AdHocCommand($sql);
            foreach ($params as $k => $v) {
                $cmd->AddParameter(new Parameter('@' . $k, $v));
            }
            $reader = $db->Query($cmd);
            $rows = [];
            while ($row = $reader->GetRow()) {
                $rows[] = $row;
            }
            $reader->Free();
            return $rows;
        };
        return self::load($run, $userId, $rids, $excludeRef);
    }

    /**
     * Wie ErfahreneGeraete, für Seiten mit eigener PDO-Verbindung.
     *
     * @param int[] $rids
     * @return array<int,true>
     */
    public static function ErfahreneGeraetePdo(PDO $pdo, int $userId, array $rids, string $excludeRef = ''): array
    {
        $run = static function (string $sql, array $params) use ($pdo): array {
            $st = $pdo->prepare(preg_replace('/@(\w+)/', ':$1', $sql));
            foreach ($params as $k => $v) {
                $st->bindValue(':' . $k, $v);
            }
            $st->execute();
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
        return self::load($run, $userId, $rids, $excludeRef);
    }

    /**
     * Reine Entscheidung, ohne Datenbank (testbar).
     *
     * @param int[]               $targetRids zu prüfende Geräte
     * @param int[]               $certRids   Geräte mit gültigem Zertifikat
     * @param int[]               $pastRids   Geräte früherer, begonnener Ausleihen
     * @param array<int,string>   $mediumKeys resource_id => Medium-Schlüssel (siehe MediumKey)
     * @return array<int,true>
     */
    public static function Entscheide(array $targetRids, array $certRids, array $pastRids, array $mediumKeys): array
    {
        $cert = array_fill_keys(array_map('intval', $certRids), true);
        $past = array_fill_keys(array_map('intval', $pastRids), true);
        $pastKeys = [];
        foreach (array_keys($past) as $prid) {
            $pastKeys[self::keyOf($prid, $mediumKeys)] = true;
        }
        $out = [];
        foreach ($targetRids as $rid) {
            $rid = (int)$rid;
            if (isset($cert[$rid]) || isset($past[$rid]) || isset($pastKeys[self::keyOf($rid, $mediumKeys)])) {
                $out[$rid] = true;
            }
        }
        return $out;
    }

    /**
     * Medium-Schlüssel eines Geräts: Modell, sonst Geräte-Typ, sonst null (dann zählt nur das Gerät selbst).
     */
    public static function MediumKey(?string $modell, ?string $typ): ?string
    {
        $m = mb_strtolower(trim((string)$modell));
        if ($m !== '') {
            return 'modell:' . $m;
        }
        $t = mb_strtolower(trim((string)$typ));
        return $t !== '' ? 'typ:' . $t : null;
    }

    /** @param array<int,string> $mediumKeys */
    private static function keyOf(int $rid, array $mediumKeys): string
    {
        return $mediumKeys[$rid] ?? ('geraet:' . $rid);
    }

    /**
     * @param callable(string,array):array $run
     * @param int[] $rids
     * @return array<int,true>
     */
    private static function load(callable $run, int $userId, array $rids, string $excludeRef): array
    {
        $rids = array_values(array_unique(array_filter(array_map('intval', $rids), static fn ($r) => $r > 0)));
        if ($userId <= 0 || empty($rids)) {
            return [];
        }
        $in = implode(',', $rids);

        $certRids = array_column($run(
            'SELECT resource_id FROM zhl_certificate WHERE user_id = @u AND resource_id IN (' . $in . ') '
            . 'AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())',
            ['u' => $userId]
        ), 'resource_id');
        if (count(array_unique(array_map('intval', $certRids))) === count($rids)) {
            return array_fill_keys($rids, true);
        }

        $cacheKey = $userId . '|' . $excludeRef;
        if (!isset(self::$pastCache[$cacheKey])) {
            self::$pastCache[$cacheKey] = array_map('intval', array_column($run(
                'SELECT DISTINCT rr.resource_id FROM reservation_series s '
                . 'JOIN reservation_instances i ON i.series_id = s.series_id '
                . 'JOIN reservation_resources rr ON rr.series_id = s.series_id '
                . 'WHERE s.owner_id = @u '
                . 'AND s.status_id IN (' . self::RESERVATION_CREATED . ', ' . self::RESERVATION_PENDING . ') '
                . 'AND i.end_date < UTC_TIMESTAMP() AND i.reference_number <> @ref '
                . "AND NOT EXISTS (SELECT 1 FROM zhl_bestaetigung b WHERE b.reference_number = i.reference_number "
                . "AND b.kind = 'pickup' AND b.outcome = 'nicht_abgeholt')",
                ['u' => $userId, 'ref' => $excludeRef]
            ), 'resource_id'));
        }
        $pastRids = self::$pastCache[$cacheKey];
        if (empty($pastRids)) {
            return self::Entscheide($rids, $certRids, [], []);
        }

        // Medium-Schlüssel nur für beteiligte Geräte (Ziel + frühere Ausleihen), die noch fehlen.
        $missing = array_values(array_diff(array_unique(array_merge($rids, $pastRids)), array_keys(self::$keyCache)));
        if (!empty($missing)) {
            $attrs = [];
            foreach ($run(
                'SELECT v.entity_id, a.display_label, v.attribute_value FROM custom_attribute_values v '
                . 'JOIN custom_attributes a ON a.custom_attribute_id = v.custom_attribute_id '
                . 'WHERE a.attribute_category = ' . self::ATTR_CATEGORY_RESOURCE . ' '
                . "AND a.display_label IN ('Modell', 'Geräte-Typ') AND v.entity_id IN (" . implode(',', $missing) . ')',
                []
            ) as $row) {
                $attrs[(int)$row['entity_id']][(string)$row['display_label']] = (string)$row['attribute_value'];
            }
            foreach ($missing as $mrid) {
                $a = $attrs[$mrid] ?? [];
                self::$keyCache[$mrid] = self::MediumKey($a['Modell'] ?? null, $a['Geräte-Typ'] ?? null);
            }
        }
        $keys = array_filter(self::$keyCache, static fn ($k) => $k !== null);
        return self::Entscheide($rids, $certRids, $pastRids, $keys);
    }
}
