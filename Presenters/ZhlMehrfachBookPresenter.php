<?php

require_once(ROOT_DIR . 'Presenters/ZhlBundleBookPresenter.php');

/**
 * ZHL — „Mehrere Geräte desselben Typs" buchen (Weg 2, 08/2026).
 *
 * Der Anlass: Wer drei VR-Brillen für ein Seminar braucht, konnte das nirgends ausdrücken. Die
 * Einzelbuchung kennt kein Mengenfeld (dreimal buchen = drei Reservierungen, drei Abholtermine,
 * drei Genehmigungen), und das Bundle „VR-Lehrveranstaltung" hat die Menge fest auf 5 und teilt
 * quer über alle Modellfamilien zu — Anja bekam zweimal einen Mix aus Quest 2, Quest 3, Quest Pro
 * und Pico.
 *
 * Statt die komplette Termin-, Übergabe- und Reservierungslogik von [[ZhlBundleBookPresenter]] zu
 * kopieren (2500 Zeilen), erbt diese Klasse davon und ersetzt NUR die Herkunft der Positionen:
 * das „Bundle" wird aus der Nutzereingabe synthetisiert — ein Item mit Typ, Menge und optionalem
 * Modellfilter. Alles Weitere (Kalender, Abholung, Einführung, Rückgabe, Dauerlimits, native
 * Validierung, EINE Reservierung mit EINER Genehmigung) läuft unverändert im Elternpfad.
 *
 * Modellwahl:
 *   modell=<Name>  → genau dieses Modell (schlägt fehl, wenn nicht genug frei sind)
 *   modell=gleich  → egal welches, aber alle gleich (erste Familie mit genug freien Einheiten)
 *   modell=egal    → gemischt zulässig (bisheriges Bundle-Verhalten, jetzt ausdrücklich gewählt)
 */
class ZhlMehrfachBookPresenter extends ZhlBundleBookPresenter
{
    /** Pseudo-Bundle-ID: es gibt keinen zhl_bundle-Datensatz. */
    public const SYNTHETIC_BID = -1;
    /** Harte Obergrenze, falls der Typ gar nicht auflösbar ist. */
    private const MAX_ANZAHL = 50;

    /** @var IZhlMehrfachBookPage */
    private $mehrfachPage;
    /** @var array<string,int> Geräte-Typ => Stückzahl (einmal je Request geladen). */
    private $unitCountCache = [];
    /** @var int[]|null Buchbare Ressourcen dieses Nutzers (einmal je Request). */
    private $bookableCache = null;

    public function __construct($page)
    {
        parent::__construct($page);
        $this->mehrfachPage = $page;
    }

    public function PageLoad(UserSession $user)
    {
        // Nach dem Buchen kommt der Redirect nur mit ?booked= zurück (ohne typ/anzahl/modell) —
        // dann gehört die Erfolgsseite gezeigt, nicht wieder die Auswahl.
        if (isset($_GET['booked'])) {
            parent::PageLoad($user);
            return;
        }
        // Ohne gewählten Geräte-Typ zuerst die Auswahl zeigen (Typ, Anzahl, Modell).
        if ($this->chosenType() === '') {
            $this->mehrfachPage->BindChooser([
                'types' => $this->selectableTypes(),
            ]);
            return;
        }
        parent::PageLoad($user);
    }

    /**
     * Positionen NICHT aus zhl_bundle laden, sondern aus der Anfrage bauen.
     * Rückgabestruktur exakt wie beim echten Bundle (Vertrag der Elternklasse).
     */
    protected function loadBundle($db, int $bid): ?array
    {
        $type = $this->chosenType();
        if ($type === '') {
            return null;
        }
        $anzahl = $this->chosenAnzahl();
        $modell = $this->chosenModell();
        $modelLabel = ($modell === 'gleich' || $modell === 'egal') ? '' : $modell;
        // „alle gleich" ist eine Strategie, kein Label — die passende Familie hängt am Zeitraum und
        // wird deshalb IM RESOLVER bestimmt (der kennt die Verfügbarkeit). Wichtig: findet er keine
        // Familie mit genug freien Einheiten, bleibt die Auswahl leer und die Buchung wird abgelehnt.
        // Ein Rückfall auf „irgendwelche Geräte des Typs" wäre genau der stille Modell-Mix.
        $strategy = $modell === 'gleich' ? 'same' : '';

        $label = $anzahl . '× ' . $type . ($modelLabel !== '' ? ' (' . $modelLabel . ')' : '');
        return [
            'id' => self::SYNTHETIC_BID,
            'name' => $label,
            'use_case' => 'Mehrere Geräte desselben Typs',
            'hint' => $this->hintFor($type, $anzahl, $modell, $modelLabel),
            'items' => [[
                'id' => 1,
                'type_label' => $type,
                'model_label' => $modelLabel,
                'model_strategy' => $strategy,
                'quantity' => $anzahl,
                // Der Elternpfad erwartet diese Schlüssel (Migration 025). Auf diesem Weg wählt der
                // Nutzer die Menge bereits im Auswahlschritt — hier also kein Bereich.
                'qty_min' => null,
                'qty_max' => null,
                'required' => 1,
                'alt_group' => null,
                'alt_mode' => 'choice',
                'phase' => 'main',
                'meta' => null,
                'specific_resource_id' => null,
            ]],
        ];
    }

    // ------------------------------------------------------------------ Eingaben

    private function chosenType(): string
    {
        $v = $_REQUEST['typ'] ?? '';
        return trim((string)(is_array($v) ? '' : $v));
    }

    private function chosenAnzahl(): int
    {
        $n = (int)($_REQUEST['anzahl'] ?? 1);
        // Obergrenze = so viele Einheiten, wie es vom gewählten Typ überhaupt gibt. „Alle Brillen"
        // braucht damit keine eigene Option: man trägt schlicht die Höchstzahl ein.
        $max = $this->unitsOfType($this->chosenType());
        if ($max <= 0) {
            $max = self::MAX_ANZAHL;
        }
        return max(1, min($max, $n));
    }

    /**
     * Wie viele Einheiten dieses Geräte-Typs kann DIESER Nutzer überhaupt buchen?
     *
     * Bewusst dieselbe Grundmenge wie die Auswahlliste: ausgeblendete Altgeräte zählen nicht mit.
     * (Beispiel: „DJI mic 6" existiert zweimal — das Gerät von 2024 ist seit Oktober 2025
     * ausgeblendet, das neue trägt denselben Namen. Ohne den Filter wäre das Maximum um eins zu hoch.)
     */
    private function unitsOfType(string $type): int
    {
        if ($type === '') {
            return 0;
        }
        if (!isset($this->unitCountCache[$type])) {
            $n = 0;
            $typeMap = ZhlBundleResolver::TypeMap();
            foreach ($this->bookableResourceIds() as $rid) {
                if (($typeMap[$rid] ?? '') === $type) {
                    $n++;
                }
            }
            $this->unitCountCache[$type] = $n;
        }
        return $this->unitCountCache[$type];
    }

    /**
     * Ressourcen-IDs, die der angemeldete Nutzer buchen darf (nicht versteckt).
     * @return int[]
     */
    private function bookableResourceIds(): array
    {
        if ($this->bookableCache === null) {
            $user = ServiceLocator::GetServer()->GetUserSession();
            $resourceService = new ResourceService(
                new ResourceRepository(),
                new SchedulePermissionService(PluginManager::Instance()->LoadPermission()),
                new AttributeService(new AttributeRepository()),
                new UserRepository(),
                new AccessoryRepository()
            );
            $ids = [];
            foreach ($resourceService->GetAllResources(false, $user) as $r) {
                if ($r->CanBook && $r->StatusId != ResourceStatus::HIDDEN) {
                    $ids[] = (int)$r->GetId();
                }
            }
            $this->bookableCache = $ids;
        }
        return $this->bookableCache;
    }

    /** Modellwahl: konkreter Modellname, 'gleich' oder 'egal'. */
    private function chosenModell(): string
    {
        $v = $_REQUEST['modell'] ?? 'egal';
        $v = trim((string)(is_array($v) ? 'egal' : $v));
        return $v !== '' ? $v : 'egal';
    }

    private function hintFor(string $type, int $anzahl, string $modell, string $modelLabel): string
    {
        if ($modelLabel !== '') {
            return 'Es werden ' . $anzahl . ' Einheiten vom Modell „' . $modelLabel . '" gesucht. '
                . 'Sind nicht genug frei, wird der Zeitraum abgelehnt — es wird NICHT auf ein anderes Modell ausgewichen.';
        }
        if ($modell === 'gleich') {
            return 'Es wird eine Modellfamilie gesucht, von der ' . $anzahl . ' Einheiten frei sind — '
                . 'du bekommst also ' . $anzahl . ' baugleiche Geräte.';
        }
        return 'Es werden ' . $anzahl . ' freie Geräte vom Typ „' . $type . '" gesucht. '
            . 'Die Modelle können sich unterscheiden — welche du bekommst, steht unten, bevor du buchst.';
    }

    // ------------------------------------------------------------------ Auswahl-Daten

    /**
     * Geräte-Typen, die der Nutzer buchen darf, mit ihren Modellen und Stückzahlen.
     * Nur Typen mit mindestens zwei Einheiten — bei einem Einzelstück ist die Einzelbuchung richtig.
     *
     * @return array<int,array{type:string,count:int,models:array<int,array{name:string,count:int}>}>
     */
    private function selectableTypes(): array
    {
        $allowed = array_fill_keys($this->bookableResourceIds(), true);
        if (empty($allowed)) {
            return [];
        }

        $typeMap = ZhlBundleResolver::TypeMap();
        $modelMap = ZhlBundleResolver::ModelMap();

        $byType = [];
        foreach ($allowed as $rid => $_) {
            $t = $typeMap[$rid] ?? '';
            if ($t === '') {
                continue;
            }
            $m = $modelMap[$rid] ?? '—';
            $byType[$t]['count'] = ($byType[$t]['count'] ?? 0) + 1;
            $byType[$t]['models'][$m] = ($byType[$t]['models'][$m] ?? 0) + 1;
        }

        $out = [];
        foreach ($byType as $type => $info) {
            if ((int)$info['count'] < 2) {
                continue; // Einzelstück → Einzelbuchung ist der richtige Weg
            }
            $models = [];
            foreach ($info['models'] as $name => $n) {
                $models[] = ['name' => (string)$name, 'count' => (int)$n];
            }
            usort($models, static fn ($a, $b) => strcmp($a['name'], $b['name']));
            $out[] = ['type' => (string)$type, 'count' => (int)$info['count'], 'models' => $models];
        }
        usort($out, static fn ($a, $b) => strcmp($a['type'], $b['type']));
        return $out;
    }
}
