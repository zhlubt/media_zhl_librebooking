<?php

/**
 * 035: Ressource „ZHL Podcaststudio" anlegen (2026-09-17, Plan: docs/zhl/PLAN-2026-09-17-PODCASTSTUDIO-UND-ZUGANGSHINWEIS.md).
 *
 * Raum ohne Einführung und ohne Abholung, buchbar Mo–Fr in Stunden-Slots 07–21 Uhr (Wochen-Raster wie
 * Videostudio). Eigener Schedule mit TAGES-Layout: time_blocks tragen day_of_week 0=So … 6=Sa, KEIN
 * NULL-Block (gemischte Layouts liest ScheduleLayout nicht sauber). Sa/So = ein gesperrter 00–00-Block.
 *
 * Konfigurationsspalten von resources/schedules werden von der Vorlage (Videostudio) kopiert und nur
 * die unten genannten Felder überschrieben — so erbt der Raum z. B. additional_properties
 * (MaxConcurrentReservations=1), Credits und Kalender-Abo-Einstellungen.
 *
 * Modi (im Container, App-Wurzel /var/www/html):
 *   php docs/zhl/migrations/035_zhl_podcaststudio_resource.php               Dry-Run: Ist-Zustand + Plan
 *   php docs/zhl/migrations/035_zhl_podcaststudio_resource.php --create      anlegen, VORBEREITET (status 2 =
 *                                                                            nicht verfügbar, autoassign 0, keine
 *                                                                            Nutzerrechte): nicht im öffentlichen
 *                                                                            Katalog (nur status 1), für Nicht-Admins
 *                                                                            unsichtbar, Admins können zhl-book.php
 *                                                                            prüfen (loadResource blendet nur status 0 aus).
 *                                                                            Nebenwirkung: Admin-Ansichten (Dashboard,
 *                                                                            Bundle-Admin) und ggf. der native Kalender
 *                                                                            zeigen status 2 — Zustand nur kurz halten.
 *   php docs/zhl/migrations/035_zhl_podcaststudio_resource.php --activate    sichtbar + buchbar: status 1,
 *                                                                            autoassign 1, Rechte = exakt die
 *                                                                            Rechte-Zeilen der Vorlage
 *   php docs/zhl/migrations/035_zhl_podcaststudio_resource.php --deactivate  Rollback nach Freischaltung:
 *                                                                            status 0, autoassign 0 (löscht nichts)
 * Jeder Schreib-Modus läuft in einer Transaktion und endet mit einem Read-back (Exit 1 bei Abweichung).
 * Physisches Löschen ist bewusst nicht eingebaut — nach echten Buchungen würde es Reservierungen kaskadieren.
 */

declare(strict_types=1);

const NAME = 'ZHL Podcaststudio';
const TYPE_LABEL = 'Podcaststudio';
const TEMPLATE_RESOURCE_NAME = 'ZHL Videostudio';
const OPEN_FROM_HOUR = 7;
const OPEN_TO_HOUR = 21;
const WEEKDAYS_OPEN = [1, 2, 3, 4, 5];   // DayOfWeek: 0=So … 6=Sa
const CODE_RESERVABLE = 1;               // SchedulePeriod::RESERVABLE
const CODE_BLOCKED = 2;                  // SchedulePeriod::NONRESERVABLE
const STATUS_HIDDEN = 0;       // ResourceStatus::HIDDEN
const STATUS_AVAILABLE = 1;    // ResourceStatus::AVAILABLE
const STATUS_PREPARED = 2;     // ResourceStatus::UNAVAILABLE
const PERMISSION_FULL = 0;

// Jeder unerwartete Fehler (Config, Vorlage fehlt, Guard) → Exit 1 statt 255 mit Stacktrace.
set_exception_handler(function (Throwable $e) {
    fwrite(STDERR, 'FEHLER: ' . $e->getMessage() . "\n");
    exit(1);
});

$mode = $argv[1] ?? '';
if (!in_array($mode, ['', '--create', '--activate', '--deactivate'], true)) {
    fwrite(STDERR, "Unbekannter Modus: $mode\n");
    exit(2);
}

$conf = @require __DIR__ . '/../../../config/config.php';
$db = is_array($conf) ? ($conf['settings']['database'] ?? []) : [];
$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $db['hostspec'] ?? '127.0.0.1', $db['name'] ?? ''),
    $db['user'] ?? '',
    $db['password'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

function one(PDO $pdo, string $sql, array $args = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetch();
}

function all(PDO $pdo, string $sql, array $args = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

function attrId(PDO $pdo, string $label): int
{
    $r = one($pdo, 'SELECT custom_attribute_id FROM custom_attributes WHERE display_label = ? AND attribute_category = 4', [$label]);
    if (!$r) {
        throw new RuntimeException("Ressourcen-Attribut „$label\" fehlt");
    }
    return (int)$r['custom_attribute_id'];
}

function uniquePublicId(PDO $pdo, string $table): string
{
    do {
        $id = bin2hex(random_bytes(10));
    } while (one($pdo, "SELECT 1 FROM $table WHERE public_id = ?", [$id]));
    return $id;
}

/** INSERT als Kopie einer Vorlagenzeile; $pk wird weggelassen, $override gewinnt. */
function insertCopy(PDO $pdo, string $table, string $pk, array $template, array $override): int
{
    $row = array_merge($template, $override);
    unset($row[$pk]);
    $cols = array_keys($row);
    $sql = sprintf(
        'INSERT INTO %s (%s) VALUES (%s)',
        $table,
        implode(',', array_map(fn ($c) => "`$c`", $cols)),
        implode(',', array_fill(0, count($cols), '?'))
    );
    $pdo->prepare($sql)->execute(array_values($row));
    return (int)$pdo->lastInsertId();
}

/** Erwartete Blöcke je Wochentag: [start, end, code]. */
function plannedBlocks(): array
{
    $plan = [];
    foreach (range(0, 6) as $day) {
        if (!in_array($day, WEEKDAYS_OPEN, true)) {
            $plan[$day] = [['00:00:00', '00:00:00', CODE_BLOCKED]];
            continue;
        }
        $blocks = [['00:00:00', sprintf('%02d:00:00', OPEN_FROM_HOUR), CODE_BLOCKED]];
        for ($h = OPEN_FROM_HOUR; $h < OPEN_TO_HOUR; $h++) {
            $blocks[] = [sprintf('%02d:00:00', $h), sprintf('%02d:00:00', $h + 1), CODE_RESERVABLE];
        }
        $blocks[] = [sprintf('%02d:00:00', OPEN_TO_HOUR), '00:00:00', CODE_BLOCKED];
        $plan[$day] = $blocks;
    }
    return $plan;
}

$tplRes = one($pdo, 'SELECT * FROM resources WHERE name = ?', [TEMPLATE_RESOURCE_NAME]);
if (!$tplRes) {
    throw new RuntimeException('Vorlage „' . TEMPLATE_RESOURCE_NAME . '" nicht gefunden');
}
$tplRid = (int)$tplRes['resource_id'];
$tplSched = one($pdo, 'SELECT * FROM schedules WHERE schedule_id = ?', [(int)$tplRes['schedule_id']]);
$tplLayout = one($pdo, 'SELECT * FROM layouts WHERE layout_id = ?', [(int)$tplSched['layout_id']]);
$typAttr = attrId($pdo, 'Geräte-Typ');
$modellAttr = attrId($pdo, 'Modell');

$existing = all($pdo, 'SELECT resource_id, schedule_id, status_id, autoassign FROM resources WHERE name = ?', [NAME]);
if (count($existing) > 1) {
    throw new RuntimeException('Mehr als eine Ressource „' . NAME . '" — manuell klären');
}
$foreignType = all(
    $pdo,
    'SELECT v.entity_id FROM custom_attribute_values v JOIN resources r ON r.resource_id = v.entity_id
     WHERE v.custom_attribute_id = ? AND v.attribute_value = ? AND r.name <> ?',
    [$typAttr, TYPE_LABEL, NAME]
);
if ($foreignType) {
    throw new RuntimeException('Geräte-Typ „' . TYPE_LABEL . '" hängt schon an anderen Ressourcen: ' . json_encode($foreignType));
}

echo "Vorlage: rid $tplRid, schedule {$tplSched['schedule_id']}, layout {$tplLayout['layout_id']} ({$tplLayout['timezone']})\n";
echo 'Ist: ' . ($existing ? json_encode($existing[0]) : 'keine Ressource „' . NAME . '"') . "\n";

/** Prüft den Zustand vollständig; $expectStatus bestimmt autoassign- und Rechte-Erwartung. */
function readBack(PDO $pdo, int $rid, int $tplRid, int $expectStatus): bool
{
    $ok = true;
    $fail = function (string $msg) use (&$ok) {
        $ok = false;
        echo "  !! $msg\n";
    };
    $r = one($pdo, 'SELECT * FROM resources WHERE resource_id = ?', [$rid]);
    $s = one($pdo, 'SELECT * FROM schedules WHERE schedule_id = ?', [(int)$r['schedule_id']]);
    $l = one($pdo, 'SELECT * FROM layouts WHERE layout_id = ?', [(int)$s['layout_id']]);
    echo "  resource $rid: status={$r['status_id']} autoassign={$r['autoassign']} schedule={$r['schedule_id']} public_id={$r['public_id']}\n";
    echo "  schedule {$s['schedule_id']} „{$s['name']}\": layout={$s['layout_id']} weekdaystart={$s['weekdaystart']} public_id={$s['public_id']}\n";
    if ((int)$r['status_id'] !== $expectStatus) {
        $fail("status_id {$r['status_id']} ≠ $expectStatus");
    }
    $expectAutoassign = $expectStatus === STATUS_AVAILABLE ? 1 : 0;
    if ((int)$r['autoassign'] !== $expectAutoassign) {
        $fail("autoassign {$r['autoassign']} ≠ $expectAutoassign");
    }
    if ((int)$l['layout_type'] !== 0) {
        $fail('layout_type ≠ 0');
    }

    // Layout: exakt der Plan, keine NULL-Tage.
    $rows = all($pdo, 'SELECT day_of_week, start_time, end_time, availability_code FROM time_blocks WHERE layout_id = ? ORDER BY day_of_week, start_time', [(int)$l['layout_id']]);
    $got = [];
    foreach ($rows as $b) {
        if ($b['day_of_week'] === null) {
            $fail('time_block mit day_of_week NULL');
            continue;
        }
        $got[(int)$b['day_of_week']][] = [$b['start_time'], $b['end_time'], (int)$b['availability_code']];
    }
    $plan = plannedBlocks();
    $unexpectedDays = array_diff(array_keys($got), array_keys($plan));
    if ($unexpectedDays) {
        $fail('unerwartete Wochentage: ' . implode(',', $unexpectedDays));
    }
    if (count($rows) !== array_sum(array_map('count', $plan))) {
        $fail('Anzahl time_blocks weicht ab');
    }
    foreach ($plan as $day => $blocks) {
        // 00–07 sortiert vor 07–08 …; der 21–00-Block hat start 21:00 und landet korrekt am Ende.
        if (($got[$day] ?? []) !== $blocks) {
            $fail("Tag $day weicht ab: " . json_encode($got[$day] ?? []));
        }
    }
    echo '  time_blocks: ' . count($rows) . ' (erwartet ' . array_sum(array_map('count', $plan)) . ")\n";

    $attrs = all($pdo, "SELECT a.display_label, v.attribute_value FROM custom_attribute_values v JOIN custom_attributes a ON a.custom_attribute_id = v.custom_attribute_id WHERE v.entity_id = ? AND v.attribute_category = 4 ORDER BY a.display_label", [$rid]);
    echo '  attribute: ' . json_encode($attrs, JSON_UNESCAPED_UNICODE) . "\n";
    $typ = array_values(array_filter($attrs, fn ($a) => $a['display_label'] === 'Geräte-Typ'));
    if (count($typ) !== 1 || $typ[0]['attribute_value'] !== TYPE_LABEL) {
        $fail('Geräte-Typ nicht genau einmal „' . TYPE_LABEL . '"');
    }

    $ue = one($pdo, 'SELECT abholung, einfuehrung, booking_mode, rueckgabe FROM zhl_uebergabe WHERE resource_id = ?', [$rid]);
    echo '  zhl_uebergabe: ' . json_encode($ue) . "\n";
    if (!$ue || $ue['abholung'] !== 'nicht_noetig' || $ue['einfuehrung'] !== 'keine' || $ue['booking_mode'] !== 'slot') {
        $fail('zhl_uebergabe falsch');
    }

    $sig = fn (int $id) => array_map(fn ($u) => $u['user_id'] . '/' . $u['permission_id'] . '/' . $u['permission_type'], all($pdo, 'SELECT user_id, permission_id, permission_type FROM user_resource_permissions WHERE resource_id = ? ORDER BY user_id', [$id]));
    $mine = $sig($rid);
    $tpl = $sig($tplRid);
    echo '  Nutzerrechte: ' . count($mine) . ' (Vorlage ' . count($tpl) . ")\n";
    if ($expectStatus === STATUS_AVAILABLE) {
        // Exakt dieselbe Nutzermenge mit denselben Rechten wie die Vorlage — nicht nur „mindestens so viele".
        if ($mine !== $tpl) {
            $fail('Nutzerrechte weichen von der Vorlage ab (+' . count(array_diff($mine, $tpl)) . ' / -' . count(array_diff($tpl, $mine)) . ')');
        }
    } elseif ($expectStatus === STATUS_PREPARED && $mine) {
        $fail('vorbereitete Ressource darf keine Nutzerrechte haben');
    }
    return $ok;
}

if ($mode === '') {
    echo "\nPlan --create: Layout (" . array_sum(array_map('count', plannedBlocks())) . " Blöcke, Mo–Fr "
        . OPEN_FROM_HOUR . '–' . OPEN_TO_HOUR . " Uhr), Schedule „Podcaststudio\", Ressource „" . NAME . "\" vorbereitet (status 2),\n"
        . "Attribute Geräte-Typ/Modell, zhl_uebergabe (keine Einführung/Abholung, slot).\n"
        . "Plan --activate: status 1, autoassign 1, Nutzerrechte wie rid $tplRid.\n";
    if ($existing) {
        echo "\nRead-back:\n";
        $dryOk = readBack($pdo, (int)$existing[0]['resource_id'], $tplRid, (int)$existing[0]['status_id']);
        echo "\nDRY-RUN — nichts geschrieben.\n";
        exit($dryOk ? 0 : 1);
    }
    echo "\nDRY-RUN — nichts geschrieben.\n";
    exit(0);
}

if ($mode === '--create') {
    if ($existing) {
        // Erneutes --create ist nur im vorbereiteten Zustand „ok" — eine aktivierte/versteckte Ressource meldet Abweichung.
        echo "Ressource existiert bereits (rid {$existing[0]['resource_id']}) — nichts angelegt.\n";
        exit(readBack($pdo, (int)$existing[0]['resource_id'], $tplRid, STATUS_PREPARED) ? 0 : 1);
    }
    $pdo->beginTransaction();
    try {
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO layouts (timezone, layout_type) VALUES (?, 0)')->execute([$tplLayout['timezone']]);
        $layoutId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO time_blocks (label, end_label, availability_code, layout_id, start_time, end_time, day_of_week) VALUES (NULL, NULL, ?, ?, ?, ?, ?)');
        foreach (plannedBlocks() as $day => $blocks) {
            foreach ($blocks as [$start, $end, $code]) {
                $ins->execute([$code, $layoutId, $start, $end, $day]);
            }
        }

        $scheduleId = insertCopy($pdo, 'schedules', 'schedule_id', $tplSched, [
            'name' => 'Podcaststudio',
            'isdefault' => 0,
            'layout_id' => $layoutId,
            'legacyid' => null,
            'public_id' => uniquePublicId($pdo, 'schedules'),
        ]);

        $rid = insertCopy($pdo, 'resources', 'resource_id', $tplRes, [
            'name' => NAME,
            'location' => 'Podcaststudio Zapf 4.2.08',
            'description' => "Podcaststudio im Haus 4, Bürocenter Bayreuth Süd (Zapf Haus)\n"
                . "Zoom PodTrak P4next, zwei Podcast-Mikrofone an Schwenkarmen, Kopfhörer\n"
                . "Selbst-Zugang: Transponder im Tresor neben der Tür, Code kommt mit der Buchungsbestätigung\n"
                . 'Anleitung: https://media.zhl-ubt.de/Web/tutorials/podcaststudio/',
            'notes' => null,
            'image_name' => null,
            'schedule_id' => $scheduleId,
            'legacyid' => null,
            'public_id' => uniquePublicId($pdo, 'resources'),
            'status_id' => STATUS_PREPARED,
            'resource_status_reason_id' => null,
            'autoassign' => 0,
            'date_created' => $now,
            'last_modified' => $now,
        ]);

        $cav = $pdo->prepare('INSERT INTO custom_attribute_values (custom_attribute_id, attribute_value, entity_id, attribute_category) VALUES (?, ?, ?, 4)');
        $cav->execute([$typAttr, TYPE_LABEL, $rid]);
        $cav->execute([$modellAttr, NAME, $rid]);

        $pdo->prepare(
            "INSERT INTO zhl_uebergabe (resource_id, abholung, abholort, einfuehrung, einfuehrung_typ, tp_member_id, vorlauf_toleranz_h, booking_mode, updated_at, hauspost_allowed, rueckgabeort, rueckgabe, max_nutzung_tage, max_puffer_tage)
             VALUES (?, 'nicht_noetig', NULL, 'keine', NULL, NULL, 0, 'slot', NOW(), 0, NULL, 'abgeben', NULL, NULL)"
        )->execute([$rid]);

        echo "Angelegt: layout $layoutId, schedule $scheduleId, resource $rid (vorbereitet)\nRead-back:\n";
        if (!readBack($pdo, $rid, $tplRid, STATUS_PREPARED)) {
            throw new RuntimeException('Read-back fehlgeschlagen');
        }
        $pdo->commit();
        echo "COMMIT ok. IDs: RESOURCE_ID=$rid SCHEDULE_ID=$scheduleId LAYOUT_ID=$layoutId\n";
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, 'FEHLER, rollback: ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

if (!$existing) {
    fwrite(STDERR, "Ressource fehlt — zuerst --create.\n");
    exit(1);
}
$rid = (int)$existing[0]['resource_id'];

$pdo->beginTransaction();
try {
    if ($mode === '--activate') {
        $pdo->prepare('UPDATE resources SET status_id = ?, autoassign = 1, last_modified = ? WHERE resource_id = ?')
            ->execute([STATUS_AVAILABLE, gmdate('Y-m-d H:i:s'), $rid]);
        $grant = $pdo->prepare(
            'INSERT INTO user_resource_permissions (user_id, resource_id, permission_id, permission_type)
             SELECT u.user_id, ?, u.permission_id, u.permission_type FROM user_resource_permissions u
             WHERE u.resource_id = ?
               AND NOT EXISTS (SELECT 1 FROM user_resource_permissions v WHERE v.user_id = u.user_id AND v.resource_id = ?)'
        );
        // Alle Rechte-Zeilen der Vorlage (Full UND View) — der Read-back verlangt exakte Gleichheit. Abweichende
        // Alt-Rechte am Ziel werden bewusst NICHT gelöscht: der Read-back schlägt fehl, die Aktivierung rollt zurück.
        $grant->execute([$rid, $tplRid, $rid]);
        echo 'Rechte vergeben: ' . $grant->rowCount() . "\n";
        $expect = STATUS_AVAILABLE;
    } else {
        $pdo->prepare('UPDATE resources SET status_id = ?, autoassign = 0, last_modified = ? WHERE resource_id = ?')
            ->execute([STATUS_HIDDEN, gmdate('Y-m-d H:i:s'), $rid]);
        $expect = STATUS_HIDDEN;
    }
    echo "Read-back:\n";
    if (!readBack($pdo, $rid, $tplRid, $expect)) {
        throw new RuntimeException('Read-back fehlgeschlagen');
    }
    $pdo->commit();
    echo "COMMIT ok ($mode, rid $rid).\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'FEHLER, rollback: ' . $e->getMessage() . "\n");
    exit(1);
}
