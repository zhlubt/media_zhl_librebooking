<?php

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlBundleResolver.php');

require_once(ROOT_DIR . 'lib/Config/namespace.php');
require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'lib/Database/namespace.php');

/**
 * Admin-Pflege der Bundles (Dashboard v2c). CRUD über zhl_bundle/zhl_bundle_item.
 * Nur Schreibzugriff per POST + CSRF (von der Page erzwungen). Prepared Statements.
 * Geräte-Typ wird aus den vorhandenen „Geräte-Typ"-Attributwerten als Auswahl angeboten
 * (konsistente Typen statt Freitext — teilweise Härtung des Codex-Hinweises).
 */
class ZhlBundlesAdminPresenter
{
    private $page;

    private const DIFFICULTIES = ['einfach', 'fortgeschritten', 'profi'];
    private const EINWEISUNG_LEVELS = ['keine', 'empfehlenswert', 'zwingend', 'beratung'];

    public function __construct($page)
    {
        $this->page = $page;
    }

    /** @return string Status-Meldung (für Post-Redirect-Get) */
    public function HandlePost()
    {
        $db = ServiceLocator::GetDatabase();
        $action = $this->post('action');

        switch ($action) {
            case 'create_bundle':
                $name = trim($this->post('name'));
                if ($name === '') {
                    return 'Name fehlt — Bundle nicht angelegt.';
                }
                $cmd = new AdHocCommand('INSERT INTO zhl_bundle (name, use_case, difficulty, hint, einweisung_level, einweisung_text, einweisung_url, offer_schnitt, active, sort_order) VALUES (@n,@u,@d,@h,@el,@et,@eu,@os,1,@s)');
                $cmd->AddParameter(new Parameter('@n', $name));
                $cmd->AddParameter(new Parameter('@u', trim($this->post('use_case'))));
                $cmd->AddParameter(new Parameter('@d', $this->difficulty($this->post('difficulty'))));
                $cmd->AddParameter(new Parameter('@h', trim($this->post('hint'))));
                $cmd->AddParameter(new Parameter('@el', $this->einweisungLevel($this->post('einweisung_level'))));
                $cmd->AddParameter(new Parameter('@et', trim($this->post('einweisung_text'))));
                $cmd->AddParameter(new Parameter('@eu', trim($this->post('einweisung_url'))));
                $cmd->AddParameter(new Parameter('@os', $this->post('offer_schnitt') ? 1 : 0));
                $cmd->AddParameter(new Parameter('@s', $this->int($this->post('sort_order'), 0, 0, 9999)));
                $db->Execute($cmd);
                return 'Bundle „' . $name . '" angelegt.';

            case 'update_bundle':
                $id = $this->int($this->post('bundle_id'), 0, 1, PHP_INT_MAX);
                if (!$id) {
                    return 'Ungültige Bundle-ID.';
                }
                $cmd = new AdHocCommand('UPDATE zhl_bundle SET name=@n, use_case=@u, difficulty=@d, hint=@h, einweisung_level=@el, einweisung_text=@et, einweisung_url=@eu, offer_schnitt=@os, sort_order=@s WHERE id=@id');
                $cmd->AddParameter(new Parameter('@n', trim($this->post('name'))));
                $cmd->AddParameter(new Parameter('@u', trim($this->post('use_case'))));
                $cmd->AddParameter(new Parameter('@d', $this->difficulty($this->post('difficulty'))));
                $cmd->AddParameter(new Parameter('@h', trim($this->post('hint'))));
                $cmd->AddParameter(new Parameter('@el', $this->einweisungLevel($this->post('einweisung_level'))));
                $cmd->AddParameter(new Parameter('@et', trim($this->post('einweisung_text'))));
                $cmd->AddParameter(new Parameter('@eu', trim($this->post('einweisung_url'))));
                $cmd->AddParameter(new Parameter('@os', $this->post('offer_schnitt') ? 1 : 0));
                $cmd->AddParameter(new Parameter('@s', $this->int($this->post('sort_order'), 0, 0, 9999)));
                $cmd->AddParameter(new Parameter('@id', $id));
                $db->Execute($cmd);
                return 'Bundle gespeichert.';

            case 'toggle_active':
                $id = $this->int($this->post('bundle_id'), 0, 1, PHP_INT_MAX);
                if ($id) {
                    $cmd = new AdHocCommand('UPDATE zhl_bundle SET active = 1 - active WHERE id=@id');
                    $cmd->AddParameter(new Parameter('@id', $id));
                    $db->Execute($cmd);
                }
                return 'Sichtbarkeit umgeschaltet.';

            case 'delete_bundle':
                $id = $this->int($this->post('bundle_id'), 0, 1, PHP_INT_MAX);
                if ($id) {
                    $cmd = new AdHocCommand('DELETE FROM zhl_bundle WHERE id=@id');
                    $cmd->AddParameter(new Parameter('@id', $id));
                    $db->Execute($cmd);
                }
                return 'Bundle gelöscht.';

            case 'add_item':
                $bid = $this->int($this->post('bundle_id'), 0, 1, PHP_INT_MAX);
                $type = trim($this->post('type_label'));
                if (!$bid || $type === '') {
                    return 'Typ fehlt — Position nicht hinzugefügt.';
                }
                // Nur echte Geräte-Typen erlauben (kein Freitext) — sonst zeigt die Position ins Leere.
                if (!in_array($type, $this->knownTypes($db), true)) {
                    return 'Unbekannter Geräte-Typ „' . $type . '" — bitte einen vorhandenen Typ aus der Liste wählen.';
                }
                // Modellfilter (Migration 025): leer = jedes Modell des Typs. Nur echte Modelle
                // zulassen — ein Tippfehler ließe die Position sonst ins Leere zeigen.
                $model = trim($this->post('model_label'));
                if ($model !== '' && !in_array($model, $this->knownModels($db, $type), true)) {
                    return 'Unbekanntes Modell „' . $model . '" für den Typ „' . $type . '".';
                }
                $qty = $this->int($this->post('quantity'), 1, 1, 999);
                $qmin = $this->post('qty_min') !== '' ? $this->int($this->post('qty_min'), 1, 1, 999) : null;
                $qmax = $this->post('qty_max') !== '' ? $this->int($this->post('qty_max'), 1, 1, 999) : null;
                if (($qmin === null) !== ($qmax === null)) {
                    return 'Mengenbereich unvollständig — bitte Minimum UND Maximum angeben '
                        . '(eine einzelne Grenze bliebe wirkungslos).';
                }
                if ($qmin !== null && $qmax !== null && $qmax < $qmin) {
                    return 'Mengenbereich ungültig — das Maximum liegt unter dem Minimum.';
                }
                // Vorbelegung muss im Bereich liegen, sonst wird sie beim Buchen still geklemmt.
                if ($qmin !== null && $qmax !== null) {
                    $qty = max($qmin, min($qmax, $qty));
                }
                $cmd = new AdHocCommand('INSERT INTO zhl_bundle_item (bundle_id, type_label, model_label, quantity, qty_min, qty_max, required, note, sort_order) VALUES (@b,@t,@m,@q,@qmin,@qmax,@r,@n,@s)');
                $cmd->AddParameter(new Parameter('@b', $bid));
                $cmd->AddParameter(new Parameter('@t', $type));
                $cmd->AddParameter(new Parameter('@m', $model !== '' ? $model : null));
                $cmd->AddParameter(new Parameter('@q', $qty));
                $cmd->AddParameter(new Parameter('@qmin', $qmin));
                $cmd->AddParameter(new Parameter('@qmax', $qmax));
                $cmd->AddParameter(new Parameter('@r', $this->post('required') ? 1 : 0));
                $cmd->AddParameter(new Parameter('@n', trim($this->post('note'))));
                $cmd->AddParameter(new Parameter('@s', $this->int($this->post('sort_order'), 0, 0, 9999)));
                $db->Execute($cmd);
                return 'Position hinzugefügt.';

            case 'delete_item':
                $iid = $this->int($this->post('item_id'), 0, 1, PHP_INT_MAX);
                if ($iid) {
                    $cmd = new AdHocCommand('DELETE FROM zhl_bundle_item WHERE id=@id');
                    $cmd->AddParameter(new Parameter('@id', $iid));
                    $db->Execute($cmd);
                }
                return 'Position entfernt.';
        }
        return '';
    }

    public function Load()
    {
        $db = ServiceLocator::GetDatabase();

        $bundles = [];
        $reader = $db->Query(new AdHocCommand('SELECT id, name, use_case, difficulty, hint, einweisung_level, einweisung_text, einweisung_url, offer_schnitt, active, sort_order FROM zhl_bundle ORDER BY sort_order, name'));
        while ($row = $reader->GetRow()) {
            $row['items'] = [];
            $bundles[(int)$row['id']] = $row;
        }
        $reader->Free();

        // Auflösungs-Karten: Typ→Geräte und konkrete Gerätenamen (damit der Admin SIEHT, was
        // hinter jeder Position steckt — keine Rätsel mehr beim Pflegen).
        $typeToDevices = $this->typeToDevices($db);
        $resById = $this->resourceNames($db);
        // Einmal laden, nicht je Position — sonst drei Abfragen pro modellgefilterter Zeile.
        $typeMap = ZhlBundleResolver::TypeMap();
        $modelMap = ZhlBundleResolver::ModelMap();

        $reader = $db->Query(new AdHocCommand('SELECT id, bundle_id, type_label, model_label, quantity, qty_min, qty_max, required, alt_group, alt_mode, note, sort_order, specific_resource_id FROM zhl_bundle_item ORDER BY bundle_id, sort_order, id'));
        while ($row = $reader->GetRow()) {
            $bid = (int)$row['bundle_id'];
            if (!isset($bundles[$bid])) {
                continue;
            }
            // Verknüpfte Geräte ermitteln: konkretes Gerät > Packliste (Menge 0) > Typ-Auflösung.
            $specificId = (int)($row['specific_resource_id'] ?? 0);
            if ($specificId > 0) {
                $row['resolvedKind'] = 'specific';
                $names = [$resById[$specificId] ?? ('#' . $specificId)];
            } elseif ((int)$row['quantity'] === 0) {
                $row['resolvedKind'] = 'packlist';
                $names = [];
            } else {
                $names = $typeToDevices[$row['type_label']] ?? [];
                // Mit Modellfilter zeigt die Position NICHT auf alle Geräte des Typs, sondern nur
                // auf die dieses Modells — sonst behauptet der Editor mehr, als die Position bucht.
                $model = trim((string)($row['model_label'] ?? ''));
                if ($model !== '') {
                    $names = self::DevicesOfModel($typeMap, $modelMap, $resById, (string)$row['type_label'], $model);
                }
                $row['resolvedKind'] = empty($names) ? 'none' : 'type';
            }
            // Mengenangabe für die Anzeige: fester Wert oder Bereich.
            $row['qtyLabel'] = ($row['qty_min'] !== null && $row['qty_max'] !== null)
                ? ((int)$row['qty_min'] . '–' . (int)$row['qty_max'] . ' (Vorgabe ' . (int)$row['quantity'] . ')')
                : (string)(int)$row['quantity'];
            $row['resolvedCount'] = count($names);
            $row['resolvedLabel'] = implode(', ', $names); // im Template fertig escapen
            $bundles[$bid]['items'][] = $row;
        }
        $reader->Free();

        $this->page->SetBundles(array_values($bundles));
        $this->page->SetKnownTypes($this->knownTypes($db));
        $this->page->SetKnownModels(array_values(array_unique(ZhlBundleResolver::ModelMap())));
        $this->page->SetDifficulties(self::DIFFICULTIES);
        $this->page->SetEinweisungLevels(self::EINWEISUNG_LEVELS);
    }

    /**
     * Gerätenamen eines Typs, eingeschränkt auf EIN Modell. Bekommt die Maps übergeben, damit die
     * Positionsschleife sie nicht je Zeile neu lädt.
     *
     * @param  array<int,string> $typeMap
     * @param  array<int,string> $modelMap
     * @param  array<int,string> $resById
     * @return string[]
     */
    private static function DevicesOfModel(array $typeMap, array $modelMap, array $resById, string $typeLabel, string $model): array
    {
        $out = [];
        foreach ($typeMap as $rid => $t) {
            if ($t !== $typeLabel || ($modelMap[$rid] ?? '') !== $model) {
                continue;
            }
            if (isset($resById[(int)$rid])) {
                $out[] = $resById[(int)$rid];
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Modelle, die es innerhalb eines Geräte-Typs gibt (Attribut „Modell", Migration 022).
     * @return string[]
     */
    private function knownModels($db, string $typeLabel): array
    {
        $out = [];
        $cmd = new AdHocCommand(
            'SELECT DISTINCT m.attribute_value AS m FROM custom_attribute_values t '
            . 'JOIN custom_attributes at2 ON at2.custom_attribute_id = t.custom_attribute_id '
            . 'JOIN custom_attribute_values m ON m.entity_id = t.entity_id AND m.attribute_category = 4 '
            . 'JOIN custom_attributes am ON am.custom_attribute_id = m.custom_attribute_id '
            . "WHERE at2.display_label = @tl AND at2.attribute_category = 4 AND t.attribute_value = @typ "
            . "AND am.display_label = @ml AND m.attribute_value <> '' ORDER BY m"
        );
        $cmd->AddParameter(new Parameter('@tl', 'Geräte-Typ'));
        $cmd->AddParameter(new Parameter('@ml', 'Modell'));
        $cmd->AddParameter(new Parameter('@typ', $typeLabel));
        $reader = $db->Query($cmd);
        while ($row = $reader->GetRow()) {
            $out[] = (string)$row['m'];
        }
        $reader->Free();
        return $out;
    }

    private function knownTypes($db)
    {
        $types = [];
        $cmd = new AdHocCommand(
            "SELECT DISTINCT v.attribute_value AS t FROM custom_attribute_values v " .
            "JOIN custom_attributes a ON a.custom_attribute_id = v.custom_attribute_id " .
            "WHERE a.display_label = @l AND a.attribute_category = 4 AND v.attribute_value <> '' ORDER BY t"
        );
        $cmd->AddParameter(new Parameter('@l', 'Geräte-Typ'));
        $reader = $db->Query($cmd);
        while ($row = $reader->GetRow()) {
            $types[] = $row['t'];
        }
        $reader->Free();
        return $types;
    }

    /** @return array<string,string[]> Geräte-Typ-Label → Liste der Gerätenamen (aktive Geräte). */
    private function typeToDevices($db)
    {
        $map = [];
        $cmd = new AdHocCommand(
            "SELECT v.attribute_value AS t, r.name AS n FROM custom_attribute_values v " .
            "JOIN custom_attributes a ON a.custom_attribute_id = v.custom_attribute_id " .
            "JOIN resources r ON r.resource_id = v.entity_id " .
            "WHERE a.display_label = @l AND a.attribute_category = 4 AND v.attribute_value <> '' AND r.status_id <> 0 " .
            "ORDER BY v.attribute_value, r.name"
        );
        $cmd->AddParameter(new Parameter('@l', 'Geräte-Typ'));
        $reader = $db->Query($cmd);
        while ($row = $reader->GetRow()) {
            $map[(string)$row['t']][] = (string)$row['n'];
        }
        $reader->Free();
        return $map;
    }

    /** @return array<int,string> resource_id → Name (aktive Geräte) für die Auflösung konkreter Geräte. */
    private function resourceNames($db)
    {
        $out = [];
        $reader = $db->Query(new AdHocCommand('SELECT resource_id, name FROM resources WHERE status_id <> 0'));
        while ($row = $reader->GetRow()) {
            $out[(int)$row['resource_id']] = (string)$row['name'];
        }
        $reader->Free();
        return $out;
    }

    private function post($key)
    {
        return isset($_POST[$key]) ? (string)$_POST[$key] : '';
    }

    private function int($v, $default, $min, $max)
    {
        if ($v === '' || !is_numeric($v)) {
            return $default;
        }
        $n = (int)$v;
        return max($min, min($max, $n));
    }

    private function difficulty($v)
    {
        return in_array($v, self::DIFFICULTIES, true) ? $v : 'einfach';
    }

    private function einweisungLevel($v)
    {
        return in_array($v, self::EINWEISUNG_LEVELS, true) ? $v : 'keine';
    }
}
