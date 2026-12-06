<?php

/**
 * ZHL-Migration 038 — Rückgabe-Wahl: Termin ODER Ablage an einem Ort.
 *
 * Hintergrund (Nutzer-Entscheidung 2026-09-30): Beim Buchen soll sich der Ausleihende entscheiden —
 * „bringe ich es zu einem Zeitpunkt zurück, oder lege ich es zu einem bestimmten Termin in den
 * Cateringwagen / ins Videostudio". Bisher kannte die Buchungsseite nur den Pflicht-Rückgabetermin
 * (`zhl_uebergabe.rueckgabe = 'abgeben_persoenlich'`, live genau EIN Gerät); alle anderen Geräte
 * hatten gar keine Rückgabe-Abfrage, die Ablage lief ausschließlich über den QR-Weg vor Ort.
 *
 * Neu:
 *  - `zhl_uebergabe_ablageort`: welche Ablageorte je Gerät erlaubt sind. Keine Zeile = keine Ablage,
 *    dann bleibt nur der persönliche Termin. Gilt auch für die QR-Selbstrückgabe.
 *  - `zhl_booking_handover.return_mode` / `.return_location_id`: was der Nutzer beim Buchen gewählt
 *    hat. `return_mode = 'ablage'` trägt den Ort, `'termin'` die Terminplaner-Buchung wie bisher.
 *
 * Der Seed (Schalter --seed) schaltet beide Orte für alle Geräte frei und schränkt die großen
 * Geräte auf das Videostudio ein — Liste in GROSSE_GERAETE, Paul-Freigabe 2026-09-30.
 *
 * Idempotent; rein additiv (keine bestehende Spalte wird geändert).
 *
 * Aufruf:
 *   sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1 -- [--seed]' < 038_zhl_rueckgabe_wahl.php
 */

require_once '/var/www/private/config/db.php';

/**
 * Geräte, die NUR ins Videostudio zurückdürfen (zu groß/zu empfindlich für den Cateringwagen).
 * Namensfragmente, case-insensitiv gegen resources.name geprüft.
 */
const GROSSE_GERAETE = [
    'Blackmagic Pocket Cam',
    'Stativ Manfrotto',
    'DJI RS3 Pro Gimbal',
    'DJI Ronin SC Gimbal',
    'Insta360 Pro 2',
    'Podcast Bundle',
    'Sigma 18-35',
    'Sigma 24-105',
    'Tokina ATX-1',
    'Videoschnitt-',
];

$argvList = $argv ?? [];
$doSeed = in_array('--seed', $argvList, true);

$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// --- 1. Schema ------------------------------------------------------------------------------

$db->exec(
    'CREATE TABLE IF NOT EXISTS zhl_uebergabe_ablageort ('
    . ' resource_id SMALLINT UNSIGNED NOT NULL,'
    . ' location_id INT UNSIGNED NOT NULL,'
    . ' created_at DATETIME NULL,'
    . ' PRIMARY KEY (resource_id, location_id),'
    . ' KEY idx_ablageort_location (location_id)'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
echo 'OK    Tabelle zhl_uebergabe_ablageort vorhanden' . PHP_EOL;

/** Spalte nur anlegen, wenn sie fehlt (ADD COLUMN IF NOT EXISTS ist nicht MySQL-portabel). */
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

ensure_column($db, 'zhl_booking_handover', 'return_mode', "VARCHAR(16) NULL COMMENT 'termin|ablage'");
ensure_column($db, 'zhl_booking_handover', 'return_location_id', 'INT UNSIGNED NULL');

// --- 2. Seed --------------------------------------------------------------------------------

$orte = $db->query('SELECT id, slug, label FROM zhl_return_location WHERE active = 1 ORDER BY id')
    ->fetchAll(PDO::FETCH_ASSOC);
$bySlug = [];
foreach ($orte as $o) {
    $bySlug[$o['slug']] = (int)$o['id'];
}
if (!isset($bySlug['videostudio'])) {
    echo 'ABBRUCH: Ablageort „videostudio" fehlt in zhl_return_location.' . PHP_EOL;
    exit(1);
}

// Räume (abholung='nicht_noetig': Videostudio, Podcaststudio) werden nie ausgegeben und darum auch
// nie abgelegt — sie bekommen keine Ablageorte. Ebenso Geräte ohne Rückgabe.
$geraete = $db->query(
    'SELECT r.resource_id, r.name, COALESCE(u.rueckgabe, \'abgeben\') AS rueckgabe,'
    . ' COALESCE(u.abholung, \'abholen\') AS abholung'
    . ' FROM resources r LEFT JOIN zhl_uebergabe u ON u.resource_id = r.resource_id'
    . ' WHERE COALESCE(u.rueckgabe, \'abgeben\') <> \'nicht_noetig\''
    . '   AND COALESCE(u.abholung, \'abholen\') <> \'nicht_noetig\''
    . ' ORDER BY r.name'
)->fetchAll(PDO::FETCH_ASSOC);

$plan = [];
foreach ($geraete as $g) {
    $gross = false;
    foreach (GROSSE_GERAETE as $frag) {
        if (stripos((string)$g['name'], $frag) !== false) {
            $gross = true;
            break;
        }
    }
    $plan[(int)$g['resource_id']] = [
        'name' => (string)$g['name'],
        'orte' => $gross ? ['videostudio'] : array_keys($bySlug),
    ];
}

echo PHP_EOL . ($doSeed ? 'SEED — erlaubte Ablageorte je Gerät:' : 'VORSCHAU (ohne --seed wird nichts geschrieben):') . PHP_EOL;
foreach ($plan as $rid => $p) {
    printf("  %-58s  %s\n", mb_substr($p['name'], 0, 58), implode(' + ', $p['orte']));
}

if (!$doSeed) {
    echo PHP_EOL . 'DRY-RUN — Schema angelegt, Zuordnungen NICHT geschrieben.' . PHP_EOL;
    exit(0);
}

$ins = $db->prepare(
    'INSERT INTO zhl_uebergabe_ablageort (resource_id, location_id, created_at) VALUES (?,?,?)'
    . ' ON DUPLICATE KEY UPDATE resource_id = resource_id'
);
$now = gmdate('Y-m-d H:i:s');
$n = 0;
$db->beginTransaction();
try {
    foreach ($plan as $rid => $p) {
        foreach ($p['orte'] as $slug) {
            $ins->execute([$rid, $bySlug[$slug], $now]);
            $n++;
        }
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    echo 'FEHLER, Rollback: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
$gesamt = (int)$db->query('SELECT COUNT(*) FROM zhl_uebergabe_ablageort')->fetchColumn();
echo PHP_EOL . "OK    $n Zuordnungen verarbeitet, $gesamt Zeilen in zhl_uebergabe_ablageort." . PHP_EOL;
