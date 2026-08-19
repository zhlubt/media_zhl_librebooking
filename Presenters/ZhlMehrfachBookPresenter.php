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
    private const MAX_ANZAHL = 25;

    /** @var IZhlMehrfachBookPage */
    private $mehrfachPage;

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
                'types' => $this->selectableTypes($user),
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
        if ($modell === 'gleich') {
            // „alle gleich" ist eine Strategie, kein Label: die passende Familie hängt am Zeitraum.
            // Sobald einer gewählt ist (AJAX/POST), suchen wir die erste Familie mit genug freien
            // Einheiten und filtern darauf. Ohne Zeitraum (erster Aufruf) bleibt es typweit — der
            // Kalender zeigt dann die Verfügbarkeit des Typs, die Familie fällt beim Absenden.
            $modelLabel = $this->firstFamilyWithEnough($type, $anzahl);
        }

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
                'quantity' => $anzahl,
                'required' => 1,
                'alt_group' => null,
                'alt_mode' => 'choice',
                'phase' => 'main',
                'meta' => null,
                'specific_resource_id' => null,
            ]],
        ];
    }

    /**
     * Erste Modellfamilie des Typs, von der im angefragten Zeitraum genug Einheiten frei sind.
     * Leerer String, wenn kein Zeitraum vorliegt oder keine Familie reicht (dann greift die
     * normale Typ-Auflösung und die Fehlermeldung des Resolvers).
     */
    private function firstFamilyWithEnough(string $type, int $anzahl): string
    {
        $start = trim((string)($_REQUEST['start'] ?? $_REQUEST['dayStart'] ?? ''));
        $end = trim((string)($_REQUEST['end'] ?? $_REQUEST['dayEnd'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            return '';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || strcmp($end, $start) < 0) {
            $end = $start;
        }
        $user = ServiceLocator::GetServer()->GetUserSession();
        $tz = $user->Timezone;
        $begin = Date::Parse($start . ' 00:00:00', $tz);
        $stop = Date::Parse($end . ' 00:00:00', $tz)->AddDays(1);

        $typeMap = ZhlBundleResolver::TypeMap();
        $modelMap = ZhlBundleResolver::ModelMap();
        $families = [];
        foreach ($typeMap as $rid => $t) {
            if ($t !== $type) {
                continue;
            }
            $m = $modelMap[$rid] ?? '';
            if ($m !== '') {
                $families[$m] = true;
            }
        }
        ksort($families);

        $resolver = $this->buildResolverForMehrfach($user);
        foreach (array_keys($families) as $family) {
            $probe = [[
                'id' => 1, 'type_label' => $type, 'model_label' => $family, 'quantity' => $anzahl,
                'required' => 1, 'alt_group' => null, 'alt_mode' => 'choice', 'phase' => 'main',
                'meta' => null, 'specific_resource_id' => null,
            ]];
            try {
                $phase = $resolver->ResolvePhase($probe, $begin, $stop, [], $user, 'main');
            } catch (Exception $e) {
                continue;
            }
            if ($phase->satisfiable && count($phase->AllResourceIds()) >= $anzahl) {
                return $family;
            }
        }
        return '';
    }

    /** Eigener Resolver (buildResolver der Elternklasse ist private). */
    private function buildResolverForMehrfach(UserSession $user): ZhlBundleResolver
    {
        return new ZhlBundleResolver(
            new ResourceService(
                new ResourceRepository(),
                new SchedulePermissionService(PluginManager::Instance()->LoadPermission()),
                new AttributeService(new AttributeRepository()),
                new UserRepository(),
                new AccessoryRepository()
            ),
            new ResourceAvailability(new ReservationViewRepository())
        );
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
        return max(1, min(self::MAX_ANZAHL, $n));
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
    private function selectableTypes(UserSession $user): array
    {
        $allowed = [];
        $resourceService = new ResourceService(
            new ResourceRepository(),
            new SchedulePermissionService(PluginManager::Instance()->LoadPermission()),
            new AttributeService(new AttributeRepository()),
            new UserRepository(),
            new AccessoryRepository()
        );
        foreach ($resourceService->GetAllResources(false, $user) as $r) {
            if ($r->CanBook && $r->StatusId != ResourceStatus::HIDDEN) {
                $allowed[(int)$r->GetId()] = true;
            }
        }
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
