<?php

/**
 * ZHL Bundle-Resolver (SPEC-BUNDLE-BOOKING) — löst die Items EINER Bundle-Phase + Zeitraum +
 * Alternativ-Wahl auf konkrete, buchbare Ressourcen-IDs auf.
 *
 * Read-only. Die native Konfliktprüfung beim Speichern bleibt der Backstop (TOCTOU-Restfenster ist
 * akzeptiert = natives Verhalten). Regeln (Codex):
 *  - Pro Item: specific_resource_id → genau dieses Gerät; sonst alle Ressourcen mit Geräte-Typ
 *    (Custom-Attribut „Geräte-Typ" — IMMER per display_label auflösen, die ID ist je Installation anders) == type_label, die im Zeitraum FREI sind UND die der
 *    User buchen darf (ResourceService::GetAllResources-Filter), die ersten `quantity` Einheiten.
 *  - Packlisten-Items (quantity = 0) werden NICHT gebucht (keine synthetischen IDs).
 *  - Alternativen (alt_group): nur die gewählte Option auflösen.
 *  - Global disjunkte Zuteilung: ein Gerät kann nicht zwei Items erfüllen (used-set über die Phase).
 *  - Same-Schedule-Regel: ALLE aufgelösten Ressourcen einer Phase MÜSSEN denselben schedule_id haben.
 *    Der Phasen-Schedule wird vom ERSTEN zugeteilten Gerät festgelegt; danach werden Kandidaten in
 *    fremden Schedules übersprungen (nicht die Phase abgebrochen). Nur wenn ein Pflicht-Item im
 *    festgelegten Schedule nicht erfüllbar ist, wird die Phase unerfüllbar.
 */
class ZhlResolvedItem
{
    public $itemId = 0;
    public $label = '';            // Anzeige-Label (type_label)
    public $typeLabel = '';
    public $quantity = 1;
    public $required = false;
    public $altGroup = null;
    public $packlist = false;      // quantity 0 → reine Info-Position
    /** @var int[] aufgelöste, buchbare Ressourcen-IDs */
    public $resolvedResourceIds = [];
    public $satisfied = false;     // genug Einheiten gefunden? (Packliste = immer true)
    public $scheduleId = null;     // schedule_id der aufgelösten Ressourcen (einheitlich)
}

class ZhlResolvedPhase
{
    public $phase = 'main';
    public $satisfiable = true;    // alle PFLICHT-Items erfüllt + einheitlicher Schedule
    public $scheduleId = null;     // gemeinsamer schedule_id der Phase (oder null)
    public $error = null;          // Klartext-Fehler bei Nicht-Erfüllbarkeit
    /** @var ZhlResolvedItem[] */
    public $items = [];

    /** Alle aufgelösten Ressourcen-IDs der Phase (über alle Items, in Item-Reihenfolge, disjunkt). */
    public function AllResourceIds(): array
    {
        $out = [];
        foreach ($this->items as $it) {
            foreach ($it->resolvedResourceIds as $rid) {
                $out[] = (int)$rid;
            }
        }
        return $out;
    }
}

class ZhlBundleResolver
{
    /** @var ResourceService */
    private $resourceService;
    /** @var ResourceAvailability */
    private $availability;
    /**
     * Geräte verschiedener Schedules in EINER Phase zulassen (nur „Eigenes Paket", 11/2026).
     * Die präzisen Buchungszeiten kommen dann vom Schedule des ersten zugeteilten Geräts — dem
     * Primärgerät der Reservierung, dessen Layout auch die native SchedulePeriodRule prüft.
     */
    private $allowCrossSchedule = false;
    /** @var array<int,string>|null Modell je Ressource, lazy geladen (nur bei Modellfilter nötig). */
    private $modelMapCache = null;
    /** @var array<int,string>|null Letztes Ausleihende je Ressource, lazy geladen (Rotation). */
    private $lastUsedCache = null;

    public function __construct(ResourceService $resourceService, ResourceAvailability $availability)
    {
        $this->resourceService = $resourceService;
        $this->availability = $availability;
    }

    /** Siehe $allowCrossSchedule. */
    public function AllowCrossSchedule(bool $allow = true): self
    {
        $this->allowCrossSchedule = $allow;
        return $this;
    }

    /**
     * Löst die übergebenen Items EINER Phase für [$beginUtc, $endUtc] auf.
     *
     * @param array  $items     Roh-Items (Assoc-Arrays mit id,type_label,quantity,required,alt_group,phase,meta,specific_resource_id)
     * @param Date   $begin     Beginn (beliebige TZ; wird intern verglichen)
     * @param Date   $end       Ende
     * @param array  $altChoices alt_group => gewählter type_label
     * @param UserSession $user
     * @param string $phaseName  'main' | 'after' (nur für die Rückgabe/Logik)
     */
    public function ResolvePhase(array $items, Date $begin, Date $end, array $altChoices, UserSession $user, string $phaseName): ZhlResolvedPhase
    {
        $phase = new ZhlResolvedPhase();
        $phase->phase = $phaseName;

        // Buchbare Ressourcen des Users einmal laden (Permission-Filter) → id => Resource.
        // GetAllResources(false, $user) liefert ResourceDto[]; CanAccess≠CanBook — eine Ressource
        // kann sichtbar/zugänglich sein, ohne dass der User sie BUCHEN darf. Nur buchbare Kandidaten
        // zulassen, sonst löst das Bundle auf ein Gerät auf, das der User nicht buchen kann (und ein
        // Terminplaner-Nebeneffekt — Abholung/Einführung — passiert, bevor die native Auth ablehnt).
        // ResourceDto hat keinen Getter für CanBook; das öffentliche Feld $r->CanBook ist die Quelle.
        $allowed = [];
        foreach ($this->resourceService->GetAllResources(false, $user) as $r) {
            if ((int)$r->GetStatusId() === ResourceStatus::HIDDEN) {
                continue;
            }
            if (!$r->CanBook) {
                continue;
            }
            $allowed[(int)$r->GetId()] = $r;
        }

        // Geräte-Typ je Ressource aus custom_attribute_values (Attr „Geräte-Typ") — gleiche
        // Wahrheitsquelle wie ZhlAvailabilityService::GetTypeMap (robuster als Resource-Attribut-Getter).
        $typeMap = $this->buildTypeMap();

        $used = [];        // global disjunkt: bereits vergebene Ressourcen-IDs
        $scheduleId = null; // gemeinsamer Schedule der Phase

        // Vor-Pass über die Alternativ-Gruppen: pro alt_group die Menge der gültigen Options-Labels
        // und ob die Gruppe als Ganzes erforderlich ist. Damit lässt sich erkennen, ob die gepostete
        // Wahl ($altChoices[group]) überhaupt eine echte Option der Gruppe ist (sonst: gefälscht/fehlend).
        $altGroupOptions = [];   // group => [type_label => true]
        $altGroupRequired = [];  // group => bool (mind. eine Option erforderlich)
        foreach ($items as $row) {
            $g = isset($row['alt_group']) && $row['alt_group'] !== '' ? (string)$row['alt_group'] : null;
            if ($g === null) {
                continue;
            }
            $tl = (string)($row['type_label'] ?? '');
            if ($tl !== '') {
                $altGroupOptions[$g][$tl] = true;
            }
            if (((int)($row['required'] ?? 0)) === 1) {
                $altGroupRequired[$g] = true;
            }
        }
        // Pro erforderlicher Gruppe genau EINMAL einen Fehler melden, falls die Wahl ungültig/unerfüllbar ist.
        $altGroupFailed = []; // group => true (Fehler bereits gesetzt)

        // Auto-Prioritäts-Gruppen (alt_mode='auto'): eine Gruppe gilt GRUPPENWEIT als auto, sobald EIN
        // Mitglied alt_mode='auto' trägt (gemischt auto/choice ist nicht vorgesehen — Codex-Fix). Die Option
        // wird dann NICHT vom Nutzer gewählt, sondern automatisch = die ERSTE Option (in Item-Reihenfolge =
        // sort_order) mit genug freien, buchbaren Einheiten. $altChoices[group] wird überschrieben; der
        // restliche Loop behandelt sie wie eine reguläre Wahl.
        // LIMITATION (Codex): Der Auto-Pick läuft mit noch leerem $used und ohne fixierten Phasen-Schedule.
        // Belegt ein ANDERES Item denselben Typ vorher / fixiert es einen anderen Schedule, kann die gewählte
        // Option im Hauptloop scheitern — OHNE automatischen Rück-Fall auf die nächste Priorität. Für
        // unabhängige Gruppen (Mikrofone mit eigenem Geräte-Typ) tritt das nicht auf.
        $autoGroups = [];
        // Multi-Wahl-Gruppen (alt_mode='multi'): der Nutzer darf MEHRERE Optionen zugleich wählen
        // (z. B. Stativ UND Gimbal). $altChoices[group] ist dann ein Array von type_labels. Die
        // Pflicht („mind. eine") gilt auf GRUPPEN-Ebene, nicht je Option: eine gewählte, aber nicht
        // freie Option macht die Phase NICHT unerfüllbar, solange eine andere gewählte Option aufgeht.
        $multiGroups = [];
        foreach ($items as $row) {
            $g = (isset($row['alt_group']) && $row['alt_group'] !== '') ? (string)$row['alt_group'] : null;
            if ($g !== null && (string)($row['alt_mode'] ?? 'choice') === 'auto') {
                $autoGroups[$g] = true;
            }
            if ($g !== null && (string)($row['alt_mode'] ?? 'choice') === 'multi') {
                $multiGroups[$g] = true;
            }
        }
        $multiGroupSatisfied = []; // group => true, sobald eine gewählte Option genug freie Einheiten hat
        $autoOrder = []; // group => [ ['type'=>label,'qty'=>n], ... ] in Prioritäts-Reihenfolge (alle Mitglieder)
        foreach ($items as $row) {
            $g = (isset($row['alt_group']) && $row['alt_group'] !== '') ? (string)$row['alt_group'] : null;
            if ($g === null || empty($autoGroups[$g])) {
                continue;
            }
            $tl = (string)($row['type_label'] ?? '');
            if ($tl !== '') {
                $autoOrder[$g][] = ['type' => $tl, 'qty' => max(1, (int)($row['quantity'] ?? 1))];
            }
        }
        foreach ($autoOrder as $g => $members) {
            foreach ($members as $m) {
                $free = 0;
                foreach ($typeMap as $rid => $tlbl) {
                    if ($tlbl !== $m['type'] || !isset($allowed[$rid]) || isset($used[$rid])) {
                        continue;
                    }
                    if ($this->isFree($rid, $begin, $end)) {
                        $free++;
                        if ($free >= $m['qty']) {
                            break;
                        }
                    }
                }
                if ($free >= $m['qty']) {
                    $altChoices[$g] = $m['type'];
                    break;
                }
            }
            // Nichts frei in der ganzen Gruppe → $altChoices[$g] bleibt ungesetzt; die required-Prüfung im
            // Loop meldet dann den Fehler (wie bei einer fehlenden Nutzer-Wahl).
        }

        foreach ($items as $row) {
            $quantity = (int)($row['quantity'] ?? 1);
            $altGroup = isset($row['alt_group']) && $row['alt_group'] !== '' ? (string)$row['alt_group'] : null;
            $typeLabel = (string)($row['type_label'] ?? '');

            $ri = new ZhlResolvedItem();
            $ri->itemId = (int)($row['id'] ?? 0);
            $ri->label = $typeLabel;
            $ri->typeLabel = $typeLabel;
            $ri->quantity = $quantity;
            $ri->required = ((int)($row['required'] ?? 0)) === 1;
            $ri->altGroup = $altGroup;

            // Packliste: quantity 0 → reine Info, nicht buchen, immer „erfüllt".
            if ($quantity <= 0) {
                $ri->packlist = true;
                $ri->satisfied = true;
                $phase->items[] = $ri;
                continue;
            }

            // Alternativen: nur die gewählte Option auflösen. Die Wahl muss aber GENUINE sein —
            // eine fehlende/gefälschte Wahl darf eine erforderliche Gruppe nicht still verschwinden
            // lassen (sonst würde jede Nicht-Treffer-Option als „erfüllt" markiert).
            if ($altGroup !== null) {
                // Wahl kann String (choice/auto) ODER Array (multi) sein → auf eine Menge normalisieren.
                $sel = $altChoices[$altGroup] ?? null;
                $chosenSet = is_array($sel)
                    ? array_flip(array_map('strval', $sel))
                    : ($sel !== null && (string)$sel !== '' ? [(string)$sel => true] : []);
                // Gültig = mind. eine gewählte Option ist eine echte Option dieser Gruppe.
                $validChoice = !empty(array_intersect_key($chosenSet, $altGroupOptions[$altGroup] ?? []));
                $required = !empty($altGroupRequired[$altGroup]);

                if (!$validChoice) {
                    // Wahl fehlt oder ist keine echte Option dieser Gruppe.
                    if ($required && empty($altGroupFailed[$altGroup])) {
                        $phase->satisfiable = false;
                        if ($phase->error === null) {
                            $phase->error = 'Bitte für „' . $altGroup . '" eine Option wählen (z. B. ' . $this->describeAltOptions($altGroupOptions[$altGroup] ?? []) . ').';
                        }
                        $altGroupFailed[$altGroup] = true;
                    }
                    // Diese (nicht gewählte) Option weder buchen noch als erfüllt werten.
                    $ri->satisfied = false;
                    $ri->resolvedResourceIds = [];
                    $phase->items[] = $ri;
                    continue;
                }
                if (!isset($chosenSet[$typeLabel])) {
                    // gültige Wahl, aber nicht DIESE Option: überspringen (die gewählte Option-Zeile
                    // wird separat aufgelöst und entscheidet über die Erfüllung der Gruppe).
                    $ri->satisfied = true;
                    $ri->resolvedResourceIds = [];
                    $phase->items[] = $ri;
                    continue;
                }
                // chosen === typeLabel → diese Option-Zeile wird unten regulär aufgelöst. Schlägt das
                // fehl (zu wenige freie Geräte), markiert die required-Prüfung weiter unten die Phase
                // als unerfüllbar — die Gruppe gilt also nur als erfüllt, wenn die Wahl echt aufgeht.
            }

            $candidateIds = $this->candidateResourceIds($row, $allowed, $typeMap);
            // Strategie „alle gleich": aus den Kandidaten die erste MODELLFAMILIE wählen, von der im
            // Zeitraum genug Einheiten frei sind. Reicht keine Familie allein, bleibt die Liste LEER —
            // die required-Prüfung meldet dann sauber „nicht genug", statt still einen gemischten Satz
            // zu buchen (das war genau die Beschwerde: zweimal „5 VR-Brillen" ergab zwei Mischsätze).
            if (($row['model_strategy'] ?? '') === 'same' && trim((string)($row['model_label'] ?? '')) === '') {
                $candidateIds = $this->sameFamilyCandidates($candidateIds, $quantity, $used, $begin, $end);
            }
            $picked = [];
            foreach ($candidateIds as $rid) {
                if (count($picked) >= $quantity) {
                    break;
                }
                if (isset($used[$rid])) {
                    continue;
                }
                $resource = $allowed[$rid];
                $sid = (int)$resource->GetScheduleId();
                // Same-Schedule-Regel: der Phasen-Schedule wird vom ERSTEN tatsächlich zugeteilten
                // Gerät bestimmt. Danach werden Kandidaten auf fremden Schedules ÜBERSPRUNGEN (nicht
                // die Phase abgebrochen) — ein verirrter Cross-Schedule-Kandidat darf das Item nicht
                // unerfüllbar machen, solange spätere Kandidaten im richtigen Schedule es erfüllen.
                if (!$this->allowCrossSchedule && $scheduleId !== null && $sid !== $scheduleId) {
                    continue;
                }
                if (!$this->isFree($rid, $begin, $end)) {
                    continue;
                }
                if ($scheduleId === null) {
                    $scheduleId = $sid;
                }
                $picked[] = $rid;
                $used[$rid] = true;
                $ri->scheduleId = $sid;
            }

            $ri->resolvedResourceIds = $picked;
            $ri->satisfied = count($picked) >= $quantity;
            if ($altGroup !== null && !empty($multiGroups[$altGroup])) {
                // Multi-Gruppe: Pflicht auf Gruppen-Ebene. Eine gewählte, aber nicht freie Option
                // darf die Phase nicht kippen — nur wenn KEINE gewählte Option frei ist (Post-Loop).
                if ($ri->satisfied) {
                    $multiGroupSatisfied[$altGroup] = true;
                }
            } elseif ($ri->required && !$ri->satisfied) {
                $phase->satisfiable = false;
                if ($phase->error === null) {
                    // Mit Modellfilter das MODELL nennen — „nicht genug VR-Brillen" wäre irreführend,
                    // wenn andere Modelle desselben Typs sehr wohl frei sind.
                    $ml = trim((string)($row['model_label'] ?? ''));
                    if ($ml !== '') {
                        $was = 'vom Modell „' . $ml . '"';
                    } elseif (($row['model_strategy'] ?? '') === 'same') {
                        $was = 'EINES EINZIGEN Modells vom Typ „' . $typeLabel . '" (gemischte Modelle wurden ausgeschlossen)';
                    } else {
                        $was = 'vom Typ „' . $typeLabel . '"';
                    }
                    // Bei der Strategie „alle gleich" ist $picked leer, weil gar keine Familie in Frage
                    // kam — „0 frei" wäre irreführend, es sind ja Geräte des Typs frei, nur nicht
                    // genug einer Familie.
                    if ($ml === '' && ($row['model_strategy'] ?? '') === 'same') {
                        $phase->error = 'Es gibt kein einzelnes Modell vom Typ „' . $typeLabel . '", von dem im '
                            . 'gewählten Zeitraum ' . $quantity . ' Einheiten frei sind. Wähle einen anderen '
                            . 'Zeitraum, eine kleinere Anzahl — oder erlaube gemischte Modelle.';
                    } else {
                        $phase->error = 'Nicht genügend freie Einheiten ' . $was . ' im gewählten Zeitraum'
                            . ' (' . $quantity . ' ' . ($quantity === 1 ? 'Einheit' : 'Einheiten') . ' angefragt, '
                            . count($picked) . ' frei).';
                    }
                }
            }
            $phase->items[] = $ri;
        }

        // Multi-Gruppen: mind. eine GEWÄHLTE Option muss frei sein (Pflicht auf Gruppen-Ebene). Der
        // Fall „gar nichts gewählt" ist oben über $validChoice bereits behandelt; hier greift nur
        // „gewählt, aber keine der gewählten Optionen im Zeitraum frei".
        foreach ($multiGroups as $g => $_) {
            if (!empty($altGroupRequired[$g]) && empty($altGroupFailed[$g]) && empty($multiGroupSatisfied[$g])) {
                $phase->satisfiable = false;
                if ($phase->error === null) {
                    $phase->error = 'Keine deiner gewählten Optionen für „' . $g . '" ist im gewählten Zeitraum frei — bitte eine andere Option oder andere Tage wählen.';
                }
            }
        }

        $phase->scheduleId = $scheduleId;
        return $phase;
    }

    /**
     * Lesbare Aufzählung der Options-Labels einer Alternativ-Gruppe für Fehlermeldungen.
     * @param array<string,bool> $options type_label => true
     */
    private function describeAltOptions(array $options): string
    {
        $labels = array_keys($options);
        if (empty($labels)) {
            return 'eine der angebotenen Optionen';
        }
        if (count($labels) === 1) {
            return $labels[0];
        }
        $last = array_pop($labels);
        return implode(', ', $labels) . ' oder ' . $last;
    }

    /**
     * Kandidaten-Ressourcen für ein Item, in stabiler Reihenfolge (specific_resource_id zuerst,
     * sonst alle des Typs nach ID). Nur Ressourcen, die der User buchen darf ($allowed).
     * @param array<int,string> $typeMap resource_id → Geräte-Typ-Label
     * @return int[]
     */
    private function candidateResourceIds(array $row, array $allowed, array $typeMap): array
    {
        $specific = isset($row['specific_resource_id']) && $row['specific_resource_id'] !== null
            ? (int)$row['specific_resource_id'] : 0;
        if ($specific > 0) {
            // Konkretes Gerät: nur wenn buchbar/erlaubt.
            return isset($allowed[$specific]) ? [$specific] : [];
        }

        $typeLabel = (string)($row['type_label'] ?? '');
        if ($typeLabel === '') {
            return [];
        }
        // Optionaler Modellfilter: „3× Meta Quest 3" statt „3 beliebige VR-Brillen". Ohne Angabe
        // bleibt es beim bisherigen Verhalten (ganzer Geräte-Typ).
        $modelLabel = trim((string)($row['model_label'] ?? ''));
        $modelMap = $modelLabel !== '' ? $this->cachedModelMap() : [];

        // Alle erlaubten Ressourcen, deren Geräte-Typ (Attr „Geräte-Typ") == type_label.
        $ids = [];
        foreach ($allowed as $rid => $resource) {
            if (($typeMap[(int)$rid] ?? null) !== $typeLabel) {
                continue;
            }
            if ($modelLabel !== '' && ($modelMap[(int)$rid] ?? null) !== $modelLabel) {
                continue;
            }
            $ids[] = (int)$rid;
        }
        sort($ids);
        return self::SortByLeastRecentlyUsed($ids, $this->cachedLastUsed());
    }

    /**
     * Geräte-Typ je Ressource aus custom_attribute_values (Attr „Geräte-Typ", Kategorie 4).
     * @return array<int,string> resource_id → Typ-Label
     */
    private function buildTypeMap(): array
    {
        return self::AttributeMap('Geräte-Typ');
    }

    /** Modell-Map, einmal je Resolver-Instanz geladen. @return array<int,string> */
    private function cachedModelMap(): array
    {
        if ($this->modelMapCache === null) {
            $this->modelMapCache = self::ModelMap();
        }
        return $this->modelMapCache;
    }

    /** Zuletzt-benutzt-Map, einmal je Resolver-Instanz geladen. @return array<int,string> */
    private function cachedLastUsed(): array
    {
        if ($this->lastUsedCache === null) {
            $this->lastUsedCache = self::LastUsedMap();
        }
        return $this->lastUsedCache;
    }

    /**
     * Geräte-Typ je Ressource — öffentlich, damit auch Aufrufer außerhalb des Resolvers
     * (z. B. die Mehrfach-Buchung) Typen anbieten können, ohne die Abfrage zu wiederholen.
     * @return array<int,string> resource_id → Typ-Label
     */
    public static function TypeMap(): array
    {
        return self::AttributeMap('Geräte-Typ');
    }

    /**
     * Modellfamilie je Ressource (Attr „Modell", Migration 022). Leer, solange nicht gepflegt.
     * @return array<int,string> resource_id → Modell-Label
     */
    public static function ModelMap(): array
    {
        return self::AttributeMap('Modell');
    }

    /**
     * Zuletzt-benutzt je Ressource — Grundlage für eine faire Rotation.
     *
     * Vorher bekam immer die Einheit mit der kleinsten resource_id den Zuschlag; über die Historie
     * lief das auf 14 bis 32 Ausleihen je Gerät hinaus. Wer am längsten nicht dran war, kommt jetzt
     * zuerst. Geräte ohne Historie stehen ganz vorn.
     *
     * @return array<int,string> resource_id => letztes Ausleihende (UTC, 'Y-m-d H:i:s')
     */
    public static function LastUsedMap(): array
    {
        $map = [];
        try {
            $db = ServiceLocator::GetDatabase();
            $cmd = new AdHocCommand(
                'SELECT rr.resource_id AS rid, MAX(ri.end_date) AS last_used '
                . 'FROM reservation_resources rr '
                . 'JOIN reservation_series rs ON rs.series_id = rr.series_id AND rs.status_id <> 2 '
                . 'JOIN reservation_instances ri ON ri.series_id = rs.series_id '
                // Nur ABGESCHLOSSENE Ausleihen zählen. Ohne diese Bedingung würde eine Buchung in
                // sechs Monaten wie eine gerade erfolgte Nutzung wirken und das Gerät dauerhaft
                // nach hinten sortieren, obwohl es tatsächlich lange nicht dran war.
                . 'AND ri.end_date <= UTC_TIMESTAMP() '
                . 'GROUP BY rr.resource_id'
            );
            $reader = $db->Query($cmd);
            while ($r = $reader->GetRow()) {
                $map[(int)$r['rid']] = (string)$r['last_used'];
            }
            $reader->Free();
        } catch (Exception $e) {
            return []; // ohne Historie bleibt es bei der bisherigen Reihenfolge
        }
        return $map;
    }

    /**
     * Sortiert Ressourcen-IDs „am längsten nicht benutzt zuerst"; bei Gleichstand nach ID, damit
     * die Reihenfolge stabil bleibt.
     *
     * @param  int[]             $ids
     * @param  array<int,string> $lastUsed
     * @return int[]
     */
    public static function SortByLeastRecentlyUsed(array $ids, array $lastUsed): array
    {
        usort($ids, static function ($a, $b) use ($lastUsed) {
            $la = $lastUsed[$a] ?? '';
            $lb = $lastUsed[$b] ?? '';
            if ($la === $lb) {
                return $a <=> $b;
            }
            return strcmp($la, $lb); // '' (nie benutzt) sortiert vor jedem Datum
        });
        return $ids;
    }

    /**
     * Werte EINES Ressourcen-Attributs, per display_label aufgelöst. Die numerische ID ist je
     * Installation verschieden und darf nirgends fest verdrahtet werden.
     * @return array<int,string> resource_id → Wert
     */
    private static function AttributeMap(string $label): array
    {
        $map = [];
        $db = ServiceLocator::GetDatabase();
        $cmd = new AdHocCommand(
            'SELECT v.entity_id AS rid, v.attribute_value AS t FROM custom_attribute_values v ' .
            'JOIN custom_attributes a ON a.custom_attribute_id = v.custom_attribute_id ' .
            'WHERE a.display_label = @l AND a.attribute_category = @c'
        );
        $cmd->AddParameter(new Parameter('@l', $label));
        $cmd->AddParameter(new Parameter('@c', CustomAttributeCategory::RESOURCE));
        $reader = $db->Query($cmd);
        while ($r = $reader->GetRow()) {
            $val = trim((string)$r['t']);
            if ($val !== '') {
                $map[(int)$r['rid']] = $val;
            }
        }
        $reader->Free();
        return $map;
    }

    /**
     * Kandidaten auf EINE Modellfamilie einschränken — die erste (alphabetisch), von der im Fenster
     * mindestens $quantity Einheiten frei und noch nicht anderweitig vergeben sind.
     *
     * Leeres Ergebnis bedeutet: keine Familie reicht allein. Der Aufrufer meldet das als Fehler —
     * ein Rückfall auf „irgendwelche Geräte des Typs" wäre genau der stille Modell-Mix, der
     * vermieden werden soll.
     *
     * @param  int[]              $candidateIds
     * @param  array<int,bool>    $used bereits in dieser Phase vergebene Ressourcen
     * @return int[]
     */
    private function sameFamilyCandidates(array $candidateIds, int $quantity, array $used, Date $begin, Date $end): array
    {
        if ($quantity <= 1 || empty($candidateIds)) {
            return $candidateIds;
        }
        $models = $this->cachedModelMap();
        $byFamily = [];
        foreach ($candidateIds as $rid) {
            $fam = $models[$rid] ?? '';
            if ($fam === '') {
                continue; // ohne gepflegtes Modell nicht zuordenbar
            }
            $byFamily[$fam][] = $rid;
        }
        ksort($byFamily);
        foreach ($byFamily as $ids) {
            $frei = [];
            foreach ($ids as $rid) {
                if (isset($used[$rid])) {
                    continue;
                }
                if ($this->isFree($rid, $begin, $end)) {
                    $frei[] = $rid;
                }
            }
            if (count($frei) >= $quantity) {
                return $ids; // ganze Familie zurückgeben; die Auswahl-Schleife nimmt daraus die freien
            }
        }
        return [];
    }

    /** Ist die Ressource im Zeitraum [$begin,$end) frei? (überlappende Reservierung = belegt) */
    private function isFree(int $rid, Date $begin, Date $end): bool
    {
        $items = $this->availability->GetItemsBetween($begin, $end, [$rid]);
        foreach ($items as $it) {
            if ($it->GetStartDate()->LessThan($end) && $it->GetEndDate()->GreaterThan($begin)) {
                return false;
            }
        }
        return true;
    }
}
