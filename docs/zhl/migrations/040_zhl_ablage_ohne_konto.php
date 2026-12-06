<?php

/**
 * ZHL-Migration 040: Rückgabe am Ablageort OHNE Konto, Prüfung durch das Team.
 *
 * Hintergrund (Paul, 2026-12-06): Abgaben im Cateringwagen / Videostudio blieben unbemerkt, die
 * nächste Ausgabe scheiterte. Seit Juni 2026 wurde keine einzige gemeldete Ablage bestätigt
 * (13 Zeilen zhl_self_return, alle 'reported'), weil die Seite „Rückgaben" sie nicht zeigte.
 *
 * Neu:
 *  - zhl_self_return_batch: EIN Vorgang je Abgabe (Ort, Zeit, optional Konto/Beleg-Adresse,
 *    Freitext „Sonstiges", Status open | partial | confirmed | cancelled, wer wann geprüft hat).
 *  - zhl_self_return_photo: beliebig viele Fotos je Vorgang.
 *  - zhl_self_return.batch_id + .check_note: Zeilen (je Gerät) hängen am Vorgang; Status je Zeile
 *    jetzt reported | confirmed | missing | cancelled.
 *  - zhl_settings: self_return_notify_extra (weitere Empfänger, Komma-Liste),
 *    self_return_reminder_last (Tagesmarker der Erinnerung).
 *
 * Altbestand: jede bestehende Meldung wird einem Vorgang zugeordnet (gruppiert nach Foto + Zeit),
 * ihr Foto wird als erstes Foto des Vorgangs übernommen. Status bleibt offen, damit das Team die
 * Altfälle auf der Seite „Rückgaben" sieht und dort bestätigt oder verwirft.
 *
 * Idempotent, rein additiv.
 *
 * Aufruf:
 *   sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1' < 040_zhl_ablage_ohne_konto.php
 */

require_once '/var/www/private/config/db.php';

$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function ensure_column(PDO $db, string $table, string $column, string $definition): void
{
    $sel = $db->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS'
        . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $sel->execute([$table, $column]);
    if ((int)$sel->fetchColumn() > 0) {
        echo "SKIP  $table.$column existiert bereits" . PHP_EOL;
        return;
    }
    $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    echo "OK    $table.$column angelegt" . PHP_EOL;
}

function ensure_index(PDO $db, string $table, string $index, string $columns): void
{
    $sel = $db->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS'
        . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $sel->execute([$table, $index]);
    if ((int)$sel->fetchColumn() > 0) {
        echo "SKIP  Index $table.$index existiert bereits" . PHP_EOL;
        return;
    }
    $db->exec("ALTER TABLE `$table` ADD INDEX `$index` ($columns)");
    echo "OK    Index $table.$index angelegt" . PHP_EOL;
}

// --- 1. Schema ------------------------------------------------------------------------------

$db->exec(
    'CREATE TABLE IF NOT EXISTS zhl_self_return_batch ('
    . ' id INT UNSIGNED NOT NULL AUTO_INCREMENT,'
    . ' location_id SMALLINT UNSIGNED NOT NULL,'
    . ' user_id MEDIUMINT UNSIGNED NULL,'               // nur wenn eingeloggt abgegeben
    . ' receipt_email VARCHAR(190) NULL,'               // freiwillige Beleg-Adresse (nur Uni-Domains)
    . ' device_text VARCHAR(500) NULL,'                 // „Sonstiges / weiß nicht"
    . ' note VARCHAR(500) NULL,'
    . ' reported_at DATETIME NOT NULL,'                 // UTC
    . " status VARCHAR(16) NOT NULL DEFAULT 'open',"    // open | partial | confirmed | cancelled
    . ' ip_hash CHAR(64) NULL,'                         // nur für die Mengenbegrenzung
    . ' checked_by_user_id MEDIUMINT UNSIGNED NULL,'
    . ' checked_by_name VARCHAR(190) NULL,'
    . ' checked_at DATETIME NULL,'
    . ' check_note VARCHAR(1000) NULL,'
    . ' created_at DATETIME NOT NULL,'
    . ' PRIMARY KEY (id),'
    . ' KEY idx_srb_status (status),'
    . ' KEY idx_srb_reported (reported_at),'
    . ' KEY idx_srb_ip (ip_hash, reported_at)'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
echo 'OK    Tabelle zhl_self_return_batch vorhanden' . PHP_EOL;

$db->exec(
    'CREATE TABLE IF NOT EXISTS zhl_self_return_photo ('
    . ' id INT UNSIGNED NOT NULL AUTO_INCREMENT,'
    . ' batch_id INT UNSIGNED NOT NULL,'
    . ' photo_path VARCHAR(255) NOT NULL,'              // relativ unter uploads/
    . ' created_at DATETIME NOT NULL,'
    . ' PRIMARY KEY (id),'
    . ' KEY idx_srp_batch (batch_id)'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
echo 'OK    Tabelle zhl_self_return_photo vorhanden' . PHP_EOL;

ensure_column($db, 'zhl_self_return', 'batch_id', 'INT UNSIGNED NULL AFTER id');
ensure_column($db, 'zhl_self_return', 'check_note', 'VARCHAR(500) NULL');
ensure_index($db, 'zhl_self_return', 'idx_sr_batch', 'batch_id');
ensure_index($db, 'zhl_self_return', 'idx_sr_ref', 'reference_number');

$db->exec(
    "INSERT IGNORE INTO zhl_settings (k, v, updated_at) VALUES
        ('self_return_notify_extra', '', NOW()),
        ('self_return_reminder_last', '', NOW())"
);
echo 'OK    zhl_settings-Schlüssel vorhanden' . PHP_EOL;

// --- 2. Altbestand: Meldungen ohne Vorgang zu Vorgängen bündeln ------------------------------

$orphans = $db->query(
    'SELECT id, location_id, user_id, email, photo_path, note, reported_at, status
       FROM zhl_self_return WHERE batch_id IS NULL ORDER BY reported_at, id'
)->fetchAll(PDO::FETCH_ASSOC);

$groups = [];
foreach ($orphans as $o) {
    $key = $o['location_id'] . '|' . ($o['user_id'] ?? '') . '|' . ($o['photo_path'] ?? '') . '|' . $o['reported_at'];
    $groups[$key][] = $o;
}

$batchIns = $db->prepare(
    'INSERT INTO zhl_self_return_batch
        (location_id, user_id, receipt_email, note, reported_at, status, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$photoIns = $db->prepare('INSERT INTO zhl_self_return_photo (batch_id, photo_path, created_at) VALUES (?, ?, ?)');
$link = $db->prepare('UPDATE zhl_self_return SET batch_id = ? WHERE id = ? AND batch_id IS NULL');

$made = 0;
$db->beginTransaction();
try {
    foreach ($groups as $rows) {
        $first = $rows[0];
        $statuses = array_unique(array_column($rows, 'status'));
        if ($statuses === ['confirmed']) {
            $batchStatus = 'confirmed';
        } elseif ($statuses === ['cancelled']) {
            $batchStatus = 'cancelled';
        } else {
            $batchStatus = 'open';
        }
        $batchIns->execute([
            (int)$first['location_id'],
            $first['user_id'] !== null ? (int)$first['user_id'] : null,
            $first['email'] !== null && $first['email'] !== '' ? $first['email'] : null,
            $first['note'],
            $first['reported_at'],
            $batchStatus,
            gmdate('Y-m-d H:i:s'),
        ]);
        $bid = (int)$db->lastInsertId();
        if (($first['photo_path'] ?? '') !== '') {
            $photoIns->execute([$bid, $first['photo_path'], $first['reported_at']]);
        }
        foreach ($rows as $r) {
            $link->execute([$bid, (int)$r['id']]);
        }
        $made++;
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    echo 'FEHLER Altbestand: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
echo 'OK    Altbestand: ' . count($orphans) . ' Meldungen in ' . $made . ' Vorgänge gebündelt' . PHP_EOL;

$open = (int)$db->query("SELECT COUNT(*) FROM zhl_self_return_batch WHERE status IN ('open','partial')")->fetchColumn();
echo "INFO  offene Vorgänge jetzt: $open" . PHP_EOL;
