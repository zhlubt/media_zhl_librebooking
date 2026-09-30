<?php

/**
 * ZHL-Migration 036 — zwei neue Sets (Bundles):
 *
 *  A) „Podcaststudio-Aufnahme" — Gegenstück zu Bundle 7 (Videostudio). Das Podcaststudio (rid 72)
 *     hat booking_mode='slot' → der Bundle-Flow leitet wie beim Videostudio direkt in die
 *     stundenweise Einzelbuchung um (ZhlBundleBookPresenter::firstSlotResource). Das Set dient also
 *     als Katalog-/Assistenten-Karte, nicht als Tages-Bundle.
 *
 *  B) „Moderation & Workshop" — kombinierte Buchung mehrerer Moderationsmaterialien in EINER
 *     Reservierung (bisher musste jede Pinnwand einzeln gebucht werden). Alle Geräte von
 *     schedule 6 tragen denselben Geräte-Typ „Moderationsmaterial" und unterscheiden sich nur im
 *     Attribut „Modell" → jede Position filtert per model_label (Mig 025) und bietet eine wählbare
 *     Menge (qty_min/qty_max).
 *
 * Idempotent: legt ein Bundle nur an, wenn der Name noch nicht existiert.
 * Teil B laeuft NUR mit dem Schalter --moderation (Paul-Entscheid 2026-09-24: erst Teil A).
 * Aufruf: sshpass -e ssh zhl-media 'cd /var/www/html && php -d display_errors=1 -- [--moderation]' < 036_....php
 */

require_once '/var/www/private/config/db.php';

$db = get_db_connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/** Legt ein Bundle inkl. Positionen an, falls der Name noch nicht vergeben ist. */
function ensure_bundle(PDO $db, array $bundle, array $items): void
{
    $sel = $db->prepare('SELECT id FROM zhl_bundle WHERE name = ?');
    $sel->execute([$bundle['name']]);
    $existing = $sel->fetchColumn();
    if ($existing !== false) {
        echo 'SKIP  „' . $bundle['name'] . '“ existiert bereits (id=' . $existing . ')' . PHP_EOL;
        return;
    }

    $db->beginTransaction();
    try {
        $ins = $db->prepare(
            'INSERT INTO zhl_bundle (name, use_case, difficulty, description, hint, einweisung_level,'
            . ' einweisung_text, einweisung_url, offer_schnitt, active, sort_order)'
            . ' VALUES (:name,:use_case,:difficulty,:description,:hint,:einweisung_level,'
            . ' :einweisung_text,:einweisung_url,:offer_schnitt,:active,:sort_order)'
        );
        $ins->execute($bundle);
        $bid = (int)$db->lastInsertId();

        $insItem = $db->prepare(
            'INSERT INTO zhl_bundle_item (bundle_id, type_label, model_label, quantity, qty_min, qty_max,'
            . ' required, alt_group, phase, note, sort_order)'
            . ' VALUES (:bundle_id,:type_label,:model_label,:quantity,:qty_min,:qty_max,'
            . ' :required,:alt_group,:phase,:note,:sort_order)'
        );
        foreach ($items as $it) {
            $it['bundle_id'] = $bid;
            $insItem->execute($it);
        }
        $db->commit();
        echo 'OK    „' . $bundle['name'] . '“ angelegt (id=' . $bid . ', ' . count($items) . ' Positionen)' . PHP_EOL;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// ---------------------------------------------------------------------------
// A) Podcaststudio — sort_order 6 wie Bundle 7, Tie-Break über die id stellt es direkt dahinter.
// ---------------------------------------------------------------------------
ensure_bundle($db, [
    'name' => 'Podcaststudio-Aufnahme',
    'use_case' => 'Im Podcaststudio aufnehmen',
    'difficulty' => 'einfach',
    'description' => null,
    'hint' => 'Raum Zapf 4.2.08, stundenweise buchbar (Mo–Fr 7–21 Uhr). Der Zugangscode kommt mit der Buchungsbestätigung per Mail.',
    'einweisung_level' => 'keine',
    'einweisung_text' => null,
    'einweisung_url' => '',
    'offer_schnitt' => 1,
    'active' => 1,
    'sort_order' => 6,
], [
    ['type_label' => 'Podcaststudio', 'model_label' => null, 'quantity' => 1, 'qty_min' => null, 'qty_max' => null,
        'required' => 1, 'alt_group' => null, 'phase' => 'main', 'note' => null, 'sort_order' => 0],
    ['type_label' => 'Schnitt-/VR-PC', 'model_label' => null, 'quantity' => 1, 'qty_min' => null, 'qty_max' => null,
        'required' => 0, 'alt_group' => null, 'phase' => 'main', 'note' => null, 'sort_order' => 2],
]);

// ---------------------------------------------------------------------------
// B) Moderation & Workshop — alle Positionen liegen auf schedule 6 (Analoge Moderation),
//    die Same-Schedule-Regel des Resolvers ist damit erfüllt.
//    Bestand: Metaplanwand 3x (rid 32–34), Moderationskoffer 1x (35), Moderationstasche 1x (36),
//    Flipchart 2x (30/31) → qty_max entspricht dem buchbaren Bestand.
// ---------------------------------------------------------------------------
if (!in_array('--moderation', $argv, true)) {
    echo 'SKIP  „Moderation & Workshop“ — ohne --moderation nicht angelegt' . PHP_EOL;
    echo "fertig\n";
    return;
}

ensure_bundle($db, [
    'name' => 'Moderation & Workshop',
    'use_case' => 'Workshop moderieren (Pinnwände, Koffer, Flipchart)',
    'difficulty' => 'einfach',
    'description' => null,
    'hint' => 'Mehrere Moderationsmaterialien in EINER Buchung — Menge je Position wählbar, Nicht-Benötigtes einfach abwählen.',
    'einweisung_level' => 'keine',
    'einweisung_text' => null,
    'einweisung_url' => '',
    'offer_schnitt' => 0,
    'active' => 1,
    'sort_order' => 9,
], [
    ['type_label' => 'Moderationsmaterial', 'model_label' => 'Metaplanwand', 'quantity' => 2, 'qty_min' => 1, 'qty_max' => 3,
        'required' => 1, 'alt_group' => null, 'phase' => 'main', 'note' => 'Pinnwand', 'sort_order' => 0],
    ['type_label' => 'Moderationsmaterial', 'model_label' => 'Moderationskoffer', 'quantity' => 1, 'qty_min' => null, 'qty_max' => null,
        'required' => 0, 'alt_group' => null, 'phase' => 'main', 'note' => null, 'sort_order' => 1],
    ['type_label' => 'Moderationsmaterial', 'model_label' => 'Moderationstasche', 'quantity' => 1, 'qty_min' => null, 'qty_max' => null,
        'required' => 0, 'alt_group' => null, 'phase' => 'main', 'note' => null, 'sort_order' => 2],
    ['type_label' => 'Moderationsmaterial', 'model_label' => 'Flipchart', 'quantity' => 1, 'qty_min' => 1, 'qty_max' => 2,
        'required' => 0, 'alt_group' => null, 'phase' => 'main', 'note' => null, 'sort_order' => 3],
]);

echo "fertig\n";
