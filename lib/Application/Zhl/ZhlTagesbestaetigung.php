<?php

/**
 * Tagesbestätigung der Übergaben (Paul, 08.12.2026).
 *
 * Bisher wusste das System fast nie, ob ein Gerät wirklich ausgegeben oder zurückgegeben wurde:
 * Abholungen waren 1 von 39 als erledigt markiert, Rückgaben 9 von 124. Deshalb bekommt die Person,
 * die den Übergabetermin hatte, jeden Werktag um 16 Uhr eine Mail (CC zhlmedien@) mit den offenen
 * Übergaben und bestätigt sie auf der Seite Web/zhl-bestaetigung.php:
 *
 *   Ausgabe:     persönlich übergeben | vor die Tür gestellt | nur einen Teil mitgenommen | nicht abgeholt
 *   Rückgabe:    zurück | fehlt
 *   Einführung:  gemacht | ausgefallen | nicht nötig
 *
 * Was als offen gilt (je Buchung, Räume ausgenommen, Status „angelegt" oder „wartet auf Genehmigung"):
 *   - Ausgabe:    fällig zum Abholtermin, sonst zum Einführungstermin („zusammen"), sonst zum Beginn
 *                 der Reservierung. Erledigt, wenn bestätigt, die Abholung schon „done" ist oder die
 *                 Rückgabe schon erledigt ist (wer zurückgibt, hat abgeholt).
 *   - Rückgabe:   fällig zum Rückgabetermin, sonst zum Ende der Reservierung. Erledigt, wenn bestätigt
 *                 oder die Rückgabe auf einem anderen Weg „done" ist (Rückgaben-Seite, Ablage-Prüfung,
 *                 Checkliste, „Ausleihe beenden"). Nicht gefragt, wenn „nicht abgeholt" bestätigt ist
 *                 oder die Abgabe am Ablageort gemeldet und dort in Prüfung ist. „Fehlt" bleibt offen.
 *   - Einführung: je Einführungstermin (gerätebezogen) zum Termin.
 * Nur Punkte, die nach dem Stichtag (zhl_settings.bestaetigung_ab) fällig wurden. Alles davor gilt als
 * erfolgreich (Paul: „bestätige alle ausleihen als erfolgreich ... bei null wieder anfangen").
 *
 * Empfänger je Punkt: die Terminplaner-Person des Termins (Rückgabe ohne eigenen Termin: die Person der
 * Ausgabe). Deren Adresse steht in zhl_tp_member.email (Terminplaner liefert keine Adressen). Ohne
 * Adresse geht der Punkt nur an das Team-Postfach.
 *
 * Zertifikat (Paul: „mach darauf aufbauend dann das zertifikat"):
 *   - Erfolgreiche Ausleihe = Reservierung zu Ende, nicht „nicht abgeholt", und Rückgabe „zurück" oder
 *     auf anderem Weg erledigt; vor dem Stichtag beendete Ausleihen zählen ohne Bestätigung.
 *     Jedes Gerät der Buchung mit Zertifikatstyp bringt der ausleihenden Person dieses Zertifikat.
 *     Räume (Abholung „nicht nötig", z. B. Videostudio) nie: deren Zertifikat kommt nur aus der Einführung.
 *   - Einführung „gemacht" oder „nicht nötig" vergibt das Zertifikat des Geräts sofort.
 *   - Jede Vergabe wird je (Buchung, Person, Zertifikatstyp) in zhl_cert_auto vermerkt und nur einmal
 *     gemacht. Entzieht das Team ein Zertifikat, kommt es erst mit der nächsten erfolgreichen Ausleihe
 *     wieder.
 *   - Neue Zertifikate ohne Ablauf (wie Altbestand und Terminanfrage). Ein noch gültiges, befristetes
 *     Zertifikat bleibt unverändert, ein abgelaufenes wird unbefristet erneuert.
 *
 * Bewusst ohne Framework-Abhängigkeit (nur PDO): Job, Seite und Migration nutzen dieselbe Klasse.
 */
class ZhlTagesbestaetigung
{
    public const KIND_PICKUP = 'pickup';
    public const KIND_RETURN = 'return';
    public const KIND_EINF = 'einf';

    public const OUT_PERSOENLICH = 'persoenlich';
    public const OUT_VOR_TUER = 'vor_tuer';
    public const OUT_TEILWEISE = 'teilweise';
    public const OUT_NICHT_ABGEHOLT = 'nicht_abgeholt';
    public const OUT_ZURUECK = 'zurueck';
    public const OUT_FEHLT = 'fehlt';
    public const OUT_GEMACHT = 'gemacht';
    public const OUT_AUSGEFALLEN = 'ausgefallen';
    public const OUT_NICHT_NOETIG = 'nicht_noetig';

    /** Mögliche Antworten je Art, in Anzeige-Reihenfolge. */
    public const OUTCOMES = [
        self::KIND_PICKUP => [
            self::OUT_PERSOENLICH => 'persönlich übergeben',
            self::OUT_VOR_TUER => 'vor die Tür gestellt',
            self::OUT_TEILWEISE => 'nur einen Teil mitgenommen',
            self::OUT_NICHT_ABGEHOLT => 'nicht abgeholt',
        ],
        self::KIND_RETURN => [
            self::OUT_ZURUECK => 'zurück',
            self::OUT_FEHLT => 'fehlt',
        ],
        self::KIND_EINF => [
            self::OUT_GEMACHT => 'gemacht',
            self::OUT_AUSGEFALLEN => 'ausgefallen',
            self::OUT_NICHT_NOETIG => 'nicht nötig',
        ],
    ];

    public const KIND_LABELS = [
        self::KIND_PICKUP => 'Ausgabe',
        self::KIND_RETURN => 'Rückgabe',
        self::KIND_EINF => 'Einführung',
    ];

    /** Ausgabe-Antworten, nach denen das Gerät bei der Person ist. */
    public const PICKUP_SUCCESS = [self::OUT_PERSOENLICH, self::OUT_VOR_TUER, self::OUT_TEILWEISE];

    /** Einführungs-Antworten, die das Zertifikat bringen. */
    public const EINF_GRANTS = [self::OUT_GEMACHT, self::OUT_NICHT_NOETIG];

    /** Diese Antwort hält den Punkt offen (erscheint weiter in Liste und Mail). */
    public const STILL_OPEN = [self::OUT_FEHLT];

    public const SETTING_CUTOFF = 'bestaetigung_ab';
    public const SETTING_MAIL_LAST = 'bestaetigung_mail_last';

    /** ReservationStatus::Created / ::Pending (Zahlen, weil hier kein Framework geladen ist). */
    private const STATUS_CREATED = 1;
    private const STATUS_PENDING = 3;

    /** zhl_uebergabe.abholung für Räume (Video-/Podcaststudio): keine Übergabe, keine Bestätigung. */
    private const ROOM_PICKUP_MODE = 'nicht_noetig';

    private const NOTE_MAX = 500;

    /** Stichtag (UTC 'Y-m-d H:i:s') oder null, solange die Migration nicht gelaufen ist. */
    public static function Cutoff(PDO $pdo): ?string
    {
        $st = $pdo->prepare('SELECT v FROM zhl_settings WHERE k = ? LIMIT 1');
        $st->execute([self::SETTING_CUTOFF]);
        $v = $st->fetchColumn();
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : null;
    }

    /** Ist diese Antwort für diese Art erlaubt? */
    public static function IsValidOutcome(string $kind, string $outcome): bool
    {
        return isset(self::OUTCOMES[$kind][$outcome]);
    }

    public static function OutcomeLabel(string $kind, string $outcome): string
    {
        return self::OUTCOMES[$kind][$outcome] ?? $outcome;
    }

    /**
     * Fälligkeit eines Punkts: erster gesetzter Zeitpunkt der Kandidaten (Termin vor Reservierung).
     *
     * @param array<int,?string> $candidates UTC-Zeitpunkte in Vorrang-Reihenfolge
     */
    public static function DueAt(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if ($c !== null && $c !== '') {
                return (string)$c;
            }
        }
        return null;
    }

    /**
     * Zuständige Terminplaner-Person: erste gesetzte ID der Kandidaten (eigener Termin vor Ausgabe
     * vor Einführung). 0 = niemand bekannt.
     *
     * @param array<int,int|string|null> $candidates
     */
    public static function StaffFor(array $candidates): int
    {
        foreach ($candidates as $c) {
            if ((int)$c > 0) {
                return (int)$c;
            }
        }
        return 0;
    }

    /** Liegt ein Punkt im Bestätigungsfenster (nach dem Stichtag, bis jetzt)? */
    public static function InWindow(?string $dueUtc, string $cutoffUtc, string $nowUtc): bool
    {
        return $dueUtc !== null && $dueUtc >= $cutoffUtc && $dueUtc <= $nowUtc;
    }

    /**
     * Punkte nach Empfänger gruppieren. Punkte ohne bekannte Adresse landen unter ''.
     *
     * @param array<int,array<string,mixed>> $items mit 'staffId'
     * @param array<int,array{name:?string,email:?string}> $members member_id => Person
     * @return array<string,array{name:string,items:array<int,array<string,mixed>>}> E-Mail (klein) => Gruppe
     */
    public static function GroupByRecipient(array $items, array $members): array
    {
        $out = [];
        foreach ($items as $it) {
            $sid = (int)($it['staffId'] ?? 0);
            $email = strtolower(trim((string)($members[$sid]['email'] ?? '')));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = '';
            }
            if (!isset($out[$email])) {
                $out[$email] = ['name' => $email !== '' ? (string)($members[$sid]['name'] ?? '') : '', 'items' => []];
            }
            $out[$email]['items'][] = $it;
        }
        return $out;
    }

    /**
     * Terminplaner-Personen mit Adresse (zhl_tp_member).
     *
     * @return array<int,array{name:?string,email:?string}>
     */
    public static function Members(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SELECT member_id, name, email FROM zhl_tp_member ORDER BY name') as $r) {
            $out[(int)$r['member_id']] = [
                'name' => trim((string)$r['name']) ?: null,
                'email' => trim((string)($r['email'] ?? '')) ?: null,
            ];
        }
        return $out;
    }

    /** Adresse einer Terminplaner-Person setzen ('' löscht). */
    public static function SetMemberEmail(PDO $pdo, int $memberId, string $email): bool
    {
        $email = trim($email);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $st = $pdo->prepare('UPDATE zhl_tp_member SET email = ? WHERE member_id = ?');
        $st->execute([$email !== '' ? mb_substr($email, 0, 190) : null, $memberId]);
        return true;
    }

    /**
     * Alle offenen Punkte bis jetzt, älteste zuerst.
     *
     * @return array<int,array<string,mixed>> je Punkt: key, kind, ref, resourceId, dueUtc, staffId, title,
     *         ownerId, ownerName, devices, missing (bool, „fehlt" bestätigt), note, returnMode, returnPlace,
     *         timed (bool: Zeit stammt aus einem Termin, nicht nur aus Beginn/Ende der Reservierung)
     */
    public static function OpenItems(PDO $pdo, ?string $nowUtc = null): array
    {
        $cutoff = self::Cutoff($pdo);
        if ($cutoff === null) {
            return [];
        }
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        $items = array_merge(
            self::openPickups($pdo, $cutoff, $now),
            self::openReturns($pdo, $cutoff, $now),
            self::openIntros($pdo, $cutoff, $now)
        );
        usort($items, static fn(array $a, array $b): int => [$a['dueUtc'], $a['ref'], $a['kind']] <=> [$b['dueUtc'], $b['ref'], $b['kind']]);
        return $items;
    }

    /** Gemeinsamer Teil: Reservierungen (angelegt/wartend), die keine Räume sind. */
    private static function loanSelect(): string
    {
        return 'SELECT ri.reference_number AS ref, ri.start_date, ri.end_date, rs.title, rs.owner_id,
                       TRIM(CONCAT(COALESCE(u.fname, \'\'), \' \', COALESCE(u.lname, \'\'))) AS owner_name,
                       (SELECT GROUP_CONCAT(r2.name ORDER BY rr2.resource_level_id, r2.name SEPARATOR \', \')
                          FROM reservation_resources rr2 JOIN resources r2 ON r2.resource_id = rr2.resource_id
                         WHERE rr2.series_id = rs.series_id) AS devices,
                       (SELECT h.scheduled_start_utc FROM zhl_booking_handover h
                         WHERE h.reference_number = ri.reference_number AND h.type = \'pickup\' AND h.status <> \'cancelled\'
                         ORDER BY h.scheduled_start_utc, h.id LIMIT 1) AS pickup_at,
                       (SELECT h.staff_member_id FROM zhl_booking_handover h
                         WHERE h.reference_number = ri.reference_number AND h.type = \'pickup\' AND h.status <> \'cancelled\'
                         ORDER BY h.scheduled_start_utc, h.id LIMIT 1) AS pickup_staff,
                       (SELECT COUNT(*) FROM zhl_booking_handover h
                         WHERE h.reference_number = ri.reference_number AND h.type = \'pickup\' AND h.status = \'done\') AS pickup_done,
                       (SELECT h.scheduled_start_utc FROM zhl_booking_handover h
                         WHERE h.reference_number = ri.reference_number AND h.type = \'einf\' AND h.status <> \'cancelled\'
                         ORDER BY h.scheduled_start_utc, h.id LIMIT 1) AS einf_at,
                       (SELECT h.staff_member_id FROM zhl_booking_handover h
                         WHERE h.reference_number = ri.reference_number AND h.type = \'einf\' AND h.status <> \'cancelled\'
                         ORDER BY h.scheduled_start_utc, h.id LIMIT 1) AS einf_staff
                  FROM reservation_instances ri
                  JOIN reservation_series rs ON rs.series_id = ri.series_id
                  LEFT JOIN users u ON u.user_id = rs.owner_id
                 WHERE rs.status_id IN (' . self::STATUS_CREATED . ', ' . self::STATUS_PENDING . ')
                   AND NOT EXISTS (SELECT 1 FROM reservation_resources rrx
                                     JOIN zhl_uebergabe uex ON uex.resource_id = rrx.resource_id
                                    WHERE rrx.series_id = rs.series_id AND uex.abholung = \'' . self::ROOM_PICKUP_MODE . '\')';
    }

    /** @return array<int,array<string,mixed>> */
    private static function openPickups(PDO $pdo, string $cutoff, string $now): array
    {
        // Vorfilter großzügig (Abholtermin kann vor dem Reservierungsbeginn liegen), genau in PHP.
        $st = $pdo->prepare(self::loanSelect() . '
                   AND ri.end_date >= ?
                   AND (ri.start_date <= DATE_ADD(?, INTERVAL 14 DAY)
                        OR EXISTS (SELECT 1 FROM zhl_booking_handover hw
                                    WHERE hw.reference_number = ri.reference_number AND hw.type IN (\'pickup\', \'einf\')
                                      AND hw.status <> \'cancelled\' AND hw.scheduled_start_utc <= ?))
                   AND NOT EXISTS (SELECT 1 FROM zhl_bestaetigung b
                                    WHERE b.reference_number = ri.reference_number AND b.kind = \'pickup\')
                   -- Schon zurück (auf irgendeinem Weg) heißt: wurde auch abgeholt.
                   AND NOT EXISTS (SELECT 1 FROM zhl_booking_handover hd
                                    WHERE hd.reference_number = ri.reference_number AND hd.type = \'return\' AND hd.status = \'done\')');
        $st->execute([$cutoff, $now, $now]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int)$r['pickup_done'] > 0) {
                continue;
            }
            $due = self::DueAt([$r['pickup_at'], $r['einf_at'], $r['start_date']]);
            if (!self::InWindow($due, $cutoff, $now)) {
                continue;
            }
            $it = self::item($r, self::KIND_PICKUP, 0, $due, self::StaffFor([$r['pickup_staff'], $r['einf_staff']]));
            $it['timed'] = ($r['pickup_at'] ?? null) !== null || ($r['einf_at'] ?? null) !== null;
            $out[] = $it;
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private static function openReturns(PDO $pdo, string $cutoff, string $now): array
    {
        $st = $pdo->prepare('SELECT x.*,
                       (SELECT h.scheduled_start_utc FROM zhl_booking_handover h
                         WHERE h.reference_number = x.ref AND h.type = \'return\' AND h.status <> \'cancelled\'
                         ORDER BY h.id DESC LIMIT 1) AS return_at,
                       (SELECT h.staff_member_id FROM zhl_booking_handover h
                         WHERE h.reference_number = x.ref AND h.type = \'return\' AND h.status <> \'cancelled\'
                         ORDER BY h.id DESC LIMIT 1) AS return_staff,
                       (SELECT h.return_mode FROM zhl_booking_handover h
                         WHERE h.reference_number = x.ref AND h.type = \'return\' AND h.status <> \'cancelled\'
                         ORDER BY h.id DESC LIMIT 1) AS return_mode,
                       (SELECT l.label FROM zhl_booking_handover h JOIN zhl_return_location l ON l.id = h.return_location_id
                         WHERE h.reference_number = x.ref AND h.type = \'return\' AND h.status <> \'cancelled\'
                         ORDER BY h.id DESC LIMIT 1) AS return_place,
                       b.outcome AS b_outcome, b.note AS b_note
                  FROM (' . self::loanSelect() . '
                   AND ri.start_date <= ?
                   AND (ri.end_date >= ?
                        OR EXISTS (SELECT 1 FROM zhl_booking_handover hw
                                    WHERE hw.reference_number = ri.reference_number AND hw.type = \'return\'
                                      AND hw.status <> \'cancelled\' AND hw.scheduled_start_utc >= ?))) x
                  LEFT JOIN zhl_bestaetigung b ON b.reference_number = x.ref AND b.kind = \'return\' AND b.resource_id = 0
                 WHERE (b.id IS NULL OR b.outcome IN (\'' . implode("','", self::STILL_OPEN) . '\'))
                   AND NOT EXISTS (SELECT 1 FROM zhl_booking_handover hd
                                    WHERE hd.reference_number = x.ref AND hd.type = \'return\' AND hd.status = \'done\')
                   AND NOT EXISTS (SELECT 1 FROM zhl_bestaetigung bp
                                    WHERE bp.reference_number = x.ref AND bp.kind = \'pickup\'
                                      AND bp.outcome = \'' . self::OUT_NICHT_ABGEHOLT . '\')
                   AND NOT EXISTS (SELECT 1 FROM zhl_self_return sr
                                    WHERE sr.reference_number = x.ref AND sr.status = \'reported\')');
        // Rückgabetermine können nach dem Reservierungsende liegen (Puffer): Vorfilter über das Ende
        // großzügig ab 60 Tage vor dem Stichtag oder mit Rückgabetermin nach dem Stichtag, genau in PHP.
        $st->execute([$now, gmdate('Y-m-d H:i:s', strtotime($cutoff . ' UTC') - 60 * 86400), $cutoff]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $due = self::DueAt([$r['return_at'], $r['end_date']]);
            if (!self::InWindow($due, $cutoff, $now)) {
                continue;
            }
            $it = self::item($r, self::KIND_RETURN, 0, $due,
                self::StaffFor([$r['return_staff'], $r['pickup_staff'], $r['einf_staff']]));
            $it['missing'] = ($r['b_outcome'] ?? null) === self::OUT_FEHLT;
            $it['note'] = (string)($r['b_note'] ?? '');
            $it['returnMode'] = (string)($r['return_mode'] ?? '');
            $it['returnPlace'] = (string)($r['return_place'] ?? '');
            // Ohne Termin/Ablage steht in der Rückgabe-Zeile nur das Reservierungsende.
            $it['timed'] = (int)($r['return_staff'] ?? 0) > 0 || in_array($it['returnMode'], ['termin', 'ablage'], true);
            $out[] = $it;
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private static function openIntros(PDO $pdo, string $cutoff, string $now): array
    {
        $st = $pdo->prepare('SELECT h.id AS handover_id, h.resource_id, h.scheduled_start_utc, h.staff_member_id,
                       x.*, r.name AS einf_device
                  FROM zhl_booking_handover h
                  JOIN (' . self::loanSelect() . ') x ON x.ref = h.reference_number
                  LEFT JOIN resources r ON r.resource_id = h.resource_id
                 WHERE h.type = \'einf\' AND h.status IN (\'requested\', \'confirmed\') AND h.resource_id IS NOT NULL
                   AND h.scheduled_start_utc >= ? AND h.scheduled_start_utc <= ?
                   AND NOT EXISTS (SELECT 1 FROM zhl_bestaetigung b
                                    WHERE b.reference_number = h.reference_number AND b.kind = \'einf\'
                                      AND b.resource_id = COALESCE(h.resource_id, 0))');
        $st->execute([$cutoff, $now]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $it = self::item($r, self::KIND_EINF, (int)($r['resource_id'] ?? 0), (string)$r['scheduled_start_utc'],
                (int)($r['staff_member_id'] ?? 0));
            if (($r['einf_device'] ?? '') !== '') {
                $it['devices'] = (string)$r['einf_device'];
            }
            $it['handoverId'] = (int)$r['handover_id'];
            $it['timed'] = true;
            $out[] = $it;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function item(array $r, string $kind, int $resourceId, string $due, int $staffId): array
    {
        return [
            'key' => self::ItemKey($kind, (string)$r['ref'], $resourceId),
            'kind' => $kind,
            'ref' => (string)$r['ref'],
            'resourceId' => $resourceId,
            'dueUtc' => $due,
            'staffId' => $staffId,
            'title' => (string)($r['title'] ?? ''),
            'ownerId' => (int)($r['owner_id'] ?? 0),
            'ownerName' => trim((string)($r['owner_name'] ?? '')),
            'devices' => (string)($r['devices'] ?? ''),
            'startUtc' => (string)($r['start_date'] ?? ''),
            'endUtc' => (string)($r['end_date'] ?? ''),
            'missing' => false,
            'note' => '',
            'returnMode' => '',
            'returnPlace' => '',
            'timed' => false,
        ];
    }

    /** Formular-Schlüssel eines Punkts: art|buchung|gerät. */
    public static function ItemKey(string $kind, string $ref, int $resourceId): string
    {
        return $kind . '|' . $ref . '|' . $resourceId;
    }

    /** @return array{0:string,1:string,2:int}|null [art, buchung, gerät] */
    public static function ParseItemKey(string $key): ?array
    {
        $parts = explode('|', $key);
        if (count($parts) !== 3 || !isset(self::OUTCOMES[$parts[0]]) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $parts[1])
            || !ctype_digit($parts[2])) {
            return null;
        }
        return [$parts[0], $parts[1], (int)$parts[2]];
    }

    /**
     * Bestätigung speichern und ihre Folgen auslösen. Darf eine frühere Antwort ändern.
     *
     * @return array{ok:bool, error?:string, certs?:int, effect?:string}
     */
    public static function Confirm(PDO $pdo, string $kind, string $ref, int $resourceId, string $outcome, string $note,
        int $userId, string $userName, ?string $nowUtc = null): array
    {
        if (!self::IsValidOutcome($kind, $outcome)) {
            return ['ok' => false, 'error' => 'Unbekannte Antwort.'];
        }
        if ($kind !== self::KIND_EINF) {
            $resourceId = 0;
        }
        $owner = self::loanOwner($pdo, $ref);
        if ($owner === null) {
            return ['ok' => false, 'error' => 'Buchung nicht gefunden oder storniert.'];
        }
        $note = mb_substr(trim($note), 0, self::NOTE_MAX);
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        $effect = '';
        $certs = 0;

        // Bestätigung, Folgen und Zertifikat in EINER Transaktion: scheitert die Vergabe, bleibt der
        // Punkt offen, statt still ohne Zertifikat zu verschwinden.
        $pdo->beginTransaction();
        try {
            // Einführung nur mit echtem, nicht abgesagtem Termin zu Buchung und Gerät, gesperrt bis zum
            // Commit. Sonst ließe sich mit einem gebastelten Formular jedes Zertifikat vergeben (Codex 08.12.2026).
            if ($kind === self::KIND_EINF && !self::introExists($pdo, $ref, $resourceId)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Zu dieser Buchung gibt es keinen Einführungstermin für dieses Gerät.'];
            }
            $up = $pdo->prepare(
                'INSERT INTO zhl_bestaetigung
                    (reference_number, kind, resource_id, outcome, note, confirmed_by, confirmed_by_name, confirmed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE outcome = VALUES(outcome), note = VALUES(note),
                    confirmed_by = VALUES(confirmed_by), confirmed_by_name = VALUES(confirmed_by_name),
                    confirmed_at = VALUES(confirmed_at)'
            );
            $up->execute([$ref, $kind, $resourceId, $outcome, $note !== '' ? $note : null, $userId > 0 ? $userId : null,
                mb_substr($userName, 0, 190), $now]);

            if ($kind === self::KIND_PICKUP && in_array($outcome, self::PICKUP_SUCCESS, true)) {
                $pdo->prepare(
                    "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
                      WHERE reference_number = ? AND type = 'pickup' AND status IN ('requested','confirmed')"
                )->execute([$now, $ref]);
            } elseif ($kind === self::KIND_RETURN && $outcome === self::OUT_ZURUECK) {
                $effect = self::closeReturn($pdo, $ref, $now);
            } elseif ($kind === self::KIND_EINF && in_array($outcome, self::EINF_GRANTS, true)) {
                $pdo->prepare(
                    "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
                      WHERE reference_number = ? AND type = 'einf' AND COALESCE(resource_id, 0) = ?
                        AND status IN ('requested','confirmed')"
                )->execute([$now, $ref, $resourceId]);
                $certs = self::grantIntroTx($pdo, $ref, $owner, $resourceId, $userId, $now);
            }
            if ($kind === self::KIND_RETURN && $outcome === self::OUT_ZURUECK) {
                $cutoff = self::Cutoff($pdo);
                if ($cutoff !== null) {
                    $certs = self::grantRowsTx($pdo, self::loanCandidates($pdo, $cutoff, $now, $ref), $now);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('ZhlTagesbestaetigung::Confirm(' . $kind . ',' . $ref . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Speichern fehlgeschlagen.'];
        }
        if ($certs > 0) {
            try {
                self::ensureBookable($pdo);
            } catch (Throwable $e) {
                // Zertifikat ist gespeichert; das Buchungsrecht zieht der 16-Uhr-Job täglich nach.
                error_log('ZhlTagesbestaetigung: Buchungsrecht zu ' . $ref . ' nicht nachgezogen: ' . $e->getMessage());
            }
        }
        return ['ok' => true, 'certs' => $certs, 'effect' => $effect];
    }

    /** Gibt es zu dieser Buchung einen (nicht abgesagten) Einführungstermin für dieses Gerät? */
    private static function introExists(PDO $pdo, string $ref, int $resourceId): bool
    {
        if ($resourceId <= 0) {
            return false;
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM zhl_booking_handover
                              WHERE reference_number = ? AND type = 'einf' AND resource_id = ? AND status <> 'cancelled'
                              FOR UPDATE");
        $st->execute([$ref, $resourceId]);
        return (int)$st->fetchColumn() > 0;
    }

    /** Ausleihende Person einer nicht stornierten Buchung oder null. */
    private static function loanOwner(PDO $pdo, string $ref): ?int
    {
        $st = $pdo->prepare('SELECT rs.owner_id FROM reservation_instances ri
                               JOIN reservation_series rs ON rs.series_id = ri.series_id
                              WHERE ri.reference_number = ? AND rs.status_id IN (?, ?) LIMIT 1');
        $st->execute([$ref, self::STATUS_CREATED, self::STATUS_PENDING]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    /**
     * Rückgabe abschließen wie „Ausleihe beenden" (zhl_handover_end_loan_now): Rückgabe-Zeile auf
     * 'done' (fehlt sie, wird eine angelegt, damit Übersichten und Tafel sie als erledigt sehen) und
     * eine noch laufende Reservierung auf jetzt verkürzen, damit das Gerät wieder buchbar ist.
     * Läuft in der Transaktion des Aufrufers.
     */
    private static function closeReturn(PDO $pdo, string $ref, string $now): string
    {
        $upd = $pdo->prepare(
            "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
              WHERE reference_number = ? AND type = 'return' AND status IN ('requested','confirmed')"
        );
        $upd->execute([$now, $ref]);
        if ($upd->rowCount() === 0) {
            $has = $pdo->prepare("SELECT COUNT(*) FROM zhl_booking_handover WHERE reference_number = ? AND type = 'return' AND status = 'done'");
            $has->execute([$ref]);
            if ((int)$has->fetchColumn() === 0) {
                $pdo->prepare(
                    "INSERT INTO zhl_booking_handover (handover_token, type, reference_number, status, created_at, updated_at)
                     VALUES (?, 'return', ?, 'done', ?, ?)"
                )->execute([bin2hex(random_bytes(16)), $ref, $now, $now]);
            }
        }
        $short = $pdo->prepare(
            'UPDATE reservation_instances SET end_date = LEAST(end_date, ?)
              WHERE reference_number = ? AND end_date > ? AND ? > start_date'
        );
        $short->execute([$now, $ref, $now, $now]);
        return $short->rowCount() > 0 ? 'shortened' : '';
    }

    /**
     * Zertifikate aus erfolgreichen Ausleihen vergeben (idempotent, je Buchung/Person/Typ einmal).
     *
     * @param bool $dryRun nur zählen, nichts schreiben
     * @param string|null $ref nur diese Buchung (sonst alle)
     * @return array{candidates:int, granted:int, users:int}
     */
    public static function GrantForLoans(PDO $pdo, bool $dryRun = false, ?string $ref = null, ?string $nowUtc = null): array
    {
        $cutoff = self::Cutoff($pdo);
        if ($cutoff === null) {
            return ['candidates' => 0, 'granted' => 0, 'users' => 0];
        }
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        $rows = self::loanCandidates($pdo, $cutoff, $now, $ref);
        $users = count(array_unique(array_column($rows, 'user_id')));
        if ($dryRun || empty($rows)) {
            return ['candidates' => count($rows), 'granted' => 0, 'users' => $users];
        }
        $pdo->beginTransaction();
        try {
            $granted = self::grantRowsTx($pdo, $rows, $now);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        self::ensureBookable($pdo);
        return ['candidates' => count($rows), 'granted' => $granted, 'users' => $users];
    }

    /**
     * Erfolgreiche Ausleihen, deren Zertifikat noch nicht vergeben ist: je (Buchung, Person, Typ).
     *
     * @return array<int,array{ref:string,user_id:int|string,cert_type_id:int|string}>
     */
    private static function loanCandidates(PDO $pdo, string $cutoff, string $now, ?string $ref): array
    {
        $sql = 'SELECT DISTINCT ri.reference_number AS ref, rs.owner_id AS user_id, ctr.cert_type_id
                  FROM reservation_instances ri
                  JOIN reservation_series rs ON rs.series_id = ri.series_id
                  JOIN reservation_resources rr ON rr.series_id = rs.series_id
                  LEFT JOIN zhl_uebergabe ue ON ue.resource_id = rr.resource_id
                  JOIN zhl_cert_type_resource ctr ON ctr.resource_id = rr.resource_id
                  JOIN zhl_cert_type t ON t.id = ctr.cert_type_id AND t.active = 1
                  JOIN users u ON u.user_id = rs.owner_id
                 WHERE rs.status_id IN (' . self::STATUS_CREATED . ', ' . self::STATUS_PENDING . ')
                   AND ri.end_date <= ?
                   AND COALESCE(ue.abholung, \'\') <> \'' . self::ROOM_PICKUP_MODE . '\'
                   AND NOT EXISTS (SELECT 1 FROM zhl_bestaetigung bp
                                    WHERE bp.reference_number = ri.reference_number AND bp.kind = \'pickup\'
                                      AND bp.outcome = \'' . self::OUT_NICHT_ABGEHOLT . '\')
                   AND (ri.end_date < ?
                        OR EXISTS (SELECT 1 FROM zhl_booking_handover hd
                                    WHERE hd.reference_number = ri.reference_number AND hd.type = \'return\' AND hd.status = \'done\')
                        OR EXISTS (SELECT 1 FROM zhl_bestaetigung br
                                    WHERE br.reference_number = ri.reference_number AND br.kind = \'return\'
                                      AND br.outcome = \'' . self::OUT_ZURUECK . '\'))
                   AND NOT EXISTS (SELECT 1 FROM zhl_cert_auto a
                                    WHERE a.reference_number = ri.reference_number AND a.user_id = rs.owner_id
                                      AND a.cert_type_id = ctr.cert_type_id)';
        $params = [$now, $cutoff];
        if ($ref !== null) {
            $sql .= ' AND ri.reference_number = ?';
            $params[] = $ref;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Vergabe aus Ausleihen. Läuft in der Transaktion des Aufrufers. @return int vergeben */
    private static function grantRowsTx(PDO $pdo, array $rows, string $now): int
    {
        if (empty($rows)) {
            return 0;
        }
        $granted = 0;
        foreach ($rows as $r) {
            $granted += self::grant($pdo, (string)$r['ref'], (int)$r['user_id'], (int)$r['cert_type_id'], 'ausleihe', null, $now);
        }
        self::rebuildProjection($pdo);
        return $granted;
    }

    /**
     * Zertifikat(e) des Geräts nach bestätigter Einführung vergeben.
     *
     * @return int Anzahl neu vergebener oder erneuerter Zertifikatstypen (0 = Gerät ohne Typ oder schon gültig)
     */
    public static function GrantForIntro(PDO $pdo, string $ref, int $userId, int $resourceId, int $grantedBy, ?string $nowUtc = null): int
    {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $n = self::grantIntroTx($pdo, $ref, $userId, $resourceId, $grantedBy, $now);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if ($n > 0) {
            self::ensureBookable($pdo);
        }
        return $n;
    }

    /** Vergabe nach Einführung. Läuft in der Transaktion des Aufrufers. */
    private static function grantIntroTx(PDO $pdo, string $ref, int $userId, int $resourceId, int $grantedBy, string $now): int
    {
        $st = $pdo->prepare('SELECT ctr.cert_type_id FROM zhl_cert_type_resource ctr
                               JOIN zhl_cert_type t ON t.id = ctr.cert_type_id AND t.active = 1
                              WHERE ctr.resource_id = ?');
        $st->execute([$resourceId]);
        $types = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (empty($types)) {
            return 0;
        }
        $n = 0;
        foreach ($types as $tid) {
            $n += self::grant($pdo, $ref, $userId, $tid, 'einfuehrung', $grantedBy > 0 ? $grantedBy : null, $now);
        }
        self::rebuildProjection($pdo);
        return $n;
    }

    /**
     * Eine Vergabe: Vermerk in zhl_cert_auto (einmal je Buchung/Person/Typ), dann Grant ohne Ablauf.
     * Läuft in der Transaktion des Aufrufers.
     *
     * @return int 1, wenn ein Grant neu angelegt oder entfristet wurde
     */
    private static function grant(PDO $pdo, string $ref, int $userId, int $typeId, string $source, ?int $by, string $now): int
    {
        $log = $pdo->prepare('INSERT IGNORE INTO zhl_cert_auto (reference_number, user_id, cert_type_id, source, created_at)
                              VALUES (?, ?, ?, ?, ?)');
        $log->execute([$ref, $userId, $typeId, $source, $now]);
        if ($log->rowCount() === 0) {
            return 0; // für diese Buchung schon vergeben (oder vom Team bewusst entzogen)
        }
        // Ein noch gültiges Zertifikat bleibt, wie es ist (auch ein von der Verwaltung befristetes);
        // ein abgelaufenes wird unbefristet erneuert.
        $g = $pdo->prepare('INSERT INTO zhl_cert_grant (user_id, cert_type_id, granted_at, expires_at, granted_by)
                            VALUES (?, ?, ?, NULL, ?)
                            ON DUPLICATE KEY UPDATE
                              granted_at = IF(expires_at IS NOT NULL AND expires_at <= ?, VALUES(granted_at), granted_at),
                              expires_at = IF(expires_at IS NOT NULL AND expires_at <= ?, NULL, expires_at)');
        $g->execute([$userId, $typeId, $now, $by, $now, $now]);
        // rowCount: 1 = neu, 2 = abgelaufenes erneuert, 0 = gültiges schon vorhanden.
        return $g->rowCount() > 0 ? 1 : 0;
    }

    /** zhl_certificate aus den Grants neu aufbauen (wie Zertifikats-Admin und zhl-cert-confirm). */
    private static function rebuildProjection(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM zhl_certificate');
        $pdo->exec('INSERT INTO zhl_certificate (user_id, resource_id, granted_at, expires_at)
                    SELECT g.user_id, ctr.resource_id, MIN(g.granted_at),
                           CASE WHEN SUM(g.expires_at IS NULL) > 0 THEN NULL ELSE MAX(g.expires_at) END
                      FROM zhl_cert_grant g
                      JOIN zhl_cert_type_resource ctr ON ctr.cert_type_id = g.cert_type_id
                      JOIN zhl_cert_type t ON t.id = g.cert_type_id AND t.active = 1
                     GROUP BY g.user_id, ctr.resource_id');
    }

    /** Zertifikat = buchbar (ZhlCertPermission), sofern die Klasse erreichbar ist. */
    private static function ensureBookable(PDO $pdo): void
    {
        if (!class_exists('ZhlCertPermission', false)) {
            require_once __DIR__ . '/ZhlCertPermission.php';
        }
        ZhlCertPermission::EnsureBookablePdo($pdo);
    }

    /**
     * Zuletzt bestätigte Punkte (für die Seite).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function RecentConfirmations(PDO $pdo, int $days = 7): array
    {
        $st = $pdo->prepare(
            "SELECT b.*, rs.title,
                    TRIM(CONCAT(COALESCE(u.fname,''),' ',COALESCE(u.lname,''))) AS owner_name,
                    r.name AS einf_device
               FROM zhl_bestaetigung b
               LEFT JOIN reservation_instances ri ON ri.reference_number = b.reference_number
               LEFT JOIN reservation_series rs ON rs.series_id = ri.series_id
               LEFT JOIN users u ON u.user_id = rs.owner_id
               LEFT JOIN resources r ON r.resource_id = NULLIF(b.resource_id, 0)
              WHERE b.confirmed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)
              ORDER BY b.confirmed_at DESC LIMIT 200"
        );
        $st->execute([$days]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Knopffarben der Mail je Antwort: [Hintergrund, Schrift, Rand]. */
    private const MAIL_BUTTON = [
        self::OUT_PERSOENLICH => ['#009260', '#ffffff', '#009260'],
        self::OUT_VOR_TUER => ['#009260', '#ffffff', '#009260'],
        self::OUT_TEILWEISE => ['#ffffff', '#8a5a00', '#d9a400'],
        self::OUT_NICHT_ABGEHOLT => ['#ffffff', '#b42318', '#e3a39d'],
        self::OUT_ZURUECK => ['#009260', '#ffffff', '#009260'],
        self::OUT_FEHLT => ['#ffffff', '#b42318', '#e3a39d'],
        self::OUT_GEMACHT => ['#009260', '#ffffff', '#009260'],
        self::OUT_AUSGEFALLEN => ['#ffffff', '#b42318', '#e3a39d'],
        self::OUT_NICHT_NOETIG => ['#ffffff', '#374151', '#cbd5d1'],
    ];

    private const MAIL_KIND_COLOR = [
        self::KIND_PICKUP => '#1d4ed8',
        self::KIND_RETURN => '#007a50',
        self::KIND_EINF => '#0e7490',
    ];

    /**
     * Link eines Antwort-Knopfs: öffnet die Seite mit dieser Antwort vorausgewählt. Gespeichert wird
     * erst dort per Klick (POST). Ein GET darf nichts ändern: Microsoft Safe Links ruft Links in
     * Uni-Postfächern beim Empfang vorab auf.
     */
    public static function ActionUrl(string $baseUrl, ?int $fuer, string $key, string $outcome): string
    {
        $q = ['k' => $key, 'o' => $outcome];
        if ($fuer !== null) {
            $q = ['fuer' => $fuer] + $q;
        }
        return $baseUrl . 'zhl-bestaetigung.php?' . http_build_query($q);
    }

    /**
     * HTML-Inhalt der 16-Uhr-Mail (ohne Rahmen; der kommt aus ZhlEmailLayout::Wrap).
     * E-Mail-sicher: Tabellen und Inline-Stile, Knöpfe als Links.
     *
     * @param array<int,array<string,mixed>> $items offene Punkte einer Person
     * @param array<int,array{name:?string,email:?string}> $members
     */
    public static function MailHtml(array $items, string $name, string $baseUrl, ?int $fuer, array $members,
        string $tz = 'Europe/Berlin'): string
    {
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $loc = static function (string $utc, string $fmt) use ($tz): string {
            try {
                return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz))->format($fmt);
            } catch (Throwable $e) {
                return '';
            }
        };
        $days = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
        $first = trim(explode(' ', trim($name))[0] ?? '');

        $out = '<p style="margin:0 0 14px;">' . ($first !== '' ? 'Hallo ' . $h($first) . ',' : 'Hallo,') . '</p>'
            . '<p style="margin:0 0 18px;">bitte kurz bestätigen, was bei diesen Übergaben passiert ist. '
            . 'Ein Klick auf die passende Antwort öffnet die Medienausleihe mit dieser Antwort; dort noch einmal auf „Speichern“.</p>';

        $card = function (array $it) use ($h, $loc, $baseUrl, $fuer, $members): string {
            $kind = (string)$it['kind'];
            $time = !empty($it['timed']) ? $loc((string)$it['dueUtc'], 'H:i') . ' Uhr' : 'ohne Termin';
            $sid = (int)($it['staffId'] ?? 0);
            $meta = [];
            if ((string)($it['title'] ?? '') !== '') {
                $meta[] = $h($it['title']);
            }
            $meta[] = 'Ausleihe ' . $h($loc((string)$it['startUtc'], 'd.m.')) . ' bis ' . $h($loc((string)$it['endUtc'], 'd.m.Y'));
            if (($it['returnMode'] ?? '') === 'ablage') {
                $meta[] = 'Rückgabe per Ablage' . (($it['returnPlace'] ?? '') !== '' ? ': ' . $h($it['returnPlace']) : '');
            }
            if ($sid > 0 && !empty($members[$sid]['name'])) {
                $meta[] = 'Termin bei ' . $h($members[$sid]['name']);
            }
            $buttons = '';
            foreach (self::OUTCOMES[$kind] as $val => $label) {
                if (!empty($it['missing']) && $val === self::OUT_FEHLT) {
                    continue;
                }
                [$bg, $fg, $bd] = self::MAIL_BUTTON[$val] ?? ['#ffffff', '#374151', '#cbd5d1'];
                $buttons .= '<a href="' . $h(self::ActionUrl($baseUrl, $fuer, (string)$it['key'], $val)) . '" '
                    . 'style="display:inline-block;margin:0 6px 6px 0;padding:8px 14px;border-radius:8px;'
                    . 'background:' . $bg . ';color:' . $fg . ';border:1px solid ' . $bd . ';'
                    . 'font-size:14px;font-weight:600;text-decoration:none;line-height:1.2;">' . $h($label) . '</a>';
            }
            $note = (string)($it['note'] ?? '') !== '' ? '<div style="font-size:13px;color:#b42318;margin:2px 0 8px;">Notiz: ' . $h($it['note']) . '</div>' : '';
            return '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" '
                . 'style="border:1px solid #e3eae6;border-radius:10px;margin:0 0 12px;border-collapse:separate;">'
                . '<tr><td style="padding:14px 16px;">'
                . '<div style="font-size:13px;margin-bottom:4px;">'
                . '<span style="display:inline-block;padding:2px 8px;border-radius:6px;background:' . (self::MAIL_KIND_COLOR[$kind] ?? '#374151')
                . ';color:#ffffff;font-weight:600;">' . $h(self::KIND_LABELS[$kind] ?? $kind) . '</span> '
                . '<strong style="color:#1f2937;">' . $h($time) . '</strong></div>'
                . '<div style="font-size:16px;font-weight:700;color:#1f2937;">' . $h($it['ownerName'] !== '' ? $it['ownerName'] : 'unbekannt') . '</div>'
                . '<div style="font-size:14px;color:#1f2937;margin:2px 0;">' . $h($it['devices']) . '</div>'
                . '<div style="font-size:12px;color:#6b7280;margin:0 0 10px;">' . implode(' · ', $meta) . '</div>'
                . $note
                . '<div>' . $buttons . '</div>'
                . '</td></tr></table>';
        };

        $missing = array_values(array_filter($items, static fn(array $it): bool => !empty($it['missing'])));
        $open = array_values(array_filter($items, static fn(array $it): bool => empty($it['missing'])));
        if (!empty($missing)) {
            $out .= '<div style="font-size:13px;font-weight:700;color:#b42318;margin:6px 0 8px;">Fehlt noch</div>';
            foreach ($missing as $it) {
                $out .= $card($it);
            }
        }
        $day = '';
        foreach ($open as $it) {
            $d = $loc((string)$it['dueUtc'], 'Y-m-d');
            if ($d !== $day) {
                $ts = strtotime($d . ' 12:00:00');
                $out .= '<div style="font-size:13px;font-weight:700;color:#6b7280;margin:14px 0 8px;">'
                    . $h(($ts ? $days[(int)date('w', $ts)] . ' ' : '') . $loc((string)$it['dueUtc'], 'd.m.Y')) . '</div>';
                $day = $d;
            }
            $out .= $card($it);
        }
        $all = $baseUrl . 'zhl-bestaetigung.php' . ($fuer !== null ? '?fuer=' . $fuer : '');
        $out .= '<p style="margin:18px 0 0;font-size:14px;">Alle offenen Punkte auf einen Blick: '
            . '<a href="' . $h($all) . '" style="color:#009260;font-weight:600;">Tagesbestätigung öffnen</a></p>'
            . '<p style="margin:8px 0 0;font-size:13px;color:#6b7280;">Was heute offen bleibt, steht morgen wieder in dieser Mail.</p>';
        return $out;
    }
}
