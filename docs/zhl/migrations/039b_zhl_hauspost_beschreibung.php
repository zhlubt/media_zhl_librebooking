<?php

/**
 * ZHL-Datenkorrektur 039b — Beschreibung bestehender Hauspost-Buchungen.
 *
 * Bis 2026-10-21 hängte der Buchungsflow bei Hauspost den Versand nur HINTEN an die Geräte-Voreinstellung:
 *   "[ZHL] Abholung (persönlich) · Gerät: Moderationsmaterial · Versand per Hauspost (Antrag …)"
 * Das liest sich, als gäbe es Abholung UND Versand. Korrigiert wird zu:
 *   "[ZHL] Versand per Hauspost (Antrag …) · Gerät: Moderationsmaterial"
 *
 * Nur Serien, deren Beschreibung den Hauspost-Satz enthält. Ohne --go: Vorschau, nichts geschrieben.
 * Mit --go: alte Texte als JSON nach /var/www/private/backups/ (Rollback), dann UPDATE in einer Transaktion.
 *
 * Aufruf:
 *   sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1 -- [--go]' < 039b_zhl_hauspost_beschreibung.php
 */

require_once '/var/www/private/config/db.php';

const HP = 'Versand per Hauspost (Antrag wird vom Medienmanager geprüft)';

$go = in_array('--go', $argv ?? [], true);
$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$st = $db->prepare("SELECT series_id, description FROM reservation_series WHERE description LIKE ? ORDER BY series_id");
$st->execute(['[ZHL] %' . HP . '%']);
$plan = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $old = (string)$r['description'];
    $parts = explode(' · ', substr($old, strlen('[ZHL] ')));
    $parts = array_values(array_filter($parts, fn ($p) => $p !== HP));
    // Erster Teil ist die Abhol-Voreinstellung des Geräts → durch den tatsächlichen Weg ersetzen.
    if ($parts && preg_match('/^(Abholung|keine Abholung)/u', $parts[0])) {
        $parts[0] = HP;
    } else {
        array_unshift($parts, HP);
    }
    $new = '[ZHL] ' . implode(' · ', $parts);
    if ($new !== $old) {
        $plan[(int)$r['series_id']] = ['old' => $old, 'new' => $new];
    }
}

foreach ($plan as $sid => $p) {
    echo "series $sid\n  alt: {$p['old']}\n  neu: {$p['new']}\n";
}
echo count($plan) . " Serie(n) betroffen.\n";
if (!$go || !$plan) {
    echo $go ? "Nichts zu tun.\n" : "VORSCHAU — nichts geschrieben (--go zum Schreiben).\n";
    exit(0);
}

$dir = '/var/www/private/backups';
$file = $dir . '/hauspost_beschreibung_' . gmdate('Ymd_His') . '.json';
if (file_put_contents($file, json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
    echo "ABBRUCH: Backup nach $file nicht schreibbar.\n";
    exit(1);
}
echo "Backup: $file\n";

$up = $db->prepare('UPDATE reservation_series SET description = ? WHERE series_id = ? AND description = ?');
$db->beginTransaction();
try {
    $n = 0;
    foreach ($plan as $sid => $p) {
        $up->execute([$p['new'], $sid, $p['old']]);
        $n += $up->rowCount();
    }
    $db->commit();
    echo "OK    $n Beschreibung(en) korrigiert.\n";
} catch (Throwable $e) {
    $db->rollBack();
    echo 'FEHLER, Rollback: ' . $e->getMessage() . "\n";
    exit(1);
}
