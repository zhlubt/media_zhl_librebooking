<?php

/**
 * ZHL — „Welche Geräte hängen an dieser Buchung?"
 *
 * Eine einzige, neutrale Quelle für die Geräteliste einer Reservierung. Bis 08/2026 hat sich jede
 * Stelle diese Abfrage selbst gebaut (ZhlTypeInfo, ZhlBookingDetailPresenter, zhl-calendar.php,
 * ZhlBundleBookPresenter …) — mit dem Ergebnis, dass Nutzer an manchen Stellen „2 Geräte" lasen
 * statt der Namen, und dass Übergabe/Mahnung nur ein Repräsentativgerät kannten.
 *
 * Bewusst OHNE Info-Material/Zertifikats-Logik: das setzt ZhlTypeInfo obendrauf.
 *
 * Kanonische Zuordnung ist `reservation_instances.reference_number → reservation_resources`,
 * NICHT `zhl_booking_handover.resource_id` (dort steht nur ein Repräsentativgerät).
 */
class ZhlBookingDevices
{
    /**
     * Geräte MEHRERER Buchungen in EINER Abfrage (kein N+1).
     *
     * @param  string[] $refs Buchungsnummern
     * @return array<string, array<int, array{id:int,name:string}>> ref => Geräte (Primär zuerst)
     */
    public static function ForReferences($db, array $refs): array
    {
        $out = [];
        $clean = [];
        foreach ($refs as $r) {
            $r = trim((string)$r);
            if ($r !== '') {
                $clean[$r] = true;
                $out[$r] = [];
            }
        }
        if (empty($clean)) {
            return $out;
        }
        try {
            $names = [];
            $params = [];
            foreach (array_keys($clean) as $i => $ref) {
                $names[] = '@r' . $i;
                $params['@r' . $i] = $ref;
            }
            $cmd = new AdHocCommand(
                'SELECT ri.reference_number AS ref, rr.resource_id, r.name '
                . 'FROM reservation_instances ri '
                . 'JOIN reservation_resources rr ON rr.series_id = ri.series_id '
                . 'JOIN resources r ON r.resource_id = rr.resource_id '
                . 'WHERE ri.reference_number IN (' . implode(', ', $names) . ') '
                . 'ORDER BY rr.resource_level_id, r.name'
            );
            foreach ($params as $k => $v) {
                $cmd->AddParameter(new Parameter($k, $v));
            }
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $ref = (string)$row['ref'];
                $out[$ref][] = ['id' => (int)$row['resource_id'], 'name' => (string)$row['name']];
            }
            $reader->Free();
        } catch (Throwable $e) {
            Log::Error('ZHL-BookingDevices: ForReferences fehlgeschlagen: %s', $e);
        }
        return $out;
    }

    /**
     * Geräte EINER Buchung.
     * @return array<int, array{id:int,name:string}>
     */
    public static function ForReference($db, string $ref): array
    {
        $all = self::ForReferences($db, [$ref]);
        return $all[trim($ref)] ?? [];
    }

    /**
     * Nur die Namen einer Buchung.
     * @return string[]
     */
    public static function NamesFor($db, string $ref): array
    {
        return array_map(static fn (array $d): string => $d['name'], self::ForReference($db, $ref));
    }

    /**
     * Geräteliste als lesbarer Satz — die einheitliche Formulierung für Erfolgsseiten, Mails und
     * Kalendereinträge. Ein Gerät → nur der Name; mehrere → alle, mit „und" vor dem letzten.
     *
     * @param string[] $names
     */
    public static function Sentence(array $names): string
    {
        $names = array_values(array_filter(array_map('trim', $names), static fn ($n) => $n !== ''));
        $n = count($names);
        if ($n === 0) {
            return '';
        }
        if ($n === 1) {
            return $names[0];
        }
        return implode(', ', array_slice($names, 0, -1)) . ' und ' . $names[$n - 1];
    }
}
