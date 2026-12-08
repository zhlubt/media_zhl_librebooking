<?php

/**
 * ZHL-Migration 041: Tagesbestätigung der Übergaben + Zertifikat aus erfolgreicher Ausleihe.
 *
 * Paul, 08.12.2026: Wer den Übergabetermin hatte, bestätigt werktags ab 16 Uhr Ausgabe, Rückgabe und
 * Einführung (Mail, CC zhlmedien@). Alles vor dem Stichtag gilt als erfolgreich („bei null wieder
 * anfangen"). Darauf aufbauend vergibt das System Zertifikate. Fachlogik: lib/Application/Zhl/ZhlTagesbestaetigung.php.
 *
 * Schritte:
 *  1. Tabellen zhl_bestaetigung (je Buchung/Art/Gerät eine Antwort) und zhl_cert_auto (Vermerk je
 *     automatischer Vergabe, verhindert Doppel- und Wiedervergabe nach Entzug).
 *  2. zhl_tp_member.email: Adresse der Terminplaner-Person (der Terminplaner liefert keine Adressen).
 *     Vorbelegung nur bei eindeutigem Namenstreffer auf ein @uni-bayreuth.de-Konto, Admin-Konto bevorzugt.
 *     Danach auf der Seite „Tagesbestätigung" pflegbar.
 *  3. Stichtag zhl_settings.bestaetigung_ab = jetzt (UTC), falls noch nicht gesetzt.
 *  4. Altbestand: offene Abholungen/Einführungen vor dem Stichtag und offene Rückgaben beendeter
 *     Ausleihen auf 'done' (Paul: „bestätige alle ausleihen als erfolgreich"). Nur Buchungen mit Status
 *     angelegt/wartend; stornierte bleiben unberührt. Die geänderten IDs gehen als JSON nach
 *     /var/www/private/backups/ (Rollback: status wieder auf den gesicherten Wert).
 *  5. Zertifikate aus erfolgreichen Ausleihen (Altbestand eingeschlossen) vergeben.
 *
 * Idempotent. Ohne GO=1 nur Trockenlauf (zählt, schreibt nichts).
 *
 * Voraussetzung: lib/Application/Zhl/ZhlTagesbestaetigung.php liegt schon auf dem Server (das
 * Deploy-Skript spielt die Datei vorher ein).
 *
 * Aufruf:
 *   sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1' < 041_zhl_tagesbestaetigung.php
 *   sshpass -e ssh zhl-media 'cd /var/www/html && GO=1 php -d display_errors=1' < 041_zhl_tagesbestaetigung.php
 */

require_once '/var/www/private/config/db.php';
require_once '/var/www/html/lib/Application/Zhl/ZhlCertPermission.php';
require_once '/var/www/html/lib/Application/Zhl/ZhlTagesbestaetigung.php';

$go = getenv('GO') === '1';
$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
echo ($go ? 'ECHTLAUF' : 'TROCKENLAUF (GO=1 für den Echtlauf)') . PHP_EOL;

function table_exists(PDO $db, string $t): bool
{
    $st = $db->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->execute([$t]);
    return (int)$st->fetchColumn() > 0;
}

function column_exists(PDO $db, string $t, string $c): bool
{
    $st = $db->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$t, $c]);
    return (int)$st->fetchColumn() > 0;
}

// --- 1. Tabellen ---
$tables = [
    'zhl_bestaetigung' => 'CREATE TABLE IF NOT EXISTS zhl_bestaetigung ('
        . ' id INT UNSIGNED NOT NULL AUTO_INCREMENT,'
        . ' reference_number VARCHAR(32) NOT NULL,'
        . " kind VARCHAR(8) NOT NULL COMMENT 'pickup|return|einf',"
        . " resource_id SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'einf: Gerät, sonst 0 = ganze Buchung',"
        . ' outcome VARCHAR(16) NOT NULL,'
        . ' note VARCHAR(500) NULL,'
        . ' confirmed_by MEDIUMINT UNSIGNED NULL,'
        . " confirmed_by_name VARCHAR(190) NOT NULL DEFAULT '',"
        . ' confirmed_at DATETIME NOT NULL,'
        . ' PRIMARY KEY (id),'
        . ' UNIQUE KEY uq_bestaetigung_item (reference_number, kind, resource_id),'
        . ' KEY idx_bestaetigung_at (confirmed_at)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
    'zhl_cert_auto' => 'CREATE TABLE IF NOT EXISTS zhl_cert_auto ('
        . ' reference_number VARCHAR(32) NOT NULL,'
        . ' user_id MEDIUMINT UNSIGNED NOT NULL,'
        . ' cert_type_id INT UNSIGNED NOT NULL,'
        . " source VARCHAR(16) NOT NULL COMMENT 'ausleihe|einfuehrung',"
        . ' created_at DATETIME NOT NULL,'
        . ' PRIMARY KEY (reference_number, user_id, cert_type_id),'
        . ' KEY idx_cert_auto_user (user_id)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
];
foreach ($tables as $name => $ddl) {
    if (table_exists($db, $name)) {
        echo "SKIP  Tabelle $name existiert" . PHP_EOL;
    } elseif ($go) {
        $db->exec($ddl);
        echo "OK    Tabelle $name angelegt" . PHP_EOL;
    } else {
        echo "PLAN  Tabelle $name anlegen" . PHP_EOL;
    }
}

// --- 2. zhl_tp_member.email ---
if (column_exists($db, 'zhl_tp_member', 'email')) {
    echo 'SKIP  zhl_tp_member.email existiert' . PHP_EOL;
} elseif ($go) {
    $db->exec('ALTER TABLE zhl_tp_member ADD COLUMN email VARCHAR(190) NULL AFTER name');
    echo 'OK    zhl_tp_member.email angelegt' . PHP_EOL;
} else {
    echo 'PLAN  zhl_tp_member.email anlegen' . PHP_EOL;
}
$hasEmailCol = column_exists($db, 'zhl_tp_member', 'email');
$members = $db->query('SELECT member_id, name' . ($hasEmailCol ? ', email' : ', NULL AS email') . ' FROM zhl_tp_member ORDER BY member_id')->fetchAll();
$cand = $db->prepare(
    "SELECT u.user_id, u.email,
            (SELECT COUNT(*) FROM user_groups ug JOIN `groups` g ON g.group_id = ug.group_id
              WHERE ug.user_id = u.user_id AND g.name LIKE '%Administrators') AS admin_groups
       FROM users u
      WHERE CONCAT(u.fname, ' ', u.lname) COLLATE utf8mb4_general_ci = ? COLLATE utf8mb4_general_ci
        AND u.email LIKE '%@uni-bayreuth.de' AND u.status_id = 1
      ORDER BY admin_groups DESC, u.user_id"
);
foreach ($members as $m) {
    if (trim((string)$m['email']) !== '') {
        echo '      Person ' . $m['member_id'] . ' ' . $m['name'] . ': ' . $m['email'] . ' (bleibt)' . PHP_EOL;
        continue;
    }
    $cand->execute([(string)$m['name']]);
    $rows = $cand->fetchAll();
    $pick = null;
    if (count($rows) === 1) {
        $pick = $rows[0];
    } elseif (count($rows) > 1 && (int)$rows[0]['admin_groups'] > 0 && (int)$rows[1]['admin_groups'] === 0) {
        $pick = $rows[0];
    } elseif (count($rows) > 1 && strtolower((string)$rows[0]['email']) === strtolower((string)$rows[1]['email'])) {
        $pick = $rows[0];
    }
    if ($pick === null) {
        echo '      Person ' . $m['member_id'] . ' ' . $m['name'] . ': keine eindeutige Adresse (' . count($rows)
            . ' Treffer), bitte auf der Seite Tagesbestätigung eintragen' . PHP_EOL;
        continue;
    }
    if ($go && $hasEmailCol) {
        $db->prepare('UPDATE zhl_tp_member SET email = ? WHERE member_id = ? AND (email IS NULL OR email = \'\')')
            ->execute([$pick['email'], $m['member_id']]);
    }
    echo '      Person ' . $m['member_id'] . ' ' . $m['name'] . ': ' . $pick['email'] . ($go ? ' (gesetzt)' : ' (würde gesetzt)') . PHP_EOL;
}

// --- 3. Stichtag ---
$cutoff = ZhlTagesbestaetigung::Cutoff($db);
if ($cutoff !== null) {
    echo "SKIP  Stichtag steht schon: $cutoff UTC" . PHP_EOL;
} else {
    $cutoff = gmdate('Y-m-d H:i:s');
    if ($go) {
        $db->prepare('INSERT INTO zhl_settings (k, v, updated_at) VALUES (?, ?, ?)
                      ON DUPLICATE KEY UPDATE v = v')
            ->execute([ZhlTagesbestaetigung::SETTING_CUTOFF, $cutoff, $cutoff]);
        $cutoff = ZhlTagesbestaetigung::Cutoff($db) ?? $cutoff;
        echo "OK    Stichtag gesetzt: $cutoff UTC" . PHP_EOL;
    } else {
        echo "PLAN  Stichtag setzen: $cutoff UTC" . PHP_EOL;
    }
}

// --- 4. Altbestand auf erledigt ---
$backfill = $db->prepare(
    "SELECT h.id, h.type, h.status
       FROM zhl_booking_handover h
       JOIN reservation_instances ri ON ri.reference_number = h.reference_number
       JOIN reservation_series rs ON rs.series_id = ri.series_id
      WHERE h.status IN ('requested','confirmed')
        AND rs.status_id IN (1, 3)
        AND (
              (h.type IN ('pickup','einf') AND h.scheduled_start_utc < ?)
           OR (h.type = 'return' AND ri.end_date < ? AND COALESCE(h.scheduled_start_utc, ri.end_date) < ?)
        )
      GROUP BY h.id, h.type, h.status"
);
$backfill->execute([$cutoff, $cutoff, $cutoff]);
$rows = $backfill->fetchAll();
$byType = [];
foreach ($rows as $r) {
    $byType[$r['type']] = ($byType[$r['type']] ?? 0) + 1;
}
echo ($go ? 'OK    ' : 'PLAN  ') . 'Altbestand auf erledigt: ' . count($rows) . ' Termine ' . json_encode($byType) . PHP_EOL;
if ($go && !empty($rows)) {
    $dir = '/var/www/private/backups';
    $file = $dir . '/bestaetigung_041_altbestand_' . gmdate('Ymd_His') . '.json';
    if (!is_dir($dir) || file_put_contents($file, json_encode($rows, JSON_PRETTY_PRINT)) === false) {
        fwrite(STDERR, "ABBRUCH: Sicherung $file nicht schreibbar" . PHP_EOL);
        exit(1);
    }
    echo "      Sicherung: $file" . PHP_EOL;
    $upd = $db->prepare("UPDATE zhl_booking_handover SET status = 'done', updated_at = ? WHERE id = ? AND status IN ('requested','confirmed')");
    $now = gmdate('Y-m-d H:i:s');
    $db->beginTransaction();
    foreach ($rows as $r) {
        $upd->execute([$now, $r['id']]);
    }
    $db->commit();
}

// --- 5. Zertifikate aus erfolgreichen Ausleihen ---
if (!table_exists($db, 'zhl_cert_auto') || !table_exists($db, 'zhl_bestaetigung') || ZhlTagesbestaetigung::Cutoff($db) === null) {
    echo 'PLAN  Zertifikate: werden im Echtlauf vergeben (Tabellen/Stichtag fehlen im Trockenlauf)' . PHP_EOL;
    $pre = $db->prepare(
        "SELECT COUNT(DISTINCT rs.owner_id, ctr.cert_type_id) AS neu, COUNT(DISTINCT rs.owner_id) AS personen
           FROM reservation_instances ri
           JOIN reservation_series rs ON rs.series_id = ri.series_id
           JOIN reservation_resources rr ON rr.series_id = rs.series_id
           LEFT JOIN zhl_uebergabe ue ON ue.resource_id = rr.resource_id
           JOIN zhl_cert_type_resource ctr ON ctr.resource_id = rr.resource_id
           JOIN zhl_cert_type t ON t.id = ctr.cert_type_id AND t.active = 1
          WHERE rs.status_id IN (1, 3) AND ri.end_date < ? AND COALESCE(ue.abholung, '') <> 'nicht_noetig'
            AND NOT EXISTS (SELECT 1 FROM zhl_cert_grant g WHERE g.user_id = rs.owner_id AND g.cert_type_id = ctr.cert_type_id)"
    );
    $pre->execute([$cutoff]);
    $p = $pre->fetch();
    echo '      Schätzung: ' . (int)$p['neu'] . ' neue Zertifikate für ' . (int)$p['personen'] . ' Personen' . PHP_EOL;
} else {
    $res = ZhlTagesbestaetigung::GrantForLoans($db, !$go);
    echo ($go ? 'OK    ' : 'PLAN  ') . 'Zertifikate: ' . $res['candidates'] . ' Vermerke (Buchung/Person/Typ), '
        . ($go ? $res['granted'] . ' Zertifikate neu oder erneuert, ' : '') . $res['users'] . ' Personen' . PHP_EOL;
}

echo 'fertig' . PHP_EOL;
