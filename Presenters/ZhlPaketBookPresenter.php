<?php

require_once(ROOT_DIR . 'Presenters/ZhlBundleBookPresenter.php');

/**
 * ZHL — „Eigenes Paket": verschiedene Geräte frei zusammenstellen und in EINER Reservierung buchen
 * (11/2026).
 *
 * Der Anlass: Seit Juli waren rund 40 % der Einzelbuchungen in Wahrheit zerlegte Pakete (gleiche
 * Person, binnen Minuten angelegt, überlappender Zeitraum) — z. B. 2× DJI Mic + Kamera + Stativ.
 * Vordefinierte Bundles decken solche Kombinationen nicht ab, und die Mehrfachbuchung kennt nur
 * EINEN Geräte-Typ.
 *
 * Wie [[ZhlMehrfachBookPresenter]] erbt diese Klasse den kompletten Bundle-Pfad und ersetzt NUR die
 * Herkunft der Positionen: Der Geräte-Korb aus der Übersicht schickt `pos[<resource_id>]=<Anzahl>`.
 * Jede Zeile steht für ein MODELL (Typ + Modell des angeklickten Geräts); zugeteilt werden freie
 * Einheiten genau dieses Modells — nie ein anderes. Geräte ohne Modell-Attribut werden als genau
 * dieses Gerät gebucht. Stundenweise gebuchte Geräte (Studios) sind ausgeschlossen: Slot- und
 * Tagesmodell lassen sich nicht in einer Tages-Reservierung führen.
 *
 * Anders als vordefinierte Bundles darf ein Paket Geräte VERSCHIEDENER Schedules mischen (z. B.
 * 360-Grad-Kamera aus „Immersive Medien" + Stativ aus „Medientechnik"): Der Resolver läuft hier mit
 * AllowCrossSchedule(). Die Buchungszeiten richten sich nach dem Schedule des ersten zugeteilten
 * Geräts (= Primärgerät, dessen Layout die native SchedulePeriodRule prüft); die übrigen Geräte
 * liegen im selben, über ganze Tage geprüften Fenster.
 */
class ZhlPaketBookPresenter extends ZhlBundleBookPresenter
{
    /** Pseudo-Bundle-ID: es gibt keinen zhl_bundle-Datensatz (Mehrfach nutzt -1). */
    public const SYNTHETIC_BID = -2;
    /** Obergrenzen gegen manipulierte Anfragen. */
    private const MAX_POSITIONEN = 30; // gleiche Grenze wie der Korb in zhl-paket.js
    private const MAX_JE_POSITION = 50;

    /** @var array<int,array{rid:int,type:string,model:string,qty:int,max:int}>|null */
    private $positionsCache = null;
    /** @var int[]|null */
    private $bookableCache = null;
    /** @var array<int,int> resource_id => schedule_id der buchbaren Geräte */
    private $scheduleOf = [];
    /** @var IZhlBundleBookPage */
    private $paketPage;

    public function __construct($page)
    {
        parent::__construct($page);
        $this->paketPage = $page;
    }

    /** Pakete dürfen Schedules mischen (siehe Klassenkommentar). */
    protected function buildResolver(UserSession $user): ZhlBundleResolver
    {
        return parent::buildResolver($user)->AllowCrossSchedule();
    }

    public function PageLoad(UserSession $user)
    {
        // Nach dem Buchen kommt der Redirect nur mit ?booked= zurück → Erfolgsseite des Elternpfads.
        if (isset($_GET['booked'])) {
            parent::PageLoad($user);
            return;
        }
        if (empty($this->positions())) {
            $this->paketPage->RedirectToDashboard();
            return;
        }
        parent::PageLoad($user);
    }

    /**
     * Positionen aus dem Korb bauen. Rückgabestruktur exakt wie beim echten Bundle.
     * Die Stückzahl lässt sich auf der Seite noch ändern (item_qty[<id>], Bereich 1 … Bestand).
     */
    protected function loadBundle($db, int $bid): ?array
    {
        $positions = $this->positions();
        if (empty($positions)) {
            return null;
        }
        $items = [];
        $total = 0;
        foreach ($positions as $i => $p) {
            $id = $i + 1;
            $qty = $p['qty'];
            $wish = $_REQUEST['item_qty'][$id] ?? null;
            if ($wish !== null && !is_array($wish) && is_numeric($wish)) {
                $qty = max(1, min($p['max'], (int)$wish));
            }
            $total += $qty;
            $hasRange = $p['model'] !== '' && $p['max'] > 1;
            $items[] = [
                'id' => $id,
                'type_label' => $p['type'],
                'model_label' => $p['model'],
                'model_strategy' => '',
                'quantity' => $qty,
                'qty_min' => $hasRange ? 1 : null,
                'qty_max' => $hasRange ? $p['max'] : null,
                'required' => 1,
                'alt_group' => null,
                'alt_mode' => 'choice',
                'phase' => 'main',
                'meta' => null,
                // Ohne Modell-Attribut gibt es keine sichere Gruppe gleichwertiger Geräte → genau dieses.
                'specific_resource_id' => $p['model'] === '' ? $p['rid'] : null,
            ];
        }
        return [
            'id' => self::SYNTHETIC_BID,
            'name' => 'Eigenes Paket (' . $total . ' ' . ($total === 1 ? 'Gerät' : 'Geräte') . ')',
            'use_case' => 'Selbst zusammengestellt',
            'hint' => 'Je Zeile wird genau das genannte Modell gebucht. Welche Exemplare du bekommst, steht unten, '
                . 'sobald ein Zeitraum gewählt ist. Braucht ein Gerät eine Genehmigung, gilt sie für das ganze Paket.',
            'items' => $items,
        ];
    }

    /**
     * Korb-Zeilen aus `pos[<resource_id>]=<Anzahl>`, gruppiert nach Typ + Modell.
     * Nur Geräte, die DIESER Nutzer buchen darf, nur Tagesbuchung, Anzahl auf den buchbaren
     * Bestand des Modells begrenzt.
     *
     * @return array<int,array{rid:int,type:string,model:string,qty:int,max:int}>
     */
    private function positions(): array
    {
        if ($this->positionsCache !== null) {
            return $this->positionsCache;
        }
        $raw = $_REQUEST['pos'] ?? null;
        $this->positionsCache = [];
        if (!is_array($raw)) {
            return $this->positionsCache;
        }
        $bookable = array_fill_keys($this->bookableResourceIds(), true);
        $typeMap = ZhlBundleResolver::TypeMap();
        $modelMap = ZhlBundleResolver::ModelMap();
        $slotIds = $this->slotResourceIds();
        // Typen, zu denen ein Studio (Stundenbuchung) gehört, ganz ausschließen: Der Elternpfad
        // (firstSlotResource) würde sonst das ganze Paket auf die Studio-Buchung umleiten.
        $slotTypes = [];
        foreach ($slotIds as $rid => $_) {
            $slotTypes[(string)($typeMap[$rid] ?? '')] = true;
        }

        // Bestand je Typ+Modell (nur buchbare Tagesgeräte; ausgeblendete Altgeräte zählen nicht).
        // Modell-Werte bewusst UNGETRIMMT: der Resolver vergleicht model_label exakt mit der Map.
        $stock = [];
        foreach ($bookable as $rid => $_) {
            if (isset($slotIds[$rid])) {
                continue;
            }
            $k = ($typeMap[$rid] ?? '') . "\x1f" . (string)($modelMap[$rid] ?? '');
            $stock[$k] = ($stock[$k] ?? 0) + 1;
        }

        $byKey = [];
        foreach ($raw as $rid => $qty) {
            $rid = (int)$rid;
            if ($rid <= 0 || is_array($qty) || !isset($bookable[$rid]) || isset($slotIds[$rid])) {
                continue;
            }
            $type = (string)($typeMap[$rid] ?? '');
            if (trim($type) === '' || isset($slotTypes[$type])) {
                continue; // ohne Geräte-Typ kann der Bundle-Resolver nichts auflösen
            }
            $model = (string)($modelMap[$rid] ?? '');
            if (trim($model) === '') {
                $model = '';
            }
            $qty = max(1, min(self::MAX_JE_POSITION, (int)$qty));
            // Ohne Modell: jedes Gerät eine eigene Zeile (genau dieses Gerät, Menge 1).
            $key = $model === '' ? 'rid:' . $rid : $type . "\x1f" . $model;
            $max = $model === '' ? 1 : max(1, (int)($stock[$type . "\x1f" . $model] ?? 1));
            if (isset($byKey[$key])) {
                $byKey[$key]['qty'] = min($max, $byKey[$key]['qty'] + $qty);
                continue;
            }
            $byKey[$key] = ['rid' => $rid, 'type' => $type, 'model' => $model, 'qty' => min($max, $qty), 'max' => $max];
        }
        // Reihenfolge = Primärgerät: Die Buchungszeiten kommen vom Schedule des ERSTEN Geräts. Deshalb
        // zuerst die Positionen des Schedules, der im Paket am häufigsten vorkommt (bei Gleichstand der
        // kleinere), damit das Zeitfenster zum Großteil der Geräte passt — z. B. 360-Grad-Kamera
        // (Schedule 2) + Mikros, Kamera, Stativ (Schedule 5) → Zeiten aus Schedule 5.
        $count = [];
        foreach ($byKey as $p) {
            $sid = $this->scheduleOf[$p['rid']] ?? 0;
            $count[$sid] = ($count[$sid] ?? 0) + 1;
        }
        $scheduleOf = $this->scheduleOf;
        uasort($byKey, static function ($a, $b) use ($count, $scheduleOf) {
            $sa = $scheduleOf[$a['rid']] ?? 0;
            $sb = $scheduleOf[$b['rid']] ?? 0;
            return [-($count[$sa] ?? 0), $sa, $a['type'], $a['model'], $a['rid']]
                <=> [-($count[$sb] ?? 0), $sb, $b['type'], $b['model'], $b['rid']];
        });
        $this->positionsCache = array_slice(array_values($byKey), 0, self::MAX_POSITIONEN);
        return $this->positionsCache;
    }

    /** Korb als Formularfelder (für POST-Re-Render und Monats-AJAX) — kanonisch je Position. */
    public function CartFields(): array
    {
        $out = [];
        foreach ($this->positions() as $p) {
            $out['pos[' . $p['rid'] . ']'] = (string)$p['qty'];
        }
        return $out;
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
                    $this->scheduleOf[(int)$r->GetId()] = (int)$r->GetScheduleId();
                }
            }
            $this->bookableCache = $ids;
        }
        return $this->bookableCache;
    }

    /** @return array<int,true> Ressourcen mit Stundenbuchung (booking_mode = slot). */
    private function slotResourceIds(): array
    {
        $out = [];
        $reader = ServiceLocator::GetDatabase()->Query(new AdHocCommand("SELECT resource_id FROM zhl_uebergabe WHERE booking_mode = 'slot'"));
        while ($row = $reader->GetRow()) {
            $out[(int)$row['resource_id']] = true;
        }
        return $out;
    }
}
