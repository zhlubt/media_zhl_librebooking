<?php

/**
 * ZHL-Migration 039 — Hausdienst als dritter Transportweg + gemerkte Namen der Übergabe-Personen.
 *
 * Hintergrund (Paul 2026-10-21):
 *  - Hauspost ist für kleine Dinge (Mikrofon). Flipchart und Pinnwand bringt der Hausdienst, der
 *    einzeln beauftragt wird. Bisher gab es nur das Hauspost-Flag je Gerät.
 *  - In der Spalte „Zuständig" stand „Hilfskraft" statt „Ashqi Ahmed". Ursache: Die Namen kamen nur
 *    live aus dem Terminplaner (lesson_slots.php), und der liefert nur Personen, die GERADE freie
 *    Termine haben und aktiv sind. Ohne freie Termine bzw. nach Deaktivierung (Hanna Dindoyal,
 *    Linnea Suendorf) war der Name weg. `zhl_tp_member` merkt sich jeden gesehenen Namen.
 *
 * Neu:
 *  - `zhl_uebergabe.hausdienst_allowed` (0/1, Default 0)
 *  - `zhl_hauspost_request.kind` ('hauspost' | 'hausdienst', Default 'hauspost' = Bestand)
 *  - `zhl_tp_member` (member_id → name, role): Cache der Terminplaner-Namen
 *
 * Schalter:
 *  --seed        Moderationsmaterial umstellen: Flipchart + Metaplanwand nur Hausdienst,
 *                Moderationskoffer + -tasche zusätzlich Hausdienst (Hauspost bleibt).
 *  --seed-staff  Namen aus dem Terminplaner-Stand vom 30.09.2026 eintragen (nur IDs, die in
 *                zhl_booking_handover vorkommen; vorhandene Einträge bleiben unberührt).
 *
 * Idempotent, rein additiv. Ohne Schalter: nur Schema + Vorschau.
 *
 * Aufruf:
 *   sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1 -- [--seed] [--seed-staff]' < 039_zhl_hausdienst_und_teamnamen.php
 */

require_once '/var/www/private/config/db.php';

/** Terminplaner team_members (id → name), Stand Backup zhl_meet_20260930_160108. */
const TP_STAFF = [
    1 => 'Jonas Würdinger',
    2 => 'Paul Dölle',
    3 => 'Fabian Merks',
    4 => 'Hanna Müller',
    5 => 'Sandy Wilke',
    6 => 'Frank Meyer',
    7 => 'Dr. Anja Hager',
    8 => 'Arianna Mangili',
    9 => 'Hanna Dindoyal',
    10 => 'Linnea Suendorf',
    11 => 'Jana Bay',
    12 => 'Ashqi Ahmed',
    13 => 'Julius Haendle',
];

/** Modell-Namensfragmente (case-insensitiv gegen resources.name) → [hauspost, hausdienst]. */
const MODERATION_PLAN = [
    'Flipchart' => [0, 1],
    'Metaplanwand' => [0, 1],
    'Moderationskoffer' => [1, 1],
    'Moderationstasche' => [1, 1],
];

$argvList = $argv ?? [];
$doSeed = in_array('--seed', $argvList, true);
$doSeedStaff = in_array('--seed-staff', $argvList, true);

$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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

// --- 1. Schema ------------------------------------------------------------------------------

ensure_column($db, 'zhl_uebergabe', 'hausdienst_allowed', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER hauspost_allowed');
ensure_column($db, 'zhl_hauspost_request', 'kind', "VARCHAR(16) NOT NULL DEFAULT 'hauspost' COMMENT 'hauspost|hausdienst' AFTER user_id");

$db->exec(
    'CREATE TABLE IF NOT EXISTS zhl_tp_member ('
    . ' member_id INT UNSIGNED NOT NULL PRIMARY KEY,'
    . ' name VARCHAR(190) NOT NULL,'
    . ' role VARCHAR(16) NULL,'
    . ' updated_at DATETIME NOT NULL'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
echo 'OK    Tabelle zhl_tp_member vorhanden' . PHP_EOL;

// --- 2. Moderationsmaterial -----------------------------------------------------------------

$rows = $db->query(
    'SELECT r.resource_id, r.name, u.hauspost_allowed, u.hausdienst_allowed'
    . ' FROM resources r JOIN zhl_uebergabe u ON u.resource_id = r.resource_id ORDER BY r.name'
)->fetchAll(PDO::FETCH_ASSOC);
$plan = [];
foreach ($rows as $r) {
    foreach (MODERATION_PLAN as $frag => [$hp, $hd]) {
        if (stripos((string)$r['name'], $frag) !== false) {
            $plan[(int)$r['resource_id']] = ['name' => (string)$r['name'], 'hp' => $hp, 'hd' => $hd,
                'alt' => (int)$r['hauspost_allowed'] . '/' . (int)$r['hausdienst_allowed']];
            break;
        }
    }
}
echo PHP_EOL . ($doSeed ? 'SEED' : 'VORSCHAU') . ' — Moderationsmaterial (Hauspost/Hausdienst, alt → neu):' . PHP_EOL;
foreach ($plan as $rid => $p) {
    printf("  %4d  %-30s  %s → %d/%d\n", $rid, mb_substr($p['name'], 0, 30), $p['alt'], $p['hp'], $p['hd']);
}
if ($doSeed && $plan) {
    $up = $db->prepare('UPDATE zhl_uebergabe SET hauspost_allowed = ?, hausdienst_allowed = ?, updated_at = NOW() WHERE resource_id = ?');
    $db->beginTransaction();
    try {
        foreach ($plan as $rid => $p) {
            $up->execute([$p['hp'], $p['hd'], $rid]);
        }
        $db->commit();
        echo 'OK    ' . count($plan) . ' Geräte umgestellt' . PHP_EOL;
    } catch (Throwable $e) {
        $db->rollBack();
        echo 'FEHLER, Rollback: ' . $e->getMessage() . PHP_EOL;
        exit(1);
    }
}

// --- 3. Namen der Übergabe-Personen ---------------------------------------------------------

// Rolle (primary = Hilfskraft, backup = Team) aus der jüngsten Übergabe-Zeile der Person.
$used = $db->query(
    'SELECT h.staff_member_id AS mid, MAX(h.id) AS last_id FROM zhl_booking_handover h'
    . ' WHERE h.staff_member_id IS NOT NULL AND h.staff_member_id > 0 GROUP BY h.staff_member_id ORDER BY h.staff_member_id'
)->fetchAll(PDO::FETCH_ASSOC);
$roleOf = $db->prepare('SELECT staff_role FROM zhl_booking_handover WHERE id = ?');
echo PHP_EOL . ($doSeedStaff ? 'SEED' : 'VORSCHAU') . ' — Namen für Übergabe-Personen:' . PHP_EOL;
$ins = $db->prepare(
    'INSERT INTO zhl_tp_member (member_id, name, role, updated_at) VALUES (?, ?, ?, NOW())'
    . ' ON DUPLICATE KEY UPDATE member_id = member_id'
);
foreach ($used as $u) {
    $mid = (int)$u['mid'];
    $roleOf->execute([(int)$u['last_id']]);
    $role = ((string)$roleOf->fetchColumn()) === 'primary' ? 'primary' : 'backup';
    $name = TP_STAFF[$mid] ?? null;
    printf("  %3d  %-22s %s\n", $mid, $name ?? '(unbekannt — bleibt Rolle)', $role);
    if ($doSeedStaff && $name !== null) {
        $ins->execute([$mid, $name, $role]);
    }
}
if (!$doSeed && !$doSeedStaff) {
    echo PHP_EOL . 'DRY-RUN — Schema angelegt, Daten NICHT geschrieben.' . PHP_EOL;
}
