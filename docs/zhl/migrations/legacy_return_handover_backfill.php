<?php

/**
 * ⚠️ NICHT MEHR AUSFÜHREN — überholt durch Migration 023 (20.08.2026).
 *
 * Dieses Skript schrieb EINE Rückgabe-Zeile JE GERÄT. Seit Migration 023 gilt: eine Zeile je
 * BUCHUNG mit `resource_id = NULL`. Ein erneuter Lauf würde das Modell wieder zerstören, weil
 * seine NOT-EXISTS-Prüfung auf (reference_number, resource_id, type) bei NULL nie greift —
 * er legte für jedes Gerät erneut eine Zeile an. Der Guard unten verhindert das.
 */

/**
 * ZHL — Backfill fehlender zhl_booking_handover(type='return')-Zeilen für Ausleihen, die vor
 * Existenz des Übergabe-Moduls gebucht wurden (Altsystem-Übernahme buchung.zhl-ubt.de -> media,
 * Umstellung 2026-07-15). Ohne diese Zeile findet die Selbst-Rückgabe (zhl-return-lib.php,
 * zhl_return_open_items_for_user) und die Rückgaben-Agenda (ZhlRueckgabenPresenter) diese
 * Ausleihen nicht.
 *
 * Additiv, idempotent (per-Zeile NOT EXISTS-Check unmittelbar vor dem Insert), eine Transaktion
 * für den gesamten Lauf. Erzeugt PRO (reference_number, resource_id) einen frischen Token nach
 * demselben Muster wie ZhlBundleBookPresenter::persistHandover (bin2hex(random_bytes(16))).
 *
 * Lässt Geräte mit rueckgabe='abgeben_persoenlich' (persönliche/vereinbarte Übergabe) bewusst aus
 * -- die Selbst-Rückgabe-Abfrage schließt diesen Modus ohnehin aus (ZHL_RETURN_EXCLUDED_MODE),
 * ein Backfill dafür wäre wirkungslos und würde nur verwirren.
 *
 * Ausführung: read-only Diagnose zuerst (siehe return-backfill-scope.php), DANN erst dieses
 * Script, NACH einem frischen DB-Backup. Gibt am Ende die Liste erzeugter Token aus (Rollback:
 * DELETE FROM zhl_booking_handover WHERE handover_token IN (...); DELETE FROM zhl_handover_token
 * WHERE handover_token IN (...);).
 */

declare(strict_types=1);

if (PHP_SAPI === 'cli' && !in_array('--ich-weiss-was-ich-tue', $argv ?? [], true)) {
    fwrite(STDERR, "Abbruch: ueberholt durch Migration 023 (eine Handover-Zeile je Buchung).\n"
        . "Ein Lauf wuerde je Geraet erneut eine Rueckgabe-Zeile anlegen.\n");
    exit(1);
}

require_once '/var/www/private/config/db.php';
$pdo = get_db_connection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const EXCLUDED_MODE = 'abgeben_persoenlich';

$pdo->beginTransaction();
$createdTokens = [];
$skippedRaced = 0;

try {
    $select = $pdo->prepare(
        "SELECT ri.reference_number, rr.resource_id, ri.end_date, rs.owner_id
         FROM reservation_instances ri
         JOIN reservation_series rs ON rs.series_id = ri.series_id
         JOIN reservation_resources rr ON rr.series_id = ri.series_id
         LEFT JOIN zhl_uebergabe u ON u.resource_id = rr.resource_id
         WHERE ri.end_date >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)
           AND COALESCE(u.rueckgabe, 'abgeben') <> ?
           AND NOT EXISTS (
             SELECT 1 FROM zhl_booking_handover h
             WHERE h.reference_number = ri.reference_number
               AND h.resource_id = rr.resource_id
               AND h.type = 'return'
           )
         ORDER BY ri.end_date
         FOR UPDATE"
    );
    $select->execute([EXCLUDED_MODE]);
    $rows = $select->fetchAll(PDO::FETCH_ASSOC);

    $recheck = $pdo->prepare(
        "SELECT 1 FROM zhl_booking_handover WHERE reference_number = ? AND resource_id = ? AND type = 'return'"
    );
    $insTok = $pdo->prepare(
        "INSERT INTO zhl_handover_token (handover_token, user_id, reference_number, created_at)
         VALUES (?, ?, ?, ?)"
    );
    $insHandover = $pdo->prepare(
        "INSERT INTO zhl_booking_handover
            (handover_token, type, reference_number, resource_id, scheduled_start_utc,
             scheduled_end_utc, status, created_at, updated_at)
         VALUES (?, 'return', ?, ?, ?, ?, 'confirmed', ?, ?)"
    );

    $now = gmdate('Y-m-d H:i:s');
    foreach ($rows as $r) {
        $recheck->execute([$r['reference_number'], $r['resource_id']]);
        if ($recheck->fetch() !== false) {
            $skippedRaced++;
            continue;
        }

        $token = bin2hex(random_bytes(16));
        $insTok->execute([$token, (int)$r['owner_id'], $r['reference_number'], $now]);
        $insHandover->execute([
            $token,
            $r['reference_number'],
            (int)$r['resource_id'],
            $r['end_date'],
            $r['end_date'],
            $now,
            $now,
        ]);
        $createdTokens[] = $token;
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'BACKFILL FAILED, rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "CREATED=" . count($createdTokens) . "\n";
echo "SKIPPED_ALREADY_PRESENT=" . $skippedRaced . "\n";
echo "ROLLBACK_TOKENS=" . implode(',', $createdTokens) . "\n";
