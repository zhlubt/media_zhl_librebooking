<?php

/**
 * ZHL-Migration 037 — globaler Default für die Vorlauf-Toleranz.
 *
 * Hintergrund (Nutzer-Entscheidung 2026-09-30): Die native Vorlauffrist
 * (`resources.min_notice_time_add`) wurde auf die MINUTE geprüft, und zwar gegen den auf den
 * Abholtag vorgezogenen Reservierungsbeginn. Eine 7-Tage-Frist lehnte damit eine Abholung am
 * siebten Tag morgens ab („Der früheste zu reservierende Zeitpunkt ist 07.10.2026 16:02:22").
 * Fachlich richtig ist: Das ZHL kann nicht binnen 24 h reagieren, in sechs Tagen aber sehr wohl.
 *
 * Diese Migration setzt nur den globalen Default `zhl_settings['vorlauf_toleranz_h'] = 24`.
 * Ausgewertet wird er von {@see ZhlVorlauf}; die bereits vorhandene Spalte
 * `zhl_uebergabe.vorlauf_toleranz_h` (Migration 009, bis 09/2026 toter Code) überschreibt ihn
 * je Gerät, wenn sie > 0 ist.
 *
 * ACHTUNG — Wirkung auf Bestandsdaten: 15 Geräte tragen dort bereits 48 (DJI mics 1–7, Rode
 * Wireless GO II, Blackmagic Pocket Cam, ZHL Videostudio). Mit dieser Migration wird dieser Wert
 * erstmals wirksam: Diese Geräte verlangen dann 5 statt 7 Tage Vorlauf. Das ist gewollt
 * (Nutzer-Freigabe 2026-09-30) — wer es nicht will, setzt die Spalte vorher auf 0.
 *
 * Idempotent (ON DUPLICATE KEY UPDATE entfällt bewusst: ein bereits gepflegter Wert wird NICHT
 * überschrieben, damit ein Re-Run eine Admin-Änderung nicht zurückdreht).
 *
 * Aufruf:
 *   sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1' < 037_zhl_vorlauf_toleranz.php
 */

require_once '/var/www/private/config/db.php';

const TOLERANZ_KEY = 'vorlauf_toleranz_h';
const TOLERANZ_DEFAULT_H = 24;

$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sel = $db->prepare('SELECT v FROM zhl_settings WHERE k = ?');
$sel->execute([TOLERANZ_KEY]);
$current = $sel->fetchColumn();

if ($current !== false) {
    echo 'SKIP  zhl_settings[' . TOLERANZ_KEY . '] steht schon auf ' . $current . ' h' . PHP_EOL;
} else {
    $ins = $db->prepare('INSERT INTO zhl_settings (k, v, updated_at) VALUES (?, ?, ?)');
    $ins->execute([TOLERANZ_KEY, (string)TOLERANZ_DEFAULT_H, gmdate('Y-m-d H:i:s')]);
    echo 'OK    zhl_settings[' . TOLERANZ_KEY . '] = ' . TOLERANZ_DEFAULT_H . ' h angelegt' . PHP_EOL;
}

// Wirkung sichtbar machen: welche Geräte bekommen welche effektive Frist?
$globalH = (int)($current !== false ? $current : TOLERANZ_DEFAULT_H);
echo PHP_EOL . 'Effektive Vorlauffristen (Toleranz global ' . $globalH . ' h, Gerät > 0 gewinnt):' . PHP_EOL;

$rows = $db->query(
    'SELECT r.resource_id, r.name, r.min_notice_time_add AS notice,'
    . ' COALESCE(u.vorlauf_toleranz_h, 0) AS tol'
    . ' FROM resources r LEFT JOIN zhl_uebergabe u ON u.resource_id = r.resource_id'
    . ' WHERE r.min_notice_time_add IS NOT NULL AND r.min_notice_time_add > 0'
    . ' ORDER BY r.name'
)->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as $r) {
    $tolH = (int)$r['tol'] > 0 ? (int)$r['tol'] : $globalH;
    $eff = max(0, (int)$r['notice'] - $tolH * 3600);
    printf(
        "  %-58s  %4.1f Tage  -%3d h  ->  %4.1f Tage%s" . PHP_EOL,
        mb_substr((string)$r['name'], 0, 58),
        (int)$r['notice'] / 86400,
        $tolH,
        $eff / 86400,
        (int)$r['tol'] > 0 ? '  (Geraete-Override)' : ''
    );
}
