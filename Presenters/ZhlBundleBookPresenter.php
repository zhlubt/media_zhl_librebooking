<?php

require_once(ROOT_DIR . 'lib/Config/namespace.php');
require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'lib/Database/namespace.php');
require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Schedule/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Attributes/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Reservation/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlBundleResolver.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlSettings.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlSlotTitle.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlEinfuehrungErfahrung.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlVorlauf.php');
require_once(ROOT_DIR . 'Presenters/Reservation/ReservationPresenterFactory.php');
require_once(ROOT_DIR . 'Presenters/ZhlReservationFacade.php');
require_once(ROOT_DIR . 'Presenters/ZhlMediaInfoEmail.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTypeInfo.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlBookingDevices.php');
require_once(ROOT_DIR . 'Web/zhl-audit-lib.php');

/**
 * ZHL Bundle-Buchung (SPEC-BUNDLE-BOOKING). Bucht ein ganzes Bundle „in EINER Reservierung" (Codex:
 * NICHT „atomar" nennen) für die Aufnahme-Phase + optional eine getrennte, NICHT-atomare Folge-
 * Buchung (Schnitt-/VR-PC) NACH der Aufnahme. Alternativen (Stativ ODER Gimbal), Packliste
 * (Transportkiste/Ladegeräte, nicht buchbar), Übergabe/Einführung für die Main-Phase.
 *
 * Reuse aus ZhlBookPresenter (Muster bewusst gespiegelt, nicht geteilt — eigenständige Seite):
 * monthGrid/scheduleDayBounds, fetchHandoverSlots/persistHandover/backfillHandoverReference,
 * userIsCertified/createCertConfirmation, Terminplaner-Anbindung.
 */
class ZhlBundleBookPresenter
{
    private const WD = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    private const SCHEDULE_BUNDLE = 5; // „Medientechnik Verleih" (alle Bundle-Geräte) — Default-Layout.

    private $page;
    /** Vom Nutzer gewählter Aufnahme-Zeitraum + Slots (für Re-Render nach POST-Fehler; '' bei initialem GET). */
    private $postedStart = '';
    private $postedEnd = '';
    private $postedPickupSlot = '';
    private $postedEinfSlot = '';
    private $postedReturnSlot = '';
    /** B-remove: vom Nutzer abgewählte (entfernte) Bundle-Positions-IDs — für Re-Render nach POST-Fehler. */
    private $removedIds = [];
    /** Task C: gecachte buchbare/sichtbare Ressourcen-IDs (allowedResourceIds), pro Request. */
    private $allowedCache = null;

    public function __construct($page)
    {
        $this->page = $page;
    }

    /** GET: Bundle + Komposition + Kalender anzeigen (oder Erfolgs-Panel nach Redirect). */
    public function PageLoad(UserSession $user)
    {
        if (isset($_GET['booked'])) {
            $mainRef = trim((string)$_GET['booked']);
            $afterRef = isset($_GET['after']) ? trim((string)$_GET['after']) : '';
            $db = ServiceLocator::GetDatabase();
            $mediaInfos = ZhlTypeInfo::ForReference($db, $mainRef);
            if ($afterRef !== '') {
                $mediaInfos = array_merge($mediaInfos, ZhlTypeInfo::ForReference($db, $afterRef));
            }
            // Welche EINHEITEN wurden tatsächlich reserviert? Bis 08/2026 stand hier nur die
            // Buchungsnummer — wer ein Bundle buchte, erfuhr nie, welche Geräte er abholen soll.
            $this->page->BindSuccess([
                'mainReference' => $mainRef,
                'afterReference' => $afterRef,
                'afterWarning' => isset($_GET['warn']) ? trim((string)$_GET['warn']) : '',
                'pickupInfo' => isset($_GET['pickup']) ? trim((string)$_GET['pickup']) : '',
                'mediaInfos' => $mediaInfos,
                'mainDevices' => ZhlBookingDevices::NamesFor($db, $mainRef),
                'afterDevices' => $afterRef !== '' ? ZhlBookingDevices::NamesFor($db, $afterRef) : [],
            ]);
            return;
        }

        $tz = $user->Timezone;
        $bid = $this->readInt('bid', 0);
        $db = ServiceLocator::GetDatabase();

        // Ein „Bundle" mit genau EINER buchbaren Position ist in Wahrheit der Fall „n Geräte
        // desselben Typs" — dafür gibt es seit 08/2026 einen eigenen Weg, der Menge und Modell
        // wählen lässt. Solche Bundles leiten deshalb dorthin um (auch abgeschaltete, damit alte
        // Links und Lesezeichen nicht ins Leere laufen). Generelle Regel, kein fest verdrahtetes Bundle.
        $single = $this->singlePositionBundle($db, $bid);
        if ($single !== null) {
            $this->page->RedirectToMehrfach($single['type_label'], $single['quantity']);
            return;
        }

        $bundle = $this->loadBundle($db, $bid);
        if ($bundle === null) {
            $this->page->RedirectToDashboard();
            return;
        }
        // Slot-Geräte (z. B. Videostudio) → direkt in die stundenweise Einzelbuchung führen
        // (Nutzer-Wunsch: Bundle verlassen, Einzelgerät-Modus). Slot- vs. Tages-Zeitmodell und
        // gemischte Schedules lassen sich nicht als EIN Tages-Bundle buchen.
        $slotRid = $this->firstSlotResource($db, $bundle);
        if ($slotRid > 0) {
            $this->page->RedirectToResourceBooking($slotRid, $this->resourceScheduleId($db, $slotRid));
            return;
        }
        $aroundYmd = $this->readDate('rd', $tz);
        $this->bindForm($user, $bundle, $aroundYmd, '', [], [], 7, false);
    }

    /**
     * AJAX: Monats-Kalender für den Monat, der rd enthält, als JSON — damit blättert der Kalender
     * ohne Reload und der Aufnahme-Zeitraum darf über das Monatsende gehen. Bewertet dieselben
     * Positionen wie bindForm() (behaltene Pflichtpositionen, keep_ui/keep_item aus der Anfrage).
     */
    public function AjaxMonth(UserSession $user)
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $tz = $user->Timezone;
        $db = ServiceLocator::GetDatabase();
        $bundle = $this->loadBundle($db, $this->readInt('bid', 0));
        if ($bundle === null) {
            echo json_encode(['error' => 'bundle']);
            return;
        }
        $calItems = $this->applyKeepFilter($this->itemsForPhase($bundle, 'main'));
        [$calRequirements] = $this->bundleRequirements($db, $user, $calItems);
        $leitId = $this->calendarAnchorId($calRequirements);
        if ($leitId <= 0) {
            echo json_encode(['error' => 'anchor']);
            return;
        }
        $aroundYmd = $this->readDate('rd', $tz);
        echo json_encode(['cal' => $this->monthGridForBundle($user, $db, $calItems, $leitId, $aroundYmd)]);
    }

    /**
     * AJAX: Abhol- + Einführungstermine zum gewählten Aufnahme-Start als JSON. Wird vom Kalender-JS
     * aufgerufen, sobald ein Zeitraum gewählt ist — so werden die Termine GEGEN das gewählte Datum
     * (nicht das Default-Datum) gefiltert, ohne Page-Reload (Titel/Auswahl/Häkchen bleiben erhalten).
     */
    public function AjaxSlots(UserSession $user)
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $tz = $user->Timezone;
        $db = ServiceLocator::GetDatabase();
        $bundle = $this->loadBundle($db, $this->readInt('bid', 0));
        if ($bundle === null) {
            echo json_encode(['error' => 'bundle']);
            return;
        }
        $start = isset($_GET['start']) ? trim((string)$_GET['start']) : '';
        if (!$this->isYmd($start)) {
            echo json_encode(['error' => 'date']);
            return;
        }
        // Task B: Nutzungs-Ende (gewählter End-Tag) mitführen → Abhol-/Einführungs-Slots, deren Abholtag
        // die Geräte nicht durchgehend bis zum Nutzungsende frei lässt, gar nicht erst anbieten. Fehlt
        // das Ende (Altclients), fällt der Filter auf [start..start] zurück (mindestens der Starttag).
        // Dient zugleich als Rückgabe-Floor (SPEC-RUECKGABE).
        $end = isset($_GET['end']) ? trim((string)$_GET['end']) : '';
        if (!$this->isYmd($end) || strcmp($end, $start) < 0) {
            $end = $start;
        }
        // Codex-Fix (Task B): „zusammen/getrennt" mitführen. NUR im „zusammen"-Modus ist der Einführungs-
        // Slot zugleich der Übergabetag (Reservierung beginnt dann an diesem Tag) → nur dann den Einführungs-
        // Slot gegen das Geräte-Fenster bis Nutzungsende filtern. Im „getrennt"-Modus ist die Einführung ein
        // reiner Personentermin ohne Gerätebindung → KEIN Geräte-Fenster-Filter (er war sonst zu streng).
        $mode = ($_GET['mode'] ?? '') === 'getrennt' ? 'getrennt' : 'zusammen';
        // B-remove: Abhol-/Einführungstermine GEGEN die aktuell behaltenen Positionen berechnen — wählt
        // der Nutzer das einzige einführungs-/abholpflichtige Gerät ab, liefert das VM null (kein Pflicht-Slot).
        $mainItems = $this->applyKeepFilter($this->itemsForPhase($bundle, 'main'));
        // E1: Die in der UI gewählten Alternativ-Optionen (choice-Gruppen) mitführen, damit der Slot-Filter
        // nur gegen die TATSÄCHLICH gewählte Option prüft — konsistent mit dem Resolver (löst genau eine
        // Option auf). Ohne diese Wahl gälte ein Slot als frei, sobald IRGENDEINE Option der Gruppe frei ist.
        $altChoices = $this->collectAltChoices($bundle);
        echo json_encode([
            'pickup' => $this->buildPickupVm($db, $user, $mainItems, $start, $end, $tz, $altChoices),
            'einf' => $this->buildEinfVm($db, $user, $mainItems, $start, $end, $tz, $mode, $altChoices),
            'return' => $this->buildReturnVm($db, $user, $mainItems, $start, $end, $tz, $altChoices),
            // Transparenz: welche EINHEITEN würde der Resolver für diesen Zeitraum zuteilen? Bis 08/2026
            // stand im Formular nur „5× VR-Brille" — der Nutzer erfuhr erst nach der Buchung (bzw. gar
            // nicht), ob er Quest 3 oder Pico bekommt.
            'devices' => $this->previewDevices($user, $mainItems, $start, $end, $altChoices, $tz),
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Vorschau der konkret zugeteilten Einheiten für [start..end] — dieselbe Auflösung wie beim
     * Buchen (Grobfenster über die ganzen Tage), nur ohne Nebenwirkungen.
     *
     * BEWUSST „voraussichtlich": zwischen Anzeige und Absenden kann eine konkurrierende Buchung die
     * Zuteilung verschieben. Verbindlich ist erst die Prüfung im POST.
     *
     * @param  array[] $mainItems
     * @return array{ok:bool,names:string[],note:string}
     */
    private function previewDevices(UserSession $user, array $mainItems, string $start, string $end, array $altChoices, $tz): array
    {
        try {
            $begin = Date::Parse($start . ' 00:00:00', $tz);
            $stop = Date::Parse($end . ' 00:00:00', $tz)->AddDays(1);
            $phase = $this->buildResolver($user)->ResolvePhase($mainItems, $begin, $stop, $altChoices, $user, 'main');
            if (!$phase->satisfiable) {
                return ['ok' => false, 'names' => [], 'note' => (string)($phase->error ?? '')];
            }
            $ids = $phase->AllResourceIds();
            if (empty($ids)) {
                return ['ok' => false, 'names' => [], 'note' => ''];
            }
            return ['ok' => true, 'names' => $this->resourceNamesFor($ids), 'note' => ''];
        } catch (Exception $e) {
            // Die Vorschau ist Komfort — sie darf die Terminauswahl nie blockieren.
            return ['ok' => false, 'names' => [], 'note' => ''];
        }
    }

    /**
     * Namen zu Ressourcen-IDs, in der übergebenen Reihenfolge. Eine Abfrage.
     * @param  int[] $ids
     * @return string[]
     */
    private function resourceNamesFor(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return [];
        }
        // EIN Array-Parameter (der Adapter baut die IN-Liste). Nummerierte Namen wären hier ein
        // Fehler: die Parameter-Ersetzung ist ein str_replace — @n1 trifft auch in @n10.
        $cmd = new AdHocCommand('SELECT resource_id, name FROM resources WHERE resource_id IN (@rids)');
        $cmd->AddParameter(new Parameter('@rids', $ids));
        $map = [];
        $reader = ServiceLocator::GetDatabase()->Query($cmd);
        while ($row = $reader->GetRow()) {
            $map[(int)$row['resource_id']] = (string)$row['name'];
        }
        $reader->Free();
        $out = [];
        foreach ($ids as $rid) {
            if (isset($map[$rid])) {
                $out[] = $map[$rid];
            }
        }
        return $out;
    }

    /**
     * Notiz für den Terminplaner-Slot — das ist der Text, den der AUSLEIHENDE in seinem eigenen
     * Kalendereintrag sieht (der Terminplaner verschickt die iCal-Einladung, nicht wir).
     *
     * Enthält bewusst dasselbe wie der Team-Kalender: welche Geräte, wie lange, wie zurück.
     * Auf 900 Zeichen begrenzt, damit die Fremd-API nicht am Feldlimit scheitert.
     *
     * @param string[] $deviceNames
     */
    private function slotNote(string $prefix, string $projectTitle, array $deviceNames, ?Date $loanEnd, string $returnHint, $tz): string
    {
        $parts = [trim($prefix . ' — ' . $projectTitle)];
        if ($deviceNames) {
            $liste = count($deviceNames) <= 6
                ? implode(', ', $deviceNames)
                : implode(', ', array_slice($deviceNames, 0, 6)) . ' und ' . (count($deviceNames) - 6) . ' weitere';
            $parts[] = 'Geräte: ' . $liste;
        }
        if ($loanEnd !== null) {
            $parts[] = 'Ausleihe bis ' . $loanEnd->ToTimezone($tz)->Format('d.m.Y, H:i') . ' Uhr';
        }
        if (trim($returnHint) !== '') {
            $parts[] = 'Rückgabe: ' . trim($returnHint);
        }
        return mb_substr(implode(' | ', $parts), 0, 900);
    }

    /** POST: Bundle verbindlich buchen (Main-Phase + optional After-Phase). */
    public function HandlePost(UserSession $user)
    {
        $tz = $user->Timezone;
        $db = ServiceLocator::GetDatabase();
        $bid = (int)$this->post('bid');
        $bundle = $this->loadBundle($db, $bid);
        if ($bundle === null) {
            $this->page->RedirectToDashboard();
            return;
        }
        // Defensiv: ein (z. B. gecachtes) Bundle-Formular für ein Slot-Gerät landet ebenfalls in der
        // stundenweisen Einzelbuchung statt in der hier nicht passenden Tages-Bundle-Buchung.
        $slotRid = $this->firstSlotResource($db, $bundle);
        if ($slotRid > 0) {
            $this->page->RedirectToResourceBooking($slotRid, $this->resourceScheduleId($db, $slotRid));
            return;
        }

        $projectTitle = trim((string)$this->post('projectTitle'));
        $dayStartRaw = $this->post('dayStart');
        $dayEndRaw = $this->post('dayEnd');
        // Gewählten Zeitraum merken → bei jedem Fehler-Re-Render bleiben Auswahl + Termine erhalten.
        $this->postedStart = $this->isYmd($dayStartRaw) ? $dayStartRaw : '';
        $this->postedEnd = $this->isYmd($dayEndRaw) ? $dayEndRaw : '';
        $this->postedPickupSlot = (string)$this->post('pickup_slot');
        $this->postedEinfSlot = (string)$this->post('einf_slot');
        $this->postedReturnSlot = (string)$this->post('return_slot');
        $altChoices = $this->collectAltChoices($bundle);
        $afterChosen = $this->post('afterChosen') === '1' && $this->bundleHasAfter($bundle);
        $afterDays = $this->clampAfterDays((int)$this->post('afterDays'));

        // --- Doppel-Submit-Schutz: per-Load-Nonce in der Session prüfen + verbrauchen. ---
        $nonce = $this->post('formNonce');
        if (!$this->consumeNonce($nonce)) {
            $this->bindForm($user, $bundle, $dayStartRaw !== '' ? $dayStartRaw : $this->today($tz), $projectTitle, $altChoices, ['Das Formular wurde bereits abgeschickt (oder ist abgelaufen). Bitte lade die Seite neu und versuche es erneut.'], $afterDays, $afterChosen);
            return;
        }

        if ($projectTitle === '') {
            $this->bindForm($user, $bundle, $dayStartRaw !== '' ? $dayStartRaw : $this->today($tz), $projectTitle, $altChoices, ['Bitte gib einen Titel für dein Projekt an.'], $afterDays, $afterChosen);
            return;
        }

        // Aufnahme-Zeitraum aus dem Monats-Kalender (Klick-Spanne ganze Tage).
        $validStart = $this->isYmd($dayStartRaw);
        $validEnd = $this->isYmd($dayEndRaw);
        if (!$validStart || !$validEnd || strcmp($dayEndRaw, $dayStartRaw) < 0) {
            $this->bindForm($user, $bundle, $validStart ? $dayStartRaw : $this->today($tz), $projectTitle, $altChoices, ['Bitte wähle im Kalender einen Start- und End-Tag für die Aufnahme.'], $afterDays, $afterChosen);
            return;
        }

        // B-remove: abgewählte Positionen aus „Das ist im Bundle" entfernen (vor der Auflösung).
        $mainItems = $this->applyKeepFilter($this->itemsForPhase($bundle, 'main'));
        if (!empty($_POST['keep_ui'])) {
            $bookable = 0;
            foreach ($mainItems as $it) {
                if ((int)$it['quantity'] > 0) {
                    $bookable++;
                }
            }
            if ($bookable === 0) {
                $this->bindForm($user, $bundle, $validStart ? $dayStartRaw : $this->today($tz), $projectTitle, $altChoices, ['Bitte mindestens eine Position im Bundle behalten — sonst gibt es nichts zu buchen.'], $afterDays, $afterChosen);
                return;
            }
        }

        $resolver = $this->buildResolver($user);

        // --- 1. Verfügbarkeit ZUERST über die GANZEN gewählten Tage prüfen (schedule-agnostisches
        //     Grobfenster), damit der Resolver die konkreten Geräte – und damit ihren ECHTEN Schedule –
        //     bestimmt. Die danach berechneten präzisen Buchungszeiten liegen INNERHALB dieses Fensters
        //     (Grob ⊇ Präzise) → bleiben frei. So stammen die Tagesgrenzen garantiert vom tatsächlich
        //     reservierten Schedule, nicht von einem geratenen Leitgerät / pauschal SCHEDULE_BUNDLE=5.
        //     Geräte liegen auf eigenen Schedules (Drohne=7, VR=2, Videostudio=8 …) mit anderen Perioden-
        //     Grenzen; ein Ende auf Schedule-5-Grenze (22:00) ist dort ungültig → „Die angeforderte Endzeit
        //     ist nicht gültig". Mit dem echten Schedule passt das Ende auf eine gültige Periodengrenze. ---
        $coarseBeginUtc = Date::Parse($dayStartRaw . ' 00:00:00', $tz);
        $coarseEndUtc = Date::Parse($dayEndRaw . ' 00:00:00', $tz)->AddDays(1);
        $mainPhase = $resolver->ResolvePhase($mainItems, $coarseBeginUtc, $coarseEndUtc, $altChoices, $user, 'main');
        if (!$mainPhase->satisfiable) {
            $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, [$mainPhase->error ?? 'Das Bundle ist im gewählten Zeitraum nicht vollständig verfügbar.'], $afterDays, $afterChosen);
            return;
        }

        // Präzise Tagesgrenzen aus dem Schedule, den der Resolver tatsächlich zugeteilt hat.
        $mainScheduleId = (int)($mainPhase->scheduleId ?? self::SCHEDULE_BUNDLE);
        if ($mainScheduleId <= 0) {
            $mainScheduleId = self::SCHEDULE_BUNDLE;
        }
        $startBounds = $this->scheduleDayBounds($user, $mainScheduleId, $dayStartRaw);
        $endBounds = $this->scheduleDayBounds($user, $mainScheduleId, $dayEndRaw);
        $beginTime = $startBounds['begin'];
        $endTime = $endBounds['end'];
        $endOffset = $endBounds['endNextDay'] ? 1 : 0;
        $mainEndDate = Date::Parse($dayEndRaw . ' 00:00:00', $tz)->AddDays($endOffset)->Format('Y-m-d');
        $mainBeginUtc = Date::Parse($dayStartRaw . ' ' . $beginTime, $tz);
        $mainEndUtc = Date::Parse($mainEndDate . ' ' . $endTime, $tz);

        $afterPhase = null;
        $afterBeginDate = null;
        $afterEndDate = null;
        $afterBeginTime = null;
        $afterEndTime = null;
        if ($afterChosen) {
            // After-Phase = [Aufnahme-Ende+1 … +Dauer]. Der Schnitt-/VR-PC startet am TAG NACH dem
            // Aufnahme-Ende (mainEndDate), nicht am Aufnahme-Ende selbst (sonst überlappt der
            // Schnittplatz mit der laufenden Aufnahme). Beginn-Tag = mainEndDate + 1 Tag.
            $afterBeginDate = Date::Parse($mainEndDate . ' 00:00:00', $tz)->AddDays(1)->Format('Y-m-d');
            // Ende-Tag = Beginn-Tag + (Dauer-1), damit der Zeitraum genau $afterDays Kalendertage umfasst.
            $afterEndDate = Date::Parse($afterBeginDate . ' 00:00:00', $tz)->AddDays($afterDays - 1)->Format('Y-m-d');
            $afterItems = $this->itemsForPhase($bundle, 'after');
            // Wie Main: erst über die ganzen Tage auflösen (Grobfenster) → Schedule der After-Geräte
            // (Schnitt-/VR-PC liegt auf eigenem Schedule), dann präzise Grenzen daraus berechnen.
            $afterCoarseBegin = Date::Parse($afterBeginDate . ' 00:00:00', $tz);
            $afterCoarseEnd = Date::Parse($afterEndDate . ' 00:00:00', $tz)->AddDays(1);
            $afterPhase = $resolver->ResolvePhase($afterItems, $afterCoarseBegin, $afterCoarseEnd, $altChoices, $user, 'after');
            // After-Items sind optional (required=0) — bei Nicht-Verfügbarkeit klare Meldung, KEINE Buchung.
            if (!$afterPhase->satisfiable || count($afterPhase->AllResourceIds()) === 0) {
                // D/E: statt Sackgasse den NÄCHSTEN freien Zeitraum für den Schnitt-/VR-PC anzeigen
                // (Vorwärts-Scan ab dem geplanten After-Beginn) + Wunschtermin-Andockpunkt.
                $nextFree = $this->earliestAfterWindow($user, $afterItems, $afterBeginDate, $afterDays, $altChoices, $tz);
                if ($nextFree !== null) {
                    $nf = Date::Parse($nextFree . ' 00:00:00', $tz);
                    $nfLabel = self::WD[(int)$nf->Format('N')] . ' ' . $nf->Format('d.m.Y');
                    $msg = 'Der Schnitt-/VR-PC ist direkt nach deiner Aufnahme nicht für ' . $afterDays . ' Tage frei. '
                        . 'Frühester freier Schnitt-Zeitraum (' . $afterDays . ' Tage): ab ' . $nfLabel . '. '
                        . 'Tipp: Aufnahme ohne Schnittplatz buchen und den Schnitt-/VR-PC separat für diesen Zeitraum buchen — oder unten einen Wunschtermin anfragen.';
                } else {
                    $msg = 'Der Schnitt-/VR-PC ist in den nächsten Wochen für keine ' . $afterDays . '-Tage-Spanne durchgängig frei. '
                        . 'Buche die Aufnahme ohne Schnittplatz und frage unten einen Wunschtermin für den Schnitt-/VR-PC an.';
                }
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, [$msg], $afterDays, $afterChosen);
                return;
            }
            $afterScheduleId = (int)($afterPhase->scheduleId ?? self::SCHEDULE_BUNDLE);
            if ($afterScheduleId <= 0) {
                $afterScheduleId = self::SCHEDULE_BUNDLE;
            }
            $ab = $this->scheduleDayBounds($user, $afterScheduleId, $afterBeginDate);
            $ae = $this->scheduleDayBounds($user, $afterScheduleId, $afterEndDate);
            $afterBeginTime = $ab['begin'];
            $afterEndTime = $ae['end'];
            $afterEndOffset = $ae['endNextDay'] ? 1 : 0;
            $afterEndDate = Date::Parse($afterEndDate . ' 00:00:00', $tz)->AddDays($afterEndOffset)->Format('Y-m-d');
            $afterBeginUtc = Date::Parse($afterBeginDate . ' ' . $afterBeginTime, $tz);
            $afterEndUtc = Date::Parse($afterEndDate . ' ' . $afterEndTime, $tz);
        }

        // --- 2. max_resources_per_reservation respektieren (0 = unlimitiert). ---
        $mainResourceIds = $mainPhase->AllResourceIds();
        $maxPer = $this->maxResourcesPerReservation($db, (int)($mainPhase->scheduleId ?? self::SCHEDULE_BUNDLE));
        if ($maxPer > 0 && count($mainResourceIds) > $maxPer) {
            $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Dieses Bundle braucht mehr Geräte (' . count($mainResourceIds) . '), als pro Reservierung erlaubt sind (' . $maxPer . '). Bitte beim ZHL-Team melden.'], $afterDays, $afterChosen);
            return;
        }
        if (empty($mainResourceIds)) {
            $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Es konnten keine buchbaren Geräte für die Aufnahme aufgelöst werden.'], $afterDays, $afterChosen);
            return;
        }

        // --- 2b. Vorlauffrist des Bundles (strengste Frist aller zugeteilten Geräte, um die ZHL-Toleranz
        //         entspannt). Eigene, verständliche Meldung statt des rohen MinNotice-Fehlers der nativen
        //         Regel — und zugleich die Untergrenze für die Abhol-/Einführungstermine unten. ---
        $bundleNoticeSec = $this->bundleNoticeSeconds($user, $db, $mainResourceIds);
        $terminFloorYmd = $this->bundleEarliestYmd($user, $db, (int)$mainResourceIds[0], $bundleNoticeSec);
        if ($terminFloorYmd !== null && strcmp($dayStartRaw, $terminFloorYmd) < 0) {
            $tage = (int)ceil($bundleNoticeSec / 86400);
            $this->bindForm($user, $bundle, $terminFloorYmd, $projectTitle, $altChoices, ['Dieses Bundle braucht ' . $tage . ' Tage Vorlauf — der früheste mögliche Aufnahme-Beginn ist ' . Date::Parse($terminFloorYmd . ' 00:00:00', $tz)->Format('d.m.Y') . '.'], $afterDays, $afterChosen);
            return;
        }

        // --- 3. Pflicht-Attribute (z. B. Haftpflichtversicherung) — VOR jeder Buchung einsammeln/prüfen.
        //        Die native Save-Validierung verlangt sie ohnehin; durch frühes Einsammeln scheitert ein
        //        fehlendes Pflichtfeld VOR jeder Terminplaner-Buchung (keine verwaisten Termine). ---
        $primary = (int)$mainResourceIds[0];
        $additional = array_slice($mainResourceIds, 1);
        $attrValues = [];
        $facadeAttrs = [];
        foreach ($this->applicableReservationAttributes($primary, (bool)$user->IsAdmin) as $a) {
            $val = isset($_POST['attr_' . $a->Id()]) ? trim((string)$_POST['attr_' . $a->Id()]) : '';
            $attrValues[(int)$a->Id()] = $val;
            $o = new stdClass();
            $o->Id = (int)$a->Id();
            $o->Value = $val;
            $facadeAttrs[] = $o;
        }

        // --- 4. Einführung VALIDIEREN + Slot serverseitig auflösen (NOCH NICHT buchen). ---
        $einfPlan = null;
        $einfNeed = $this->firstResourceNeedingEinf($db, $user, $mainResourceIds);
        if ($einfNeed !== null) {
            $chosenSlot = $this->post('einf_slot');
            if ($chosenSlot === '') {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Für mindestens ein Gerät dieses Bundles ist eine Einführung nötig — bitte zuerst einen Einführungstermin wählen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $loanStartUtc = $this->terminCeilingUtc($dayStartRaw, $tz);
            $ef = $this->fetchEinfuehrungSlots($einfNeed['einfuehrung_typ'], $einfNeed['tp_member_id'], $loanStartUtc, $tz, $terminFloorYmd);
            $einfResolved = null;
            foreach ($ef['slots'] as $s) {
                if ((string)$s['slot_id'] === (string)$chosenSlot) {
                    $einfResolved = $s;
                    break;
                }
            }
            if ($einfResolved === null) {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der gewählte Einführungstermin ist nicht mehr verfügbar — bitte neu wählen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $einfMemberId = (int)($einfResolved['member_id'] ?? $ef['memberId'] ?? 0);
            $einfTypeId = (int)($einfResolved['type_id'] ?? $ef['typeId'] ?? 0);
            if ($einfMemberId <= 0 || $einfTypeId <= 0) {
                Log::Error('ZHL-Bundle Einführung: ungültige Terminplaner-IDs (member=%s, type=%s) für res=%s', $einfMemberId, $einfTypeId, (int)$einfNeed['resourceId']);
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der Einführungstermin konnte nicht aufgelöst werden. Bitte beim ZHL-Team melden.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $einfStartUtc = !empty($einfResolved['start_utc']) ? Date::Parse($einfResolved['start_utc'], 'UTC')->Format('Y-m-d H:i:s') : null;
            $einfEndUtc = !empty($einfResolved['end_utc']) ? Date::Parse($einfResolved['end_utc'], 'UTC')->Format('Y-m-d H:i:s') : $einfStartUtc;
            $einfPlan = ['slot_id' => $chosenSlot, 'member_id' => $einfMemberId, 'type_id' => $einfTypeId, 'resourceId' => (int)$einfNeed['resourceId'], 'start_utc' => $einfStartUtc, 'end_utc' => $einfEndUtc];
        }

        // --- 5. Abholung VALIDIEREN + Slot serverseitig auflösen (NOCH NICHT buchen). ---
        // „Zusammen" (Nutzer-Wahl 2026-06-26): EIN gemeinsamer Termin (der Einführungs-Slot) deckt
        // Einführung UND Abholung ab → KEIN separater Abholtermin. Nur möglich, wenn beides ansteht
        // (Einführung gewählt + persönliche Abholung greift). Default „zusammen" (Bundle-Einführung ist Pflicht).
        $handoverMode = ($this->post('handover_mode') === 'getrennt') ? 'getrennt' : 'zusammen';
        $pickupPlan = null;
        $pickupNeed = $this->firstResourceNeedingPickup($db, $mainResourceIds);
        $combined = ($handoverMode === 'zusammen') && $einfPlan !== null
            && $pickupNeed !== null && $this->pickupApplies($pickupNeed);
        if ($pickupNeed !== null && !$combined) {
            $mandatory = $this->pickupApplies($pickupNeed) && !$user->IsAdmin;
            $pickupSlot = $this->post('pickup_slot');
            if ($mandatory && $pickupSlot === '') {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Für dieses Bundle ist eine persönliche Abholung Pflicht — bitte einen Abholtermin wählen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            if ($pickupSlot !== '') {
                $loanStartUtc = $this->terminCeilingUtc($dayStartRaw, $tz);
                $typeLabels = $this->handoverTypeLabels();
                $f = $this->fetchHandoverSlots($typeLabels, $pickupNeed['tp_member_id'], $loanStartUtc, $tz, $terminFloorYmd);
                $resolved = null;
                foreach ($f['slots'] as $s) {
                    if ((string)$s['slot_id'] === (string)$pickupSlot) {
                        $resolved = $s;
                        break;
                    }
                }
                if ($resolved === null) {
                    $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der gewählte Abholtermin ist nicht mehr verfügbar — bitte neu wählen.'], $afterDays, $afterChosen, $attrValues);
                    return;
                }
                $pickupMemberId = (int)($resolved['member_id'] ?? $f['memberId'] ?? 0);
                $pickupTypeId = (int)($resolved['type_id'] ?? $f['typeId'] ?? 0);
                if ($pickupMemberId <= 0 || $pickupTypeId <= 0) {
                    Log::Error('ZHL-Bundle Abholung: ungültige Terminplaner-IDs (member=%s, type=%s)', $pickupMemberId, $pickupTypeId);
                    $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der Abholtermin konnte nicht aufgelöst werden. Bitte beim ZHL-Team melden.'], $afterDays, $afterChosen, $attrValues);
                    return;
                }
                $pickupPlan = ['slot_id' => $pickupSlot, 'member_id' => $pickupMemberId, 'type_id' => $pickupTypeId, 'start_utc' => $resolved['start_utc'], 'end_utc' => $resolved['end_utc'], 'resourceId' => (int)$pickupNeed['resourceId']];
            }
        }

        // --- 5b. Rückgabe VALIDIEREN + Slot serverseitig auflösen (SPEC-RUECKGABE, NOCH NICHT buchen). ---
        //        Symmetrisch zur Abholung: Pflicht bei persönlicher Rückgabe (Admins ausgenommen). Der
        //        „kein Slot frei"-Fall darf nicht endgültig blockieren (Andock-Punkt Wunschtermin).
        $returnPlan = null;
        // Rückgabe-Modell über die TATSÄCHLICH zugeteilten Einheiten (exakte Schnittmenge der Ablageorte).
        $returnCfg = $this->bundleReturnConfig($db, $user, $mainResourceIds);
        $returnMode = (string)$this->post('return_mode');
        if ($returnCfg['applies'] && $returnMode === 'ablage' && in_array('ablage', $returnCfg['modes'], true)) {
            // --- Selbst-Ablage: Ort + selbst gewählter Zeitpunkt, kein Terminplaner-Termin. ---
            $floorUtc = $this->returnFloorUtc($dayStartRaw, '09:00', $dayEndRaw, $tz);
            $locId = (int)$this->post('return_location');
            $ort = null;
            foreach ($returnCfg['locations'] as $o) {
                if ($o['id'] === $locId) {
                    $ort = $o;
                    break;
                }
            }
            if ($ort === null) {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Bitte einen Ablageort wählen, der für ALLE Geräte dieses Bundles zugelassen ist.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $dropYmd = (string)$this->post('return_drop_date');
            $dropHm = (string)$this->post('return_drop_time');
            if (!$this->isYmd($dropYmd) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $dropHm)) {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Bitte Datum und Uhrzeit angeben, wann du die Geräte ablegst.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $dropUtc = Date::Parse($dropYmd . ' ' . $dropHm, $tz)->ToTimezone('UTC')->Format('Y-m-d H:i:s');
            if (strcmp($dropUtc, $floorUtc) < 0) {
                $floorLabel = Date::Parse($floorUtc, 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i');
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Die Ablage darf nicht vor dem Ende deiner Nutzung liegen (frühestens ' . $floorLabel . ' Uhr).'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $returnPlan = [
                'mode' => 'ablage',
                'slot_id' => null,
                'member_id' => 0,
                'type_id' => 0,
                'location_id' => $ort['id'],
                'location_label' => $ort['label'],
                'resourceId' => (int)$returnCfg['memberRid'],
                'start_utc' => $dropUtc,
                'end_utc' => $dropUtc,
            ];
        } elseif ($returnCfg['applies']) {
            $returnNeed = ['resourceId' => (int)$returnCfg['memberRid']] + $this->lookupUebergabe($db, (int)$returnCfg['memberRid']);
            $returnSlot = $this->post('return_slot');
            if ($returnSlot === '') {
                $msg = in_array('ablage', $returnCfg['modes'], true)
                    ? 'Bitte festlegen, wie du die Geräte zurückgibst: persönlich zu einem Termin oder selbst ablegen.'
                    : 'Für dieses Bundle ist eine persönliche Rückgabe Pflicht — bitte einen Rückgabetermin wählen.';
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, [$msg], $afterDays, $afterChosen, $attrValues);
                return;
            }
            {
                $floorUtc = $this->returnFloorUtc($dayStartRaw, '09:00', $dayEndRaw, $tz);
                $typeLabels = $this->handoverTypeLabels();
                $rf = $this->fetchReturnSlots($typeLabels, $returnNeed['tp_member_id'], $floorUtc, $tz);
                $rResolved = null;
                foreach ($rf['slots'] as $s) {
                    if ((string)$s['slot_id'] === (string)$returnSlot) {
                        $rResolved = $s;
                        break;
                    }
                }
                if ($rResolved === null) {
                    $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der gewählte Rückgabetermin ist nicht mehr verfügbar — bitte neu wählen.'], $afterDays, $afterChosen, $attrValues);
                    return;
                }
                $returnMemberId = (int)($rResolved['member_id'] ?? $rf['memberId'] ?? 0);
                $returnTypeId = (int)($rResolved['type_id'] ?? $rf['typeId'] ?? 0);
                if ($returnMemberId <= 0 || $returnTypeId <= 0) {
                    Log::Error('ZHL-Bundle Rückgabe: ungültige Terminplaner-IDs (member=%s, type=%s)', $returnMemberId, $returnTypeId);
                    $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der Rückgabetermin konnte nicht aufgelöst werden. Bitte beim ZHL-Team melden.'], $afterDays, $afterChosen, $attrValues);
                    return;
                }
                $returnStartUtc = Date::Parse($rResolved['start_utc'], 'UTC')->Format('Y-m-d H:i:s');
                $returnEndUtc = $rResolved['end_utc'] !== null ? Date::Parse($rResolved['end_utc'], 'UTC')->Format('Y-m-d H:i:s') : $returnStartUtc;
                $returnPlan = ['mode' => 'termin', 'slot_id' => $returnSlot, 'member_id' => $returnMemberId, 'type_id' => $returnTypeId, 'location_id' => null, 'location_label' => null, 'resourceId' => (int)$returnNeed['resourceId'], 'start_utc' => $returnStartUtc, 'end_utc' => $returnEndUtc];
            }
        }

        // --- 6. Reservierungsbeginn = ABHOLTAG: ab der Übergabe ist das Gerät physisch weg, also blockiert
        //        die Reservierung ALLE Bundle-Geräte schon ab dem Abholtag (nicht erst ab Einsatzbeginn). ---
        $reservBeginDate = $dayStartRaw;
        $reservBeginTime = $beginTime;
        if ($pickupPlan !== null) {
            $pickupDay = Date::Parse($pickupPlan['start_utc'], 'UTC')->ToTimezone($tz)->Format('Y-m-d');
            if (strcmp($pickupDay, $dayStartRaw) < 0) {
                $reservBeginDate = $pickupDay;
                $pbnds = $this->scheduleDayBounds($user, $mainScheduleId, $pickupDay);
                $reservBeginTime = $pbnds['begin'];
            }
        }
        // „Zusammen": der gemeinsame Termin (= Einführungs-Slot) ist zugleich der Übergabetag.
        if ($combined && $pickupPlan === null && $einfPlan !== null && !empty($einfPlan['start_utc'])) {
            $einfDay = Date::Parse($einfPlan['start_utc'], 'UTC')->ToTimezone($tz)->Format('Y-m-d');
            if (strcmp($einfDay, $dayStartRaw) < 0) {
                $reservBeginDate = $einfDay;
                $ebnds = $this->scheduleDayBounds($user, $mainScheduleId, $einfDay);
                $reservBeginTime = $ebnds['begin'];
            }
        }
        $reservBeginUtc = Date::Parse($reservBeginDate . ' ' . $reservBeginTime, $tz);

        // --- 6a. Reservierungs-ENDE = RÜCKGABETAG (SPEC-RUECKGABE): liegt der Rückgabetag NACH dem
        //         Aufnahme-Ende, blockiert die Reservierung bis dahin (Gerät noch beim Ausleihenden).
        //         Spiegel der Beginn-Verlängerung; $mainEndDate/$endTime bleiben die fachliche Nutzungszeit. ---
        $reservEndDate = $mainEndDate;
        $reservEndTime = $endTime;
        $reservEndUtc = $mainEndUtc;
        if ($returnPlan !== null) {
            $returnDay = Date::Parse($returnPlan['start_utc'], 'UTC')->ToTimezone($tz)->Format('Y-m-d');
            // Zeitpunkt statt Kalendertag vergleichen: Beim Ganztags-Layout (Schedule 6) endet die
            // Nutzung bis Freitag am SAMSTAG 00:00 — eine Rückgabe Samstag 15:00 lag am selben Tag
            // wie $mainEndDate und verlängerte bisher nicht; die Geräte waren ab Mitternacht frei
            // (Codex-Review 11/2026). Für Layouts mit Tagesende (z. B. 22:00) ändert sich nichts.
            $returnAt = Date::Parse($returnPlan['start_utc'], 'UTC');
            if (strcmp($returnDay, $mainEndDate) > 0 || $returnAt->GreaterThan($mainEndUtc)) {
                $rbnds = $this->scheduleDayBounds($user, $mainScheduleId, $returnDay);
                $reservEndTime = $rbnds['end'];
                $reservEndDate = $rbnds['endNextDay'] ? Date::Parse($returnDay . ' 00:00:00', $tz)->AddDays(1)->Format('Y-m-d') : $returnDay;
                $reservEndUtc = Date::Parse($reservEndDate . ' ' . $reservEndTime, $tz);
            }
        }

        // --- 6b. Pool-Fallback über die GESAMT-Spanne (Abholtag→Rückgabe-/Einsatzende). Der Resolver in Schritt 1
        //        hat die Geräte nur fürs Aufnahme-Fenster geprüft. Liegt der Abholtag DAVOR, kann ein dort
        //        freies Gerät am Abholtag belegt sein → die native Save-Validierung lehnt es ab, OHNE auf
        //        ein anderes Gerät desselben Typs auszuweichen (Nutzer-Bug: „nächstes Mikro nicht automatisch
        //        angeboten"). Deshalb die Main-Phase jetzt mit dem vollen Fenster erneut auflösen — frischer
        //        Resolver, damit auch zuvor gewählte Einheiten wieder Kandidaten sind. Einführungs-/Abhol-
        //        Termine sind je TYP (nicht je Einheit) und bleiben gültig. ---
        if ($reservBeginUtc->LessThan($mainBeginUtc) || $reservEndUtc->GreaterThan($mainEndUtc)) {
            $fullResolver = $this->buildResolver($user);
            $mainPhaseFull = $fullResolver->ResolvePhase($mainItems, $reservBeginUtc, $reservEndUtc, $altChoices, $user, 'main');
            if (!$mainPhaseFull->satisfiable || empty($mainPhaseFull->AllResourceIds())) {
                $spanHint = ($reservEndDate !== $mainEndDate) ? 'inkl. Rückgabetag ' . $reservEndDate : 'inkl. Abholtag ' . $reservBeginDate;
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Mindestens ein Gerät des Bundles ist im Zeitraum (' . $spanHint . ') nicht mehr verfügbar. Bitte einen anderen Abhol-/Rückgabetermin oder andere Tage wählen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            // Die Zeiten oben stammen vom Schedule des Primärgeräts. Weicht die Neuauflösung auf ein
            // Primärgerät eines ANDEREN Schedules aus, passen sie nicht mehr zu dessen Layout — dann
            // lieber ehrlich ablehnen als in die native „ungültige Endzeit" laufen.
            $fullScheduleId = (int)($mainPhaseFull->scheduleId ?? self::SCHEDULE_BUNDLE);
            if ($fullScheduleId <= 0) {
                $fullScheduleId = self::SCHEDULE_BUNDLE; // gleiche Normalisierung wie $mainScheduleId
            }
            if ($fullScheduleId !== $mainScheduleId) {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Für den gewählten Abhol-/Rückgabetermin müsste ein Gerät aus einem anderen Bereich einspringen. Bitte einen anderen Termin oder andere Tage wählen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            $mainResourceIds = $mainPhaseFull->AllResourceIds();
            $primary = (int)$mainResourceIds[0];
            $additional = array_slice($mainResourceIds, 1);
            $mainPhase = $mainPhaseFull;
            // Geräte-Verknüpfung der (je Typ aufgelösten) Einführungs-/Abhol-Pläne auf die FINAL
            // zugeteilten Einheiten nachziehen — sonst zeigt die lokale Speicherung (persistEinfuehrung/
            // persistHandover) auf eine Einheit, die nach dem Ausweichen nicht mehr in der Reservierung
            // ist. Termin-Details (member/type/slot) sind je Typ und bleiben unverändert.
            if ($einfPlan !== null) {
                $en = $this->firstResourceNeedingEinf($db, $user, $mainResourceIds);
                if ($en !== null) {
                    $einfPlan['resourceId'] = (int)$en['resourceId'];
                }
            } elseif ($this->firstResourceNeedingEinf($db, $user, $mainResourceIds) !== null) {
                // Das Ausweichen hat ein Gerät zugeteilt, das der Nutzer noch nicht kennt (z. B. anderes
                // Modell desselben Typs). Ohne gewählten Einführungstermin nicht ohne Einführung buchen.
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Für den gewählten Abhol-/Rückgabetermin müsste ein Gerät einspringen, für das du noch eine Einführung brauchst. Bitte einen anderen Abhol- oder Rückgabetermin oder andere Tage wählen, oder unten einen Einführungstermin anfragen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
            if ($pickupPlan !== null) {
                $pn = $this->firstResourceNeedingPickup($db, $mainResourceIds);
                if ($pn !== null) {
                    $pickupPlan['resourceId'] = (int)$pn['resourceId'];
                }
            }
            if ($returnPlan !== null) {
                // Die Pool-Neuauflösung kann andere Einheiten zugeteilt haben. Damit wandert nicht nur das
                // Bezugsgerät der Rückgabe-Zeile, sondern womöglich auch die Schnittmenge der Ablageorte —
                // ein eben noch erlaubter Ort kann jetzt unzulässig sein (z. B. wenn ein Videostudio-Gerät
                // nachgerutscht ist). Deshalb hier erneut prüfen statt stillschweigend weiterzubuchen.
                $rcfgFull = $this->bundleReturnConfig($db, $user, $mainResourceIds);
                if ((int)$rcfgFull['memberRid'] > 0) {
                    $returnPlan['resourceId'] = (int)$rcfgFull['memberRid'];
                }
                if (($returnPlan['mode'] ?? 'termin') === 'ablage') {
                    $stillOk = false;
                    foreach ($rcfgFull['locations'] as $o) {
                        if ((int)$o['id'] === (int)$returnPlan['location_id']) {
                            $stillOk = true;
                            break;
                        }
                    }
                    if (!$stillOk) {
                        $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Für die jetzt zugeteilten Geräte ist der gewählte Ablageort nicht zugelassen — bitte Rückgabe neu wählen.'], $afterDays, $afterChosen, $attrValues);
                        return;
                    }
                }
            }
            // Pflicht-Attribute sind je Geräte-Typ stabil (gleicher erster Item-Typ ⇒ gleicher Primary-Typ
            // ⇒ gleiche anwendbaren Attribute) → bereits eingesammelte $facadeAttrs bleiben gültig.
        }

        // --- 7. Maximale Ausleihdauer (kleinste Geräte-max_duration im Bundle) prüfen — über die GESAMT-Spanne
        //        Abholtag→Einsatzende, VOR jeder Terminplaner-Buchung (Native würde es sonst erst beim Save fangen).
        //        Admins sind ausgenommen — wie die native AdminExcludedRule um ResourceMaximumDurationRule. ---
        $maxSec = $user->IsAdmin ? 0 : $this->bundleMaxDurationSeconds($db, $mainResourceIds);
        if ($maxSec > 0) {
            $durSec = $mainEndUtc->Timestamp() - $reservBeginUtc->Timestamp();
            if ($durSec > $maxSec) {
                $maxDaysDisp = (int)floor($maxSec / 86400);
                $spanDays = (int)ceil($durSec / 86400);
                $hint = ($reservBeginDate !== $dayStartRaw) ? ' (zählt ab Abholtag ' . $reservBeginDate . ', da das Gerät ab der Übergabe vergeben ist)' : '';
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Der Buchungszeitraum (~' . $spanDays . ' Tage' . $hint . ') ist länger als für dieses Bundle erlaubt (max. ' . $maxDaysDisp . ' Tage). Bitte kürzer wählen oder einen späteren Abholtermin nehmen.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
        }

        // --- 7b. ZHL-Ausleihdauer-Limit (SPEC-AUSLEIHDAUER-LIMIT §5): Nutzungsdauer (Tage, Nächte-Zählung
        //        dayStart→dayEnd) ≤ kleinstes effektives max_nutzung_tage der Bundle-Geräte. Admins ausgenommen.
        //        Ausnahme-Anfragen für Bundles sind (Iteration 1) nicht automatisiert → Hinweis aufs ZHL-Team.
        //        BEKANNTE GRENZE (Codex SOLLTE-1): der Abhol-/Rückgabe-Puffer wird bei Bundles NICHT separat
        //        limitiert (nur die Nutzungsdauer); die bestehende max_duration-Prüfung deckt die Gesamtspanne
        //        ab, wenn die Geräte ein resources.max_duration gesetzt haben. ---
        if (!$user->IsAdmin) {
            $maxNutzung = $this->bundleMaxNutzungDays($db, $mainResourceIds);
            $usageDays = (int)round((Date::Parse($dayEndRaw . ' 00:00:00', $tz)->Timestamp() - Date::Parse($dayStartRaw . ' 00:00:00', $tz)->Timestamp()) / 86400);
            if ($maxNutzung > 0 && $usageDays > $maxNutzung) {
                $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Die Nutzungsdauer (' . $usageDays . ' Tage) überschreitet das Maximum von ' . $maxNutzung . ' Tagen für dieses Bundle. Bitte kürzer wählen oder für einen Sonderfall das ZHL-Medien-Team kontaktieren.'], $afterDays, $afterChosen, $attrValues);
                return;
            }
        }

        // --- 8. Main-Reservierung SPEICHERN (ab Abholtag). Erst NACH Erfolg werden Terminplaner-Slots gebucht
        //        → schlägt das Speichern fehl (Pflichtfeld, Dauer, Konflikt), wird KEIN Termin gebucht. ---
        $desc = '[ZHL-Bundle: ' . $bundle['name'] . '] ' . count($mainResourceIds) . ' Gerät(e) in einer Reservierung'
            . ($reservBeginDate !== $dayStartRaw ? ' · ab Abholtag ' . $reservBeginDate . ' (Einsatz ab ' . $dayStartRaw . ')' : '')
            . ($reservEndDate !== $mainEndDate ? ' · bis Rückgabetag ' . $reservEndDate . ' reserviert (Nutzung bis ' . $mainEndDate . ')' : '') . '.';
        $mainFacade = new ZhlReservationFacade($user->UserId, $primary, $projectTitle, $desc, $reservBeginDate, $reservBeginTime, $reservEndDate, $reservEndTime, $facadeAttrs, $additional);
        try {
            $factory = new ReservationPresenterFactory();
            $presenter = $factory->Create($mainFacade, $user);
            $series = $presenter->BuildReservation();
            $presenter->HandleReservation($series);
        } catch (Exception $ex) {
            Log::Error('ZHL-Bundle Buchung fehlgeschlagen: %s', $ex);
            $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, ['Unerwarteter Fehler beim Buchen der Aufnahme. Bitte erneut versuchen.'], $afterDays, $afterChosen, $attrValues);
            return;
        }
        if (!$mainFacade->WasSaved()) {
            $errors = $this->friendlyErrors($mainFacade->GetErrors());
            if (empty($errors)) {
                $errors = ['Die Aufnahme-Buchung konnte nicht angelegt werden.'];
            }
            $this->bindForm($user, $bundle, $dayStartRaw, $projectTitle, $altChoices, $errors, $afterDays, $afterChosen, $attrValues);
            return;
        }
        $mainRef = (string)$mainFacade->ReferenceNumber();

        // --- 9. NACH erfolgreichem Save: Terminplaner-Slots buchen (Einführung, dann Abholung). Scheitert hier
        //        etwas (Slot zwischenzeitlich weg), bleibt die Reservierung bestehen → klarer Hinweis. ---
        $pickupInfo = '';
        $postWarnings = [];
        $handoverPersisted = false;

        // --- 9a. Rückgabe-Slot (SPEC-RUECKGABE) ZUERST buchen, damit die Terminplaner-Buchungs-ID in die
        //         (gemeinsame) return-Zeile der persistHandover-Aufrufe einfließt. Scheitert die Buchung,
        //         bleibt $returnSlotData null → die return-Zeile fällt sauber auf das Nutzungsende zurück. ---
        // Für die Terminplaner-Notizen: die konkret reservierten Geräte und der Rückgabe-Hinweis.
        // Damit steht im Kalender des Ausleihenden dasselbe wie im Team-Kalender.
        $slotDeviceNames = $this->resourceNamesFor($mainResourceIds);
        // Link zur Buchungsakte: zeigt der Terminplaner nur der zuständigen Person (ZhlSlotTitle).
        $slotOwnerLink = ZhlSlotTitle::OwnerLink((string)Configuration::Instance()->GetScriptUrl(), (string)$mainRef);
        $slotReturnHint = 'ohne gesonderten Termin bis zum Ausleihende';
        if ($returnPlan !== null) {
            $rLabel = Date::Parse($returnPlan['start_utc'], 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i');
            $slotReturnHint = ($returnPlan['mode'] ?? 'termin') === 'ablage'
                ? 'Ablage am ' . $rLabel . ' Uhr (' . (string)$returnPlan['location_label'] . ')'
                : 'Termin am ' . $rLabel . ' Uhr';
        }

        $returnSlotData = null;
        if ($returnPlan !== null && ($returnPlan['mode'] ?? 'termin') === 'ablage') {
            // Selbst-Ablage: kein Terminplaner-Termin. Die Zeit wandert trotzdem in die return-Zeile,
            // damit Reservierung, Mahnwesen und Rückgabe-Check denselben Zeitpunkt sehen wie der Nutzer.
            $returnSlotData = $returnPlan;
        } elseif ($returnPlan !== null) {
            $rb = $this->tpRequest('POST', '/api/book_slot.php', [], [
                'member_id' => $returnPlan['member_id'],
                'type_id' => $returnPlan['type_id'],
                'slot_id' => $returnPlan['slot_id'],
                'name' => trim($user->FirstName . ' ' . $user->LastName),
                'email' => $user->Email,
                'note' => $this->slotNote('ZHL Rückgabe (Bundle)', $projectTitle, $slotDeviceNames, $mainEndUtc, '', $tz),
                'title' => ZhlSlotTitle::Build('Rückgabe', $slotDeviceNames),
                'owner_link' => $slotOwnerLink,
            ]);
            if (!$rb || ($rb['status'] ?? '') !== 'ok') {
                $postWarnings[] = 'Die Aufnahme ist gebucht, aber der Rückgabetermin konnte nicht final reserviert werden — bitte beim ZHL-Team melden.';
            } else {
                $returnSlotData = $returnPlan;
                $returnSlotData['booking_id'] = isset($rb['booking_id']) ? (string)$rb['booking_id'] : null;
            }
        }
        if ($einfPlan !== null) {
            $book = $this->tpRequest('POST', '/api/book_slot.php', [], [
                'member_id' => $einfPlan['member_id'],
                'type_id' => $einfPlan['type_id'],
                'slot_id' => $einfPlan['slot_id'],
                'name' => trim($user->FirstName . ' ' . $user->LastName),
                'email' => $user->Email,
                'note' => $this->slotNote('ZHL Einführung (Bundle)', $projectTitle, $slotDeviceNames, $mainEndUtc, $slotReturnHint, $tz),
                'title' => ZhlSlotTitle::Build($combined ? 'Einführung und Abholung' : 'Einführung', $slotDeviceNames),
                'owner_link' => $slotOwnerLink,
            ]);
            if (!$book || ($book['status'] ?? '') !== 'ok') {
                $postWarnings[] = 'Die Aufnahme ist gebucht, aber der Einführungstermin konnte nicht final reserviert werden — bitte beim ZHL-Team melden.';
            } else {
                // Nachbereitung darf die bereits gebuchte Reservierung + den Slot nie kippen → try/catch.
                // Termin zuerst lokal speichern, dann Zertifikats-Bestätigung anstoßen.
                try {
                    $einfBookingId = isset($book['booking_id']) ? (string)$book['booking_id'] : null;
                    // Task A: NICHT nur das erste Gerät bestätigen — der EINE gebuchte Einführungs-Termin
                    // deckt ALLE einführungspflichtigen Geräte-Typen des Bundles ab. Pro distinktem
                    // Zertifikatstyp eine eigene einf-Zeile (Detailseite je Gerät) + cert_confirmation.
                    // $einfPlan['resourceId'] (auf die final reservierte Einheit nachgezogen, Schritt 6b)
                    // bleibt das Repräsentativ-Gerät für die „Zusammen"-Übergabe weiter unten.
                    // Ziele frisch gegen die FINAL reservierten Einheiten auflösen (nach Pool-Fallback 6b).
                    // Codex-Fix: KEIN Rückfall auf $einfPlan['resourceId'], falls leer — sonst entstünden
                    // einf-/Cert-Artefakte für eine Einheit, die nach dem Ausweichen evtl. gar nicht mehr
                    // reserviert oder bereits zertifiziert ist. Leer ⇒ nichts hinterlegen (Termin steht).
                    $einfTargets = $this->allResourcesNeedingEinf($db, $user, $mainResourceIds);
                    // Codex-Fix: pro Ziel eigenes try/catch — ein Fehler bei EINEM Gerät darf die
                    // Bestätigung der übrigen Geräte-Typen nicht verhindern (Task-A-Zweck).
                    foreach ($einfTargets as $et) {
                        $etRid = (int)$et['resourceId'];
                        try {
                            $this->persistEinfuehrung($db, $mainRef, $etRid, (int)$einfPlan['member_id'], $einfBookingId, $einfPlan['start_utc'], $einfPlan['end_utc']);
                            $this->createCertConfirmation($db, (int)$user->UserId, $etRid);
                        } catch (Throwable $te) {
                            Log::Error('ZHL-Bundle Einführung-Ziel fehlgeschlagen (ref=%s, res=%s): %s', $mainRef, $etRid, $te);
                            $postWarnings[] = 'Die Aufnahme ist gebucht, aber die Einführungs-Bestätigung für ein Gerät (#' . $etRid . ') konnte nicht hinterlegt werden — bitte beim ZHL-Team melden.';
                        }
                    }
                    // „Zusammen": der gebuchte Einführungstermin ist zugleich der Übergabetermin →
                    // Übergabe-Zeilen (pickup + return) aus dem Einführungs-Slot ableiten, geschlüsselt
                    // auf das Übergabe-Repräsentativ-Gerät (wie der normale Pickup). KEIN separater Abhol-Slot.
                    if ($combined) {
                        $loanEndUtc = $mainEndUtc->ToTimezone('UTC')->Format('Y-m-d H:i:s');
                        $combToken = bin2hex(random_bytes(16));
                        // Auf das Einführungs-Gerät schlüsseln: dessen resourceId wird im Pool-Fallback (6b)
                        // auf die final reservierte Einheit nachgezogen ($pickupNeed wäre dort veraltet).
                        $combResId = (int)$einfPlan['resourceId'];
                        $combOk = $this->persistHandover($db, $combToken, (int)$user->UserId, $combResId, $einfBookingId, (int)$einfPlan['member_id'], $einfPlan['start_utc'], $einfPlan['end_utc'], $loanEndUtc, $returnSlotData);
                        if ($combOk) {
                            $handoverPersisted = true;
                            $this->backfillHandoverReference($db, $combToken, $mainRef);
                        } else {
                            Log::Error('ZHL-Bundle Zusammen: Übergabe-Zeilen (aus Einführung) nicht gespeichert (token=%s, res=%s)', $combToken, $combResId);
                            $postWarnings[] = 'Der gemeinsame Termin ist gebucht, aber die Übergabe konnte intern nicht hinterlegt werden — bitte beim ZHL-Team melden.';
                        }
                    }
                } catch (Throwable $e) {
                    Log::Error('ZHL-Bundle Einführung-Nachbereitung fehlgeschlagen (ref=%s, res=%s): %s', $mainRef, (int)$einfPlan['resourceId'], $e);
                    $postWarnings[] = 'Die Aufnahme ist gebucht, der Einführungstermin reserviert — die Nachbereitung (Bestätigung/Hinterlegung) konnte aber nicht abgeschlossen werden. Bitte beim ZHL-Team melden.';
                }
            }
        }
        if ($pickupPlan !== null) {
            $pb2 = $this->tpRequest('POST', '/api/book_slot.php', [], [
                'member_id' => $pickupPlan['member_id'],
                'type_id' => $pickupPlan['type_id'],
                'slot_id' => $pickupPlan['slot_id'],
                'name' => trim($user->FirstName . ' ' . $user->LastName),
                'email' => $user->Email,
                'note' => $this->slotNote('ZHL Abholung (Bundle)', $projectTitle, $slotDeviceNames, $mainEndUtc, $slotReturnHint, $tz),
                'title' => ZhlSlotTitle::Build('Abholung', $slotDeviceNames),
                'owner_link' => $slotOwnerLink,
            ]);
            if (!$pb2 || ($pb2['status'] ?? '') !== 'ok') {
                $postWarnings[] = 'Die Aufnahme ist gebucht, aber der Abholtermin konnte nicht final reserviert werden — bitte beim ZHL-Team melden.';
            } else {
                $pickupStartUtc = Date::Parse($pickupPlan['start_utc'], 'UTC')->Format('Y-m-d H:i:s');
                $pickupEndUtc = $pickupPlan['end_utc'] !== null ? Date::Parse($pickupPlan['end_utc'], 'UTC')->Format('Y-m-d H:i:s') : $pickupStartUtc;
                $loanEndUtc = $mainEndUtc->ToTimezone('UTC')->Format('Y-m-d H:i:s');
                $handoverToken = bin2hex(random_bytes(16));
                $bookingId = isset($pb2['booking_id']) ? (string)$pb2['booking_id'] : null;
                $persisted = $this->persistHandover($db, $handoverToken, (int)$user->UserId, $pickupPlan['resourceId'], $bookingId, $pickupPlan['member_id'], $pickupStartUtc, $pickupEndUtc, $loanEndUtc, $returnSlotData);
                if ($persisted) {
                    $handoverPersisted = true;
                    $this->backfillHandoverReference($db, $handoverToken, $mainRef);
                    $pickupInfo = 'Abholung gebucht (#' . (string)($bookingId ?? '') . ')';
                } else {
                    $postWarnings[] = 'Abholtermin gebucht, aber intern nicht hinterlegt — bitte beim ZHL-Team melden.';
                }
            }
        }

        // --- 9b. Return-only (SPEC-RUECKGABE): Gerät mit persönlicher Rückgabe, aber OHNE persönliche
        //         Abholung/gemeinsamen Termin → die return-Zeile wurde oben noch nicht geschrieben.
        //         Eigener Token, kein Pickup-Row (pickupStart=null). Best effort, kippt die Buchung nie. ---
        if ($returnSlotData !== null && !$handoverPersisted) {
            try {
                $loanEndUtc = $mainEndUtc->ToTimezone('UTC')->Format('Y-m-d H:i:s');
                $retToken = bin2hex(random_bytes(16));
                $retOk = $this->persistHandover($db, $retToken, (int)$user->UserId, (int)$returnPlan['resourceId'], null, 0, null, null, $loanEndUtc, $returnSlotData);
                if ($retOk) {
                    $this->backfillHandoverReference($db, $retToken, $mainRef);
                } else {
                    $postWarnings[] = 'Der Rückgabetermin ist gebucht, konnte aber intern nicht hinterlegt werden — bitte beim ZHL-Team melden.';
                }
            } catch (Throwable $e) {
                Log::Error('ZHL-Bundle Rückgabe-only persist fehlgeschlagen (ref=%s): %s', $mainRef, $e);
            }
        }

        // --- 10. After-Phase: ZWEITE native Reservierung (explizit NICHT-atomar). ---
        $afterRef = '';
        $afterWarning = '';
        if ($afterChosen && $afterPhase !== null) {
            $afterIds = $afterPhase->AllResourceIds();
            $afterPrimary = (int)$afterIds[0];
            $afterAdditional = array_slice($afterIds, 1);
            $afterDesc = '[ZHL-Bundle: ' . $bundle['name'] . '] Schnitt-/VR-PC · Folge-Buchung zu ' . $mainRef;
            $afterFacade = new ZhlReservationFacade($user->UserId, $afterPrimary, $projectTitle . ' (Schnitt)', $afterDesc, $afterBeginDate, $afterBeginTime, $afterEndDate, $afterEndTime, [], $afterAdditional);
            try {
                $factory2 = new ReservationPresenterFactory();
                $presenter2 = $factory2->Create($afterFacade, $user);
                $series2 = $presenter2->BuildReservation();
                $presenter2->HandleReservation($series2);
            } catch (Exception $ex) {
                Log::Error('ZHL-Bundle After-Phase fehlgeschlagen: %s', $ex);
            }
            if ($afterFacade->WasSaved()) {
                $afterRef = (string)$afterFacade->ReferenceNumber();
            } else {
                $afterWarning = 'Aufnahme gebucht — Schnitt-/VR-PC bitte separat nachbuchen (die Folge-Buchung konnte nicht angelegt werden).';
            }
        }

        $allWarnings = array_merge($postWarnings, ($afterWarning !== '' ? [$afterWarning] : []));

        zhl_audit_log(array_merge(zhl_audit_actor($user), [
            'action' => 'booking.create.bundle',
            'entity_type' => 'bundle',
            'entity_id' => (string)($bundle['id'] ?? ''),
            'reference_number' => $mainRef,
            'detail' => [
                'bundle' => (string)($bundle['name'] ?? ''),
                'afterRef' => $afterRef,
                'pickup' => $pickupPlan !== null,
                'einf' => $einfPlan !== null,
                'warnings' => $allWarnings,
            ],
        ]));

        // D2: Begleit-Mail mit Info-Material zu den gebuchten Medien (main + after), try/catch.
        $this->sendMediaInfoMail($db, $user, $mainRef, $afterRef);

        $this->redirectSuccess($mainRef, $afterRef, implode(' · ', $allWarnings), $pickupInfo);
    }

    /**
     * D2: Begleit-Mail mit Info-Material zu den gebuchten Medien an den Ausleihenden. Deckt Main- und
     * (falls vorhanden) After-Reservierung ab. Nur wenn mind. ein gebuchter Geräte-Typ einen Info-Link
     * hat. Kapselt alles in try/catch — die Buchung darf nie kippen.
     */
    private function sendMediaInfoMail($db, UserSession $user, string $mainRef, string $afterRef): void
    {
        try {
            if (trim((string)$user->Email) === '') {
                return;
            }
            $infos = ZhlTypeInfo::ForReferenceForEmail($db, $mainRef);
            if (trim($afterRef) !== '') {
                $infos = array_merge($infos, ZhlTypeInfo::ForReferenceForEmail($db, $afterRef));
            }
            if (empty(ZhlTypeInfo::DedupByType($infos))) {
                return; // weder Info-Link noch Zugangshinweis → keine Begleit-Mail
            }
            $name = trim($user->FirstName . ' ' . $user->LastName);
            $intro = 'vielen Dank für deine Bundle-Buchung! Hier sind die passenden Anleitungen und Zugangsinfos zu deinen Medien.';
            // Wie bei der Einzelbuchung: die KONKRET reservierten Einheiten benennen. Der Geräte-Typ
            // allein („5× VR-Brille") sagt nicht, ob es Quest 3 oder Pico werden.
            $devices = ZhlBookingDevices::NamesFor($db, $mainRef);
            if ($devices) {
                $intro .= "\n\nFür dich reserviert: " . implode(', ', $devices)
                    . '. Bitte genau diese Geräte abholen — der Name steht auf dem Gerät.';
            }
            if (trim($afterRef) !== '') {
                $afterDevices = ZhlBookingDevices::NamesFor($db, $afterRef);
                if ($afterDevices) {
                    $intro .= "\n\nFür den Schnitt danach: " . implode(', ', $afterDevices) . '.';
                }
            }
            $to = [new EmailAddress($user->Email, $name !== '' ? $name : $user->Email)];
            $lang = !empty($user->LanguageCode) ? $user->LanguageCode : null;
            ServiceLocator::GetEmailService()->Send(new ZhlMediaInfoEmail($to, $mainRef, $name, $intro, $infos, $lang));
        } catch (Throwable $e) {
            Log::Error('ZHL-D2: Bundle-Info-Mail nach Buchung fehlgeschlagen (ref=%s): %s', $mainRef, $e);
        }
    }

    /**
     * Hängt den C1-Hinweis an die Fehlerliste an, dass die Einführung bereits gebucht wurde — für
     * JEDEN Early-Return, der NACH dem erfolgreichen Einführungs-book_slot greift. So erfährt der
     * Nutzer in jedem Fehlerpfad, dass der Terminplaner-Slot bereits liegt.
     * @param string[] $errors
     * @return string[]
     */
    private function appendEinfWarning(array $errors, bool $einfBooked): array
    {
        if ($einfBooked) {
            $errors[] = 'Hinweis: Dein Einführungstermin wurde bereits gebucht — bitte beim ZHL-Team melden, falls die Buchung nicht zustande kommt.';
        }
        return $errors;
    }

    private function redirectSuccess(string $mainRef, string $afterRef, string $afterWarning, string $pickupInfo): void
    {
        $q = 'booked=' . urlencode($mainRef);
        if ($afterRef !== '') {
            $q .= '&after=' . urlencode($afterRef);
        }
        if ($afterWarning !== '') {
            $q .= '&warn=' . urlencode($afterWarning);
        }
        if ($pickupInfo !== '') {
            $q .= '&pickup=' . urlencode($pickupInfo);
        }
        // Post-Redirect-Get über die Page-Redirect-Mechanik.
        $this->page->RedirectToSuccess($q);
    }

    // --- Rendern ---

    private function bindForm(UserSession $user, array $bundle, string $aroundYmd, string $projectTitle, array $altChoices, array $errors, int $afterDays, bool $afterChosen, array $attrValues = []): void
    {
        $db = ServiceLocator::GetDatabase();
        $tz = $user->Timezone;

        // $mainItems bleibt UNGEFILTERT für die Anzeige (B-remove zeigt alle Positionen mit Häkchen);
        // der Kalender bewertet aber nur die aktuell BEHALTENEN Positionen (keep-gefilterte Kopie).
        // Task C: Pool-bewusster Kalender über ALLE behaltenen Pflichtpositionen (nicht nur das Leitgerät).
        // applyKeepFilter setzt $this->removedIds; das wird unten beim Anzeige-keep-Flag genutzt.
        $mainItems = $this->itemsForPhase($bundle, 'main');
        $calItems = $this->applyKeepFilter($mainItems);

        // Anker-Gerät für Schedule/Layout, Maximaldauer und Pflicht-Attribute. Bewusst aus DERSELBEN
        // Quelle wie der Kalender (bundleRequirements, ebenfalls ohne $altChoices wie in
        // monthGridForBundle) statt aus einer eigenen Item-Schleife. Zwei Gründe:
        //   1. Die frühere leitResourceId() übersprang jedes Item mit alt_group. Bundle 6 („Podcast
        //      aufnehmen") besteht seit Migration 024 nur noch aus der auto-Gruppe Shure/Yeti plus einer
        //      optionalen Position → Anker 0 → gar kein Kalender → „kein buchbares Gerät hinterlegt",
        //      obwohl beide Mikrofone da sind.
        //   2. bundleRequirements() filtert die Kandidaten bereits über allowedResourceIds() auf
        //      buchbar + nicht HIDDEN. Der Anker kann also nicht mehr von einer Ressource stammen,
        //      die dieser Nutzer überhaupt nicht buchen darf.
        [$calRequirements, $calCandidateIds] = $this->bundleRequirements($db, $user, $calItems);
        $leitId = $this->calendarAnchorId($calRequirements);
        $cal = $leitId > 0 ? $this->monthGridForBundle($user, $db, $calItems, $leitId, $aroundYmd) : null;

        // Pflicht-Reservierungs-Attribute (z. B. Haftpflichtversicherung) — wie Einzelbuchung.
        $attributes = [];
        foreach ($this->applicableReservationAttributes($leitId, (bool)$user->IsAdmin) as $a) {
            $attributes[] = [
                'id' => (int)$a->Id(),
                'label' => (string)$a->Label(),
                'type' => (int)$a->Type(),
                'required' => (bool)$a->Required(),
                'options' => $a->PossibleValueList(),
                'value' => array_key_exists((int)$a->Id(), $attrValues) ? (string)$attrValues[(int)$a->Id()] : '',
            ];
        }

        // Maximale Ausleihdauer (Anzeige): kleinste max_duration ÜBER ALLE Pflicht-Kandidaten, in Tagen.
        // 0 = keine Begrenzung. Gilt ab dem Abholtag (Hinweis im Template).
        // Vorher zählte nur das Anker-Gerät. Der POST prüft in Schritt 7 aber gegen
        // bundleMaxDurationSeconds($mainResourceIds), also gegen ALLE aufgelösten Geräte — das Formular
        // konnte damit mehr Tage versprechen, als der Save danach zulässt. Jetzt zeigt die Anzeige die
        // konservative (kleinste) Grenze, unabhängig davon, welche Alternative der Resolver später nimmt.
        // Annahme dabei: max_duration ist innerhalb eines Geräte-Typs einheitlich. Wäre eine einzelne
        // Einheit strenger als ihre Geschwister, zeigte das Formular diese strengere Grenze, obwohl der
        // Resolver womöglich eine großzügigere Einheit zuteilt — dann ist die Datenlage zu korrigieren.
        $maxSec = $this->bundleMaxDurationSeconds($db, $calCandidateIds);
        $maxDays = $maxSec > 0 ? (int)floor($maxSec / 86400) : 0;

        // Alternativ-Gruppen (alt_group → [{label, models}]) für Radios (choice) bzw. Checkboxen (multi).
        $altGroups = $this->buildAltGroups($db, $user, $mainItems, $altChoices);

        // Packliste (quantity 0) + reguläre Items für die Anzeige.
        $display = [];
        $packlist = [];
        // auto-Gruppen tauchen NICHT bei den Radios auf (buildAltGroups blendet sie aus, der Resolver
        // wählt selbst). Ohne Sonderbehandlung fielen sie damit aus der Packliste komplett heraus —
        // bei Bundle 6 wäre das Mikrofon, also das einzige zwingend gebuchte Gerät, unsichtbar gewesen
        // und nur der optionale Schnitt-PC hätte dort gestanden. Deshalb je auto-Gruppe EINE
        // zusammengefasste, nicht abwählbare Zeile an der Position ihrer ersten Option.
        [$displayAutoGroups] = $this->altGroupMeta($mainItems);
        $autoShown = [];
        foreach ($mainItems as $it) {
            if ((int)$it['quantity'] <= 0) {
                $packlist[] = ['label' => (string)$it['type_label'], 'meta' => (string)($it['meta'] ?? '')];
                continue;
            }
            if (isset($it['alt_group']) && $it['alt_group'] !== '') {
                $g = (string)$it['alt_group'];
                if (empty($displayAutoGroups[$g])) {
                    continue; // choice/multi → separat als Radios bzw. Checkboxen.
                }
                if (isset($autoShown[$g])) {
                    continue; // Gruppe steht schon in der Liste.
                }
                $autoShown[$g] = true;
                $alternativen = [];
                foreach ($mainItems as $o) {
                    if ((string)($o['alt_group'] ?? '') === $g && (int)$o['quantity'] > 0
                        && (string)$o['type_label'] !== (string)$it['type_label']) {
                        $alternativen[] = (string)$o['type_label'];
                    }
                }
                $hinweis = empty($alternativen)
                    ? ''
                    : 'automatisch zugeteilt — sonst ' . implode(' bzw. ', $alternativen);
                $eigenerMeta = (string)($it['meta'] ?? '');
                $display[] = [
                    'id' => (int)$it['id'],
                    'label' => (string)$it['type_label'],
                    'model' => (string)($it['model_label'] ?? ''),
                    'quantity' => (int)$it['quantity'],
                    'qtyMin' => null,
                    'qtyMax' => null,
                    'required' => ((int)$it['required']) === 1,
                    'meta' => trim($eigenerMeta . ($eigenerMeta !== '' && $hinweis !== '' ? ' · ' : '') . $hinweis),
                    'keep' => true,
                    // applyKeepFilter() lässt Alt-Gruppen-Items ohnehin nie weg — also gar kein
                    // Häkchen rendern statt eines wirkungslosen.
                    'fixed' => true,
                ];
                continue;
            }
            $display[] = [
                'id' => (int)$it['id'],
                'label' => (string)$it['type_label'],
                // Modellfilter sichtbar machen — sonst steht „3× Funkmikrofon" da und der Nutzer
                // weiß nicht, dass ausdrücklich DJI Mics gemeint sind.
                'model' => (string)($it['model_label'] ?? ''),
                'quantity' => (int)$it['quantity'],
                'qtyMin' => $it['qty_min'],
                'qtyMax' => $it['qty_max'],
                'required' => ((int)$it['required']) === 1,
                'meta' => (string)($it['meta'] ?? ''),
                // B-remove: abwählbare Position; bei Fehler-Re-Render die Auswahl des Nutzers behalten.
                'keep' => !in_array((int)$it['id'], $this->removedIds, true),
                'fixed' => false,
            ];
        }

        $hasAfter = $this->bundleHasAfter($bundle);

        // Übergabe/Einführung werden NICHT mehr server-seitig gegen ein Default-Datum gerendert (das zeigte
        // fälschlich „kein Termin"). Stattdessen lädt das JS die Termine per AJAX zum GEWÄHLTEN Aufnahme-Start
        // (zhl-bundle-book.php?ajax=slots). Hier nur leichte Aktiv-Flags (kein Terminplaner-Call beim Laden).
        $pickupRid = $this->firstTypeResourceNeeding($db, $user, $mainItems, 'pickup', $altChoices);
        $einfRid = $this->firstTypeResourceNeeding($db, $user, $mainItems, 'einf', $altChoices);
        // Rückgabe-Modell des Bundles (Termin und/oder Selbst-Ablage). Nicht mehr nur „ein Gerät mit
        // persönlicher Pflicht-Rückgabe": jede Position, die überhaupt zurückgegeben wird, zählt.
        $returnCfgView = $this->bundleReturnConfig($db, $user, $this->bundleCandidateIdsForItems($db, $mainItems, $altChoices));
        $pickupActive = $pickupRid > 0;
        $pickupMandatory = false;
        if ($pickupActive) {
            $pu = $this->lookupUebergabe($db, $pickupRid);
            $pickupMandatory = $this->pickupApplies($pu) && !$user->IsAdmin;
        }
        // Rückgabe: aktiv, sobald irgendeine Position zurückgegeben werden muss. „Pflicht-Termin" nur,
        // wenn es keinen Ablage-Weg gibt — sonst entscheidet der Nutzer, und beides ist gültig.
        $returnActive = (bool)$returnCfgView['applies'];
        $returnMandatory = $returnActive && count($returnCfgView['modes']) === 1 && $returnCfgView['modes'][0] === 'termin';
        // Admin-Gruppe (Nutzer-Vorgabe 2026-07-15): keine Einführung nötig, unabhängig vom Zertifikatsstatus.
        $einfCertified = $einfRid > 0 && ($user->IsAdmin || $this->userIsCertified($db, $user->UserId, $einfRid));
        $einfActive = $einfRid > 0 && !$einfCertified;

        // Per-Load-Nonce (Doppel-Submit-Schutz).
        $nonce = $this->issueNonce();

        $this->page->BindBundle([
            'bundleId' => (int)$bundle['id'],
            'bundleName' => (string)$bundle['name'],
            'bundleUseCase' => (string)($bundle['use_case'] ?? ''),
            'bundleHint' => (string)($bundle['hint'] ?? ''),
            'projectTitle' => $projectTitle,
            'cal' => $cal,
            'leitId' => $leitId,
            'displayItems' => $display,
            'altGroups' => $altGroups,
            'altChoices' => $altChoices,
            'packlist' => $packlist,
            'hasAfter' => $hasAfter,
            'afterChosen' => $afterChosen,
            'afterDays' => $afterDays,
            'pickupActive' => $pickupActive,
            'pickupMandatory' => $pickupMandatory,
            'returnActive' => $returnActive,
            'returnMandatory' => $returnMandatory,
            'einfActive' => $einfActive,
            'einfCertified' => $einfCertified,
            // „Zusammen oder getrennt": nur sinnvoll, wenn Einführung UND Abholung anstehen. Default „zusammen".
            'combineEligible' => ($pickupActive && $einfActive),
            'handoverMode' => ($this->post('handover_mode') === 'getrennt') ? 'getrennt' : 'zusammen',
            'selStart' => $this->postedStart,
            'selEnd' => $this->postedEnd,
            'selPickupSlot' => $this->postedPickupSlot,
            'selEinfSlot' => $this->postedEinfSlot,
            'selReturnSlot' => $this->postedReturnSlot,
            'attributes' => $attributes,
            'maxDays' => $maxDays,
            'formNonce' => $nonce,
            'errors' => $errors,
        ]);
    }

    // --- Bundle/Item-Laden ---

    /**
     * Bundle samt Positionen laden.
     *
     * `protected`, damit [[ZhlMehrfachBookPresenter]] („mehrere Geräte desselben Typs") die
     * Positionen aus der Nutzereingabe SYNTHETISIEREN kann, statt die komplette Termin-, Übergabe-
     * und Reservierungslogik dieser Klasse zu kopieren. Die Struktur des Rückgabewerts ist damit
     * Teil des Vertrags: id, name, use_case, hint, items[].
     */
    /**
     * Prüft, ob das Bundle aus genau EINER buchbaren Position ohne Alternativen und ohne
     * Folge-Phase besteht — dann ist es fachlich „n Geräte eines Typs" und gehört auf Weg 2.
     *
     * Ignoriert `active` bewusst: ein abgeschaltetes Bundle soll ebenfalls sauber umleiten statt
     * auf dem Dashboard zu landen. Unterklassen (synthetische Bundles) sind ausgenommen.
     *
     * @return array{type_label:string,quantity:int}|null
     */
    private function singlePositionBundle($db, int $bid): ?array
    {
        if ($bid <= 0 || static::class !== self::class) {
            return null;
        }
        $cmd = new AdHocCommand(
            'SELECT type_label, model_label, quantity, qty_min, qty_max, required, alt_group, phase, specific_resource_id '
            . 'FROM zhl_bundle_item WHERE bundle_id = @b ORDER BY sort_order, id'
        );
        $cmd->AddParameter(new Parameter('@b', $bid));
        $reader = $db->Query($cmd);
        $bookable = [];
        while ($r = $reader->GetRow()) {
            if ((int)$r['quantity'] > 0) {
                $bookable[] = $r;
            }
        }
        $reader->Free();
        if (count($bookable) !== 1) {
            return null;
        }
        $it = $bookable[0];
        if (!empty($it['alt_group']) || (string)($it['phase'] ?? 'main') !== 'main' || !empty($it['specific_resource_id'])) {
            return null;
        }
        // NUR bei Menge ≥ 2. Ein Bundle über EIN Gerät (z. B. „Drohnenaufnahme") ist kein
        // Mengenfall — es trägt Einführungs-Level und Hinweistext, die auf Weg 2 verloren gingen.
        $qty = (int)$it['quantity'];
        if ($qty < 2) {
            return null;
        }
        // Trägt die Position einen Modellfilter oder einen Mengenbereich, ginge diese Bedeutung
        // bei der Umleitung verloren (Weg 2 bekommt nur Typ + feste Menge). Dann bleibt das
        // Bundle-Formular zuständig.
        if (!empty($it['model_label']) || $it['qty_min'] !== null || $it['qty_max'] !== null) {
            return null;
        }
        return ['type_label' => (string)$it['type_label'], 'quantity' => $qty];
    }

    protected function loadBundle($db, int $bid): ?array
    {
        if ($bid <= 0) {
            return null;
        }
        $cmd = new AdHocCommand('SELECT id, name, use_case, hint, active FROM zhl_bundle WHERE id = @id AND active = 1 LIMIT 1');
        $cmd->AddParameter(new Parameter('@id', $bid));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        if (!$row) {
            return null;
        }
        $bundle = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'use_case' => (string)($row['use_case'] ?? ''),
            'hint' => (string)($row['hint'] ?? ''),
            'items' => [],
        ];
        $ic = new AdHocCommand('SELECT id, type_label, model_label, quantity, qty_min, qty_max, required, alt_group, alt_mode, phase, meta, specific_resource_id FROM zhl_bundle_item WHERE bundle_id = @b ORDER BY sort_order, id');
        $ic->AddParameter(new Parameter('@b', $bid));
        $ir = $db->Query($ic);
        while ($r = $ir->GetRow()) {
            // Menge: fest wie bisher — es sei denn, die Position hat einen Bereich (qty_min/qty_max).
            // Dann darf der Nutzer sie im Formular wählen; `quantity` bleibt die Vorbelegung.
            $qtyMin = $r['qty_min'] !== null ? max(0, (int)$r['qty_min']) : null;
            $qtyMax = $r['qty_max'] !== null ? max(0, (int)$r['qty_max']) : null;
            $qty = (int)$r['quantity'];
            if ($qtyMin !== null && $qtyMax !== null && $qtyMax >= $qtyMin) {
                $wish = $_REQUEST['item_qty'][(int)$r['id']] ?? null;
                if ($wish !== null && !is_array($wish) && is_numeric($wish)) {
                    $qty = (int)$wish;
                }
                // IMMER klemmen — auch ohne Request-Wert. Sonst würde eine im Editor falsch
                // gepflegte Vorbelegung (quantity außerhalb von min..max) ungeprüft gebucht.
                $qty = max($qtyMin, min($qtyMax, $qty));
            }
            $bundle['items'][] = [
                'id' => (int)$r['id'],
                'type_label' => (string)$r['type_label'],
                'model_label' => $r['model_label'] !== null && $r['model_label'] !== '' ? (string)$r['model_label'] : '',
                'quantity' => $qty,
                'qty_min' => $qtyMin,
                'qty_max' => $qtyMax,
                'required' => (int)$r['required'],
                'alt_group' => $r['alt_group'] !== null && $r['alt_group'] !== '' ? (string)$r['alt_group'] : null,
                'alt_mode' => (string)($r['alt_mode'] ?? 'choice'),
                'phase' => (string)($r['phase'] ?? 'main'),
                'meta' => $r['meta'] !== null && $r['meta'] !== '' ? (string)$r['meta'] : null,
                'specific_resource_id' => $r['specific_resource_id'] !== null ? (int)$r['specific_resource_id'] : null,
            ];
        }
        $ir->Free();
        return $bundle;
    }

    /**
     * B-remove: abgewählte (Nicht-Alternativ-)Positionen aus der Main-Item-Liste entfernen. Liest
     * keep_ui/keep_item aus dem Request (GET-AJAX ODER POST). Setzt $this->removedIds für den Re-Render.
     * Entfernt NUR qty>0-Items ohne alt_group; Alternativ-Gruppen (Radio) und Packlist (qty 0) bleiben.
     * @param array[] $mainItems
     * @return array[]
     */
    private function applyKeepFilter(array $mainItems): array
    {
        if (empty($_REQUEST['keep_ui'])) {
            return $mainItems;
        }
        $keep = is_array($_REQUEST['keep_item'] ?? null) ? array_map('intval', $_REQUEST['keep_item']) : [];
        $keepSet = array_flip($keep);
        $this->removedIds = [];
        $filtered = [];
        foreach ($mainItems as $it) {
            $removable = ((int)$it['quantity'] > 0) && empty($it['alt_group']);
            if ($removable && !isset($keepSet[(int)$it['id']])) {
                $this->removedIds[] = (int)$it['id'];
                continue;
            }
            $filtered[] = $it;
        }
        return $filtered;
    }

    private function itemsForPhase(array $bundle, string $phase): array
    {
        $out = [];
        foreach ($bundle['items'] as $it) {
            if ((string)($it['phase'] ?? 'main') === $phase) {
                $out[] = $it;
            }
        }
        return $out;
    }

    private function bundleHasAfter(array $bundle): bool
    {
        foreach ($bundle['items'] as $it) {
            if ((string)($it['phase'] ?? 'main') === 'after' && (int)$it['quantity'] > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * alt_group => Wahl aus dem POST (nur Gruppen des Bundles).
     * choice/auto → String (ein type_label); multi → Array von type_labels (Mehrfachauswahl).
     */
    private function collectAltChoices(array $bundle): array
    {
        $groups = []; // group => mode ('multi' gewinnt, sobald ein Mitglied multi ist)
        foreach ($bundle['items'] as $it) {
            if (isset($it['alt_group']) && $it['alt_group'] !== '') {
                $g = (string)$it['alt_group'];
                $mode = (string)($it['alt_mode'] ?? 'choice');
                if (!isset($groups[$g]) || $mode === 'multi') {
                    $groups[$g] = $mode;
                }
            }
        }
        $out = [];
        foreach ($groups as $g => $mode) {
            // $_REQUEST: POST beim verbindlichen Buchen, GET beim AJAX-Slot-Filter (E1) — gleiche Wahl.
            $raw = $_REQUEST['alt_' . $g] ?? null;
            if ($mode === 'multi') {
                $arr = is_array($raw)
                    ? array_values(array_filter(array_map(fn($x) => trim((string)$x), $raw), fn($x) => $x !== ''))
                    : [];
                if (!empty($arr)) {
                    $out[$g] = $arr;
                }
            } else {
                $v = (is_string($raw)) ? trim($raw) : '';
                if ($v !== '') {
                    $out[$g] = $v;
                }
            }
        }
        return $out;
    }

    // --- Resolver / Verfügbarkeit ---

    protected function buildResolver(UserSession $user): ZhlBundleResolver
    {
        $resourceService = new ResourceService(
            new ResourceRepository(),
            new SchedulePermissionService(PluginManager::Instance()->LoadPermission()),
            new AttributeService(new AttributeRepository()),
            new UserRepository(),
            new AccessoryRepository()
        );
        return new ZhlBundleResolver($resourceService, new ResourceAvailability(new ReservationViewRepository()));
    }

    /**
     * D/E: Frühester Tag (Y-m-d) ab $fromDate, an dem die After-Phase (Schnitt-/VR-PC) für $afterDays
     * Kalendertage durchgängig auflösbar ist. Vorwärts-Scan über $horizonDays, erster Treffer gewinnt;
     * null = im Horizont kein freier Zeitraum. Nur Fehlerpfad (nicht hot) → einfacher Tages-Scan ok.
     */
    private function earliestAfterWindow(UserSession $user, array $afterItems, string $fromDate, int $afterDays, array $altChoices, $tz, int $horizonDays = 45): ?string
    {
        $resolver = $this->buildResolver($user);
        for ($i = 0; $i <= $horizonDays; $i++) {
            $startYmd = Date::Parse($fromDate . ' 00:00:00', $tz)->AddDays($i)->Format('Y-m-d');
            $begin = Date::Parse($startYmd . ' 00:00:00', $tz);
            $end = Date::Parse($startYmd . ' 00:00:00', $tz)->AddDays($afterDays);
            $phase = $resolver->ResolvePhase($afterItems, $begin, $end, $altChoices, $user, 'after');
            if ($phase->satisfiable && count($phase->AllResourceIds()) > 0) {
                return $startYmd;
            }
        }
        return null;
    }

    /**
     * Anker-Gerät für Schedule/Layout, Maximaldauer und Pflicht-Attribute — abgeleitet aus den
     * Pflicht-Anforderungen von bundleRequirements() (deren Kandidaten schon auf buchbar + nicht
     * HIDDEN gefiltert sind).
     *
     * Reihenfolge-Präferenz: zuerst eine Anforderung OHNE Alternativen (genau ein Options-Set) —
     * damit bleibt das Verhalten für alle bestehenden Bundles exakt wie vorher. Erst wenn es keine
     * solche Position gibt, zählt auch eine Alternativgruppe; dort gewinnt die vorderste Option, bei
     * auto-Gruppen also die per sort_order bevorzugte (Bundle 6: Shure vor Yeti).
     *
     * Bewusst KEIN Rückfall auf optionale Positionen: bundleRequirements() ignoriert `required = 0`,
     * eine rein optionale Anforderungsliste wäre also leer — und allRequirementsFreeInWindow() liefert
     * für eine leere Liste `true`. Der Kalender wäre dann durchgehend grün, ohne irgendetwas geprüft zu
     * haben, und der POST würde später an leeren $mainResourceIds scheitern. 0 = kein Kalender, und die
     * Meldung „kein buchbares Gerät hinterlegt" im Template trifft dann auch wirklich zu.
     *
     * @param array[] $requirements aus bundleRequirements(): [ [ ['ids'=>int[],'qty'=>int], … ], … ]
     */
    private function calendarAnchorId(array $requirements): int
    {
        foreach ([true, false] as $singleOptionOnly) {
            foreach ($requirements as $optionSets) {
                if ($singleOptionOnly && count($optionSets) !== 1) {
                    continue; // Alternativgruppe — erst im zweiten Durchgang.
                }
                foreach ($optionSets as $set) {
                    foreach ($set['ids'] as $rid) {
                        if ((int)$rid > 0) {
                            return (int)$rid;
                        }
                    }
                }
            }
        }
        return 0;
    }

    /**
     * Erstes slot-basiertes Gerät der Main-Phase (z. B. Videostudio, zhl_uebergabe.booking_mode='slot').
     * Solche Geräte werden stundenweise (2h-Slots) gebucht und passen nicht in den Tages-Bundle-Flow
     * → der Nutzer wird in die Einzelbuchung dieses Geräts geführt. booking_mode wird zur Laufzeit aus
     * der Live-DB gelesen → selbstkorrigierend, falls die Bundle-Komposition sich ändert. 0 = keins.
     */
    private function firstSlotResource($db, array $bundle): int
    {
        foreach ($this->itemsForPhase($bundle, 'main') as $it) {
            if ((int)$it['quantity'] <= 0) {
                continue; // Packlisten-/Info-Position, keine buchbare Ressource.
            }
            $rids = $this->itemResourceIds($db, $it);
            foreach ($rids as $rid) {
                if ($this->lookupUebergabe($db, (int)$rid)['booking_mode'] === 'slot') {
                    return (int)$rid;
                }
            }
        }
        return 0;
    }

    /** Ressourcen-IDs eines Geräte-Typs (für Leitgerät/Alternativ-Modelle). */
    /**
     * Kandidaten einer Position: specific_resource_id → genau dieses Gerät; sonst alle Geräte des
     * Typs, bei gesetztem model_label nur dieses Modell — dieselbe Auswahl wie
     * ZhlBundleResolver::candidateResourceIds(). Vorher sahen Kalender, Terminfilter, Vorlauf und
     * Einführung bei Modellpositionen den GANZEN Typ: freie Geräte eines anderen Modells ließen einen
     * Tag grün erscheinen, den die Buchung dann ablehnte (Codex-Review 11/2026).
     * @return int[]
     */
    private function itemResourceIds($db, array $it): array
    {
        if (isset($it['specific_resource_id']) && $it['specific_resource_id'] !== null) {
            return [(int)$it['specific_resource_id']];
        }
        $ids = $this->resourceIdsOfType($db, (string)$it['type_label']);
        $model = trim((string)($it['model_label'] ?? ''));
        if ($model === '') {
            return $ids;
        }
        $modelMap = ZhlBundleResolver::ModelMap();
        return array_values(array_filter($ids, static fn ($r) => ($modelMap[(int)$r] ?? null) === $model));
    }

    private function resourceIdsOfType($db, string $typeLabel): array
    {
        $cmd = new AdHocCommand(
            'SELECT v.entity_id AS rid FROM custom_attribute_values v ' .
            'JOIN custom_attributes a ON a.custom_attribute_id = v.custom_attribute_id ' .
            'WHERE a.display_label = @l AND a.attribute_category = @c AND v.attribute_value = @t ORDER BY v.entity_id'
        );
        $cmd->AddParameter(new Parameter('@l', 'Geräte-Typ'));
        $cmd->AddParameter(new Parameter('@c', CustomAttributeCategory::RESOURCE));
        $cmd->AddParameter(new Parameter('@t', $typeLabel));
        $reader = $db->Query($cmd);
        $ids = [];
        while ($r = $reader->GetRow()) {
            $ids[] = (int)$r['rid'];
        }
        $reader->Free();
        return $ids;
    }

    /** Alternativ-Gruppen für die Radios: alt_group => {options:[{type, models[]}]}. */
    private function buildAltGroups($db, UserSession $user, array $mainItems, array $altChoices = []): array
    {
        // Auto-Prioritäts-Gruppen GRUPPENWEIT bestimmen (eine Gruppe ist auto, sobald ein Mitglied
        // alt_mode='auto' hat) und komplett aus der Nutzer-Auswahl ausblenden — der Resolver wählt
        // automatisch die erste freie Option nach Priorität (Codex-Fix: nicht nur einzelne auto-Items).
        $autoGroups = [];
        foreach ($mainItems as $it) {
            $g = (isset($it['alt_group']) && $it['alt_group'] !== '') ? (string)$it['alt_group'] : null;
            if ($g !== null && ($it['alt_mode'] ?? 'choice') === 'auto') {
                $autoGroups[$g] = true;
            }
        }
        $groups = [];
        foreach ($mainItems as $it) {
            if (!isset($it['alt_group']) || $it['alt_group'] === '') {
                continue;
            }
            if (!empty($autoGroups[(string)$it['alt_group']])) {
                continue;
            }
            $g = (string)$it['alt_group'];
            if (!isset($groups[$g])) {
                $groups[$g] = ['group' => $g, 'mode' => 'choice', 'required' => false, 'options' => []];
            }
            if (($it['alt_mode'] ?? 'choice') === 'multi') {
                $groups[$g]['mode'] = 'multi';
            }
            if ((int)$it['required'] === 1) {
                $groups[$g]['required'] = true;
            }
            $models = [];
            foreach ($this->resourceIdsOfType($db, (string)$it['type_label']) as $rid) {
                $models[] = $this->resourceName($db, $rid);
            }
            $groups[$g]['options'][] = [
                'type' => (string)$it['type_label'],
                'models' => array_values(array_filter($models)),
            ];
        }
        // Checked-Zustand vorberechnen (Template bleibt logikfrei): multi = Array-Mitgliedschaft,
        // choice = String-Gleichheit; ohne bisherige Wahl ist die erste Option vorausgewählt.
        foreach ($groups as $g => &$grp) {
            $sel = $altChoices[$g] ?? null;
            $first = true;
            foreach ($grp['options'] as &$opt) {
                if ($grp['mode'] === 'multi') {
                    $opt['checked'] = is_array($sel) ? in_array($opt['type'], $sel, true) : ($sel === null && $first);
                } else {
                    $opt['checked'] = (is_string($sel) && $sel !== '') ? ($sel === $opt['type']) : ($sel === null && $first);
                }
                $first = false;
            }
            unset($opt);
        }
        unset($grp);
        return array_values($groups);
    }

    private function resourceName($db, int $rid): string
    {
        $cmd = new AdHocCommand('SELECT name FROM resources WHERE resource_id = @r LIMIT 1');
        $cmd->AddParameter(new Parameter('@r', $rid));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        return $row ? (string)$row['name'] : '';
    }

    private function maxResourcesPerReservation($db, int $scheduleId): int
    {
        // max_resources_per_reservation ist eine SCHEDULE-Eigenschaft (0 = unlimitiert), nicht auf resources.
        $cmd = new AdHocCommand('SELECT max_resources_per_reservation AS m FROM schedules WHERE schedule_id = @s LIMIT 1');
        $cmd->AddParameter(new Parameter('@s', $scheduleId));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        return $row && $row['m'] !== null ? (int)$row['m'] : 0;
    }

    /**
     * Kleinste max_duration (Sekunden) über die aufgelösten Bundle-Geräte (0 = unlimitiert).
     * Spiegelt die native ResourceMaximumDurationRule: das Gerät mit der kürzesten Maximaldauer
     * begrenzt das ganze Bundle (eine Reservierung = ein Zeitraum für alle Geräte).
     */
    private function bundleMaxDurationSeconds($db, array $resourceIds): int
    {
        $ids = array_values(array_filter(array_map('intval', $resourceIds), fn($i) => $i > 0));
        if (empty($ids)) {
            return 0;
        }
        $in = implode(',', $ids);
        $cmd = new AdHocCommand('SELECT MIN(max_duration) AS m FROM resources WHERE resource_id IN (' . $in . ') AND max_duration IS NOT NULL AND max_duration > 0');
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        return $row && $row['m'] !== null ? (int)$row['m'] : 0;
    }

    /**
     * Kleinste effektive max. Nutzungsdauer (Tage) über die Bundle-Geräte: Gerät-Override
     * (zhl_uebergabe.max_nutzung_tage) sonst globaler Default (zhl_settings). 0 = keine Geräte.
     */
    /**
     * Vorlauffrist des Bundles = STRENGSTE Frist aller Kandidaten-Geräte, schon um die ZHL-Toleranz
     * entspannt ({@see ZhlVorlauf}). Ein Bundle ist erst buchbar, wenn ALLE seine Geräte die Frist
     * erfüllen — deshalb das Maximum. Admins haben keine Frist (AdminExcludedRule).
     *
     * Bis 09/2026 kannte der Bundle-Flow die Frist gar nicht: Der Kalender begann bei „heute" und der
     * native Save lehnte danach ab.
     *
     * @param int[] $resourceIds Kandidaten (aus bundleRequirements)
     */
    private function bundleNoticeSeconds(UserSession $user, $db, array $resourceIds): int
    {
        if ($user->IsAdmin) {
            return 0;
        }
        $ids = array_values(array_unique(array_map('intval', $resourceIds)));
        $ids = array_values(array_filter($ids, fn ($i) => $i > 0));
        if (empty($ids)) {
            return 0;
        }
        // IDs stammen aus der eigenen Kandidaten-Auflösung, nicht aus dem Request → Inline-Liste sicher
        // (gleiches Muster wie ZhlAvailabilityService::GetMinNoticeMap).
        $cmd = new AdHocCommand(
            'SELECT resource_id, min_notice_time_add FROM resources '
            . 'WHERE min_notice_time_add IS NOT NULL AND min_notice_time_add > 0 '
            . 'AND resource_id IN (' . implode(',', $ids) . ')'
        );
        $reader = $db->Query($cmd);
        $max = 0;
        while ($row = $reader->GetRow()) {
            $max = max($max, ZhlVorlauf::EffektiverVorlauf((int)$row['resource_id'], (int)$row['min_notice_time_add']));
        }
        $reader->Free();
        return $max;
    }

    /**
     * Frühester buchbarer Tag des Bundles — tagesgenau: eine Tagesbuchung startet am Tagesanfang,
     * die Frist endet aber mitten am Tag, also ist dieser Tag noch NICHT buchbar. Spiegelt
     * ZhlBookPresenter::earliestBookableYmd().
     *
     * @return string|null 'Y-m-d', oder null ohne Frist
     */
    private function bundleEarliestYmd(UserSession $user, $db, int $leitId, int $noticeSec): ?string
    {
        if ($noticeSec <= 0) {
            return null;
        }
        $tz = $user->Timezone;
        $threshold = Date::Now()->ApplyDifference(TimeInterval::Parse($noticeSec)->Interval());
        $ymd = $threshold->ToTimezone($tz)->Format('Y-m-d');
        $bounds = $this->scheduleDayBounds($user, $this->resourceScheduleId($db, $leitId), $ymd);
        if (Date::Parse($ymd . ' ' . $bounds['begin'], $tz)->LessThan($threshold)) {
            $ymd = Date::Parse($ymd . ' 00:00:00', $tz)->AddDays(1)->Format('Y-m-d');
        }
        return $ymd;
    }

    /**
     * Untergrenze für Abhol-/Einführungstermine dieses Bundles: der früheste buchbare Tag.
     * Eigene Auflösung (Anforderungen → Kandidaten → strengste Frist → Anker-Schedule), damit die
     * VM-Bauer sie ohne zusätzliche Parameter kennen.
     */
    private function bundleTerminFloorYmd($db, UserSession $user, array $mainItems, array $altChoices = []): ?string
    {
        if ($user->IsAdmin) {
            return null;
        }
        [$requirements, $candidateIds] = $this->bundleRequirements($db, $user, $mainItems, $altChoices);
        $leitId = $this->calendarAnchorId($requirements);
        if ($leitId <= 0) {
            return null;
        }
        return $this->bundleEarliestYmd($user, $db, $leitId, $this->bundleNoticeSeconds($user, $db, $candidateIds));
    }

    /** Liegt der Slot vor dem frühesten buchbaren Tag? null = keine Schranke. */
    private function slotVorFrist(string $startUtc, ?string $earliestDayYmd, $tz): bool
    {
        if ($earliestDayYmd === null) {
            return false;
        }
        return Date::Parse($startUtc, 'UTC')->ToTimezone($tz)->Format('Y-m-d') < $earliestDayYmd;
    }

    private function bundleMaxNutzungDays($db, array $resourceIds): int
    {
        $ids = array_values(array_filter(array_map('intval', $resourceIds), fn($i) => $i > 0));
        if (empty($ids)) {
            return 0;
        }
        $global = max(1, ZhlSettings::GetInt('ausleih_max_nutzung_tage', 14));
        $in = implode(',', $ids);
        $cmd = new AdHocCommand(
            'SELECT r.resource_id, u.max_nutzung_tage FROM resources r ' .
            'LEFT JOIN zhl_uebergabe u ON u.resource_id = r.resource_id ' .
            'WHERE r.resource_id IN (' . $in . ')'
        );
        $reader = $db->Query($cmd);
        $min = 0;
        while ($row = $reader->GetRow()) {
            $eff = ($row['max_nutzung_tage'] !== null && (int)$row['max_nutzung_tage'] > 0) ? (int)$row['max_nutzung_tage'] : $global;
            $min = ($min === 0) ? $eff : min($min, $eff);
        }
        $reader->Free();
        return $min;
    }

    /**
     * Pflicht-Reservierungs-Attribute, die für das (Primär-)Gerät gelten — gleiche Skip-Logik wie
     * AttributeService::Validate (Required + Unique/Secondary-Filter + AdminOnly). Identisch zur
     * Einzelbuchung (ZhlBookPresenter), damit z. B. „Haftpflichtversicherung" auch im Bundle erscheint
     * und die native Save-Validierung erfüllt wird.
     * @return CustomAttribute[]
     */
    private function applicableReservationAttributes(int $resourceId, bool $isAdmin): array
    {
        $svc = new AttributeService(new AttributeRepository());
        $ids = [$resourceId];
        $out = [];
        foreach ($svc->GetByCategory(CustomAttributeCategory::RESERVATION) as $a) {
            if (!$a->Required()) {
                continue;
            }
            if (($a->UniquePerEntity() && count(array_intersect($ids, $a->EntityIds())) == 0) ||
                ($a->HasSecondaryEntities() && count(array_intersect($ids, $a->SecondaryEntityIds())) == 0)) {
                continue;
            }
            if ($a->AdminOnly() && !$isAdmin) {
                continue;
            }
            $out[] = $a;
        }
        return $out;
    }

    // --- Übergabe/Einführung (gegen die aufgelösten Main-Geräte) ---

    /** Erstes aufgelöstes Gerät, das eine Einführung braucht und für das der User NICHT zertifiziert ist. */
    private function firstResourceNeedingEinf($db, UserSession $user, array $resourceIds): ?array
    {
        foreach ($resourceIds as $rid) {
            $ueb = $this->lookupUebergabe($db, (int)$rid);
            // Admin-Gruppe (Nutzer-Vorgabe 2026-07-15): keine Einführung nötig, unabhängig vom Zertifikatsstatus.
            if ($ueb['einfuehrung'] === 'notwendig' && !$user->IsAdmin && !$this->userIsCertified($db, $user->UserId, (int)$rid)) {
                return ['resourceId' => (int)$rid] + $ueb;
            }
        }
        return null;
    }

    /**
     * Task A — ALLE aufgelösten Geräte, die eine Einführung brauchen (notwendig + User nicht
     * zertifiziert), reduziert auf je EIN Repräsentativ-Gerät pro abgedecktem Zertifikatstyp.
     *
     * Modellentscheidung (Codex-/SPEC-konform, SPEC-BUNDLE-BOOKING §Codex-Entscheidungen Z.113
     * „Einführung/Zertifikat für ALLE Items prüfen, nicht nur das Primärgerät"):
     *   - Es gibt GENAU EINEN gemeinsamen Einführungs-TERMIN für das ganze Bundle (alle
     *     einführungspflichtigen Geräte teilen sich den Terminplaner-Typ „Einführung in Medien",
     *     member 2 — der Einweiser führt in EINER Session in alle Geräte ein). Mehrere
     *     Terminplaner-Slots wären eine Zumutung für den Studierenden und fachlich unnötig.
     *   - ABER: pro DISTINKTEM Zertifikatstyp braucht es eine eigene zhl_cert_confirmation und eine
     *     eigene einf-Zeile in zhl_booking_handover. Bisheriger Bug: nur das ERSTE Gerät bekam beides,
     *     ein zweiter einführungspflichtiger Geräte-Typ (z. B. Pocket 6K + Gimbal → zwei cert_types)
     *     blieb unbestätigt.
     *   - Geräte OHNE konfigurierten Zertifikatstyp (kein zhl_cert_type_resource-Eintrag) bekommen
     *     dennoch je Gerät eine einf-Zeile (Schlüssel = resource_id), damit die Detailseite den
     *     Termin je Gerät zeigt; createCertConfirmation ist dort ein No-op (kein Typ gefunden).
     *
     * @return array[] Liste von ['resourceId'=>int] + ueb-Feldern, dedupliziert auf je ein Gerät
     *                 pro Zertifikatstyp (Geräte ohne Typ einzeln).
     */
    private function allResourcesNeedingEinf($db, UserSession $user, array $resourceIds): array
    {
        $out = [];
        $seenCertTypes = [];   // cert_type_id => true (pro Typ nur EIN Repräsentativ-Gerät)
        foreach ($resourceIds as $rid) {
            $rid = (int)$rid;
            $ueb = $this->lookupUebergabe($db, $rid);
            if ($ueb['einfuehrung'] !== 'notwendig' || $this->userIsCertified($db, $user->UserId, $rid)) {
                continue;
            }
            $ctid = $this->certTypeIdForResource($db, $rid);
            if ($ctid > 0) {
                if (isset($seenCertTypes[$ctid])) {
                    continue; // dieser Zertifikatstyp ist bereits durch ein anderes Gerät abgedeckt
                }
                $seenCertTypes[$ctid] = true;
            }
            $out[] = ['resourceId' => $rid] + $ueb;
        }
        return $out;
    }

    /**
     * Task A — Zertifikatstyp-ID, die dieses Gerät abdeckt (oder 0). Spiegelt die Auswahl in
     * createCertConfirmation, damit die Deduplizierung exakt zum dort angelegten Datensatz passt.
     */
    private function certTypeIdForResource($db, int $rid): int
    {
        $cmd = new AdHocCommand('SELECT t.id FROM zhl_cert_type_resource ctr JOIN zhl_cert_type t ON t.id = ctr.cert_type_id WHERE ctr.resource_id = @r AND t.active = 1 ORDER BY t.id LIMIT 1');
        $cmd->AddParameter(new Parameter('@r', $rid));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        return $row ? (int)$row['id'] : 0;
    }

    /** Erstes aufgelöstes Gerät, das abgeholt werden muss (abholen/abholen_persoenlich). */
    private function firstResourceNeedingPickup($db, array $resourceIds): ?array
    {
        foreach ($resourceIds as $rid) {
            $ueb = $this->lookupUebergabe($db, (int)$rid);
            if ($this->pickupApplies($ueb)) {
                return ['resourceId' => (int)$rid] + $ueb;
            }
        }
        return null;
    }

    /** Pickup-VM für die Anzeige (Proxy über die Typ-Geräte des Bundles). */
    private function buildPickupVm($db, UserSession $user, array $mainItems, string $aroundYmd, string $loanEndYmd, $tz, array $altChoices = []): ?array
    {
        $rid = $this->firstTypeResourceNeeding($db, $user, $mainItems, 'pickup', $altChoices);
        if ($rid <= 0) {
            return null;
        }
        $ueb = $this->lookupUebergabe($db, $rid);
        $loanStartUtc = $this->terminCeilingUtc($aroundYmd, $tz);
        $f = $this->fetchHandoverSlots($this->handoverTypeLabels(), $ueb['tp_member_id'], $loanStartUtc, $tz, $this->bundleTerminFloorYmd($db, $user, $mainItems, $altChoices));
        // Task B: Abhol-Slots, deren Abholtag die Bundle-Geräte nicht durchgehend bis Nutzungsende frei
        // lässt, gar nicht erst anbieten (Reservierung beginnt am Abholtag → der native Save würde sie sonst
        // ablehnen). Filtert gegen die aufgelösten Pflicht-Ressourcen über [Abholtag … Nutzungsende].
        // E1: $altChoices schränkt choice-Gruppen auf die gewählte Option ein (konsistent mit dem Resolver).
        $slots = $this->filterSlotsByBundleAvailability($db, $user, $mainItems, $f['slots'], $loanEndYmd, $tz, $altChoices);
        $mandatory = !$user->IsAdmin;
        return [
            'mandatory' => $mandatory,
            'days' => $this->groupPickupByDay($slots, $tz),
            'typeId' => $f['typeId'],
            'memberId' => $f['memberId'],
            'earliestLabel' => $f['earliestLabel'],
            'blocked' => ($mandatory && empty($slots)),
        ];
    }

    /**
     * Rückgabe-VM (SPEC-RUECKGABE) für die Anzeige (Proxy über die Typ-Geräte des Bundles). Slots ab
     * Floor = max(Endtag-Anfang, Start-Anker). $endYmd = gewählter Aufnahme-Endtag (für Multi-Day-Floor).
     */
    private function buildReturnVm($db, UserSession $user, array $mainItems, string $startYmd, string $endYmd, $tz, array $altChoices = []): ?array
    {
        $cfg = $this->bundleReturnConfig($db, $user, $this->bundleCandidateIdsForItems($db, $mainItems, $altChoices));
        if (!$cfg['applies']) {
            return null;
        }
        $ueb = $this->lookupUebergabe($db, (int)$cfg['memberRid']);
        $floorUtc = $this->returnFloorUtc($startYmd, '09:00', $endYmd, $tz);
        $f = $this->fetchReturnSlots($this->handoverTypeLabels(), $ueb['tp_member_id'], $floorUtc, $tz);
        // „mandatory" = ohne Termin geht nichts. Das gilt nur, wenn es keinen Ablage-Weg gibt.
        $nurTermin = (count($cfg['modes']) === 1 && $cfg['modes'][0] === 'termin');
        return [
            'applies' => true,
            'modes' => $cfg['modes'],
            'locations' => $cfg['locations'],
            'mandatory' => $nurTermin,
            'days' => $this->groupPickupByDay($f['slots'], $tz),
            'typeId' => $f['typeId'],
            'memberId' => $f['memberId'],
            'earliestLabel' => $f['earliestLabel'],
            'floorYmd' => Date::Parse($floorUtc, 'UTC')->ToTimezone($tz)->Format('Y-m-d'),
            'blocked' => ($nurTermin && empty($f['slots'])),
        ];
    }

    private function buildEinfVm($db, UserSession $user, array $mainItems, string $aroundYmd, string $loanEndYmd, $tz, string $mode = 'zusammen', array $altChoices = []): ?array
    {
        $rid = $this->einfResourceForPeriod($db, $user, $mainItems, $aroundYmd, $loanEndYmd, $tz, $altChoices);
        if ($rid <= 0) {
            return null;
        }
        // Admin-Gruppe (Nutzer-Vorgabe 2026-07-15): keine Einführung nötig, unabhängig vom Zertifikatsstatus.
        if ($user->IsAdmin || $this->userIsCertified($db, $user->UserId, $rid)) {
            return ['certified' => true, 'slots' => [], 'blocked' => false];
        }
        $ueb = $this->lookupUebergabe($db, $rid);
        $loanStartUtc = $this->terminCeilingUtc($aroundYmd, $tz);
        $f = $this->fetchEinfuehrungSlots($ueb['einfuehrung_typ'], $ueb['tp_member_id'], $loanStartUtc, $tz, $this->bundleTerminFloorYmd($db, $user, $mainItems, $altChoices));
        // Codex-Fix (Task B): Einführungs-Slots NUR im „zusammen"-Modus gegen das Geräte-Fenster filtern.
        // Dann ist der Einführungs-Slot zugleich der Übergabetag → die Reservierung beginnt an diesem Tag,
        // also muss das Gerät ab da bis Nutzungsende frei sein. Im „getrennt"-Modus ist die Einführung ein
        // Personentermin ohne Gerätebindung (Reservierung erst ab separatem Abholtag) → NICHT filtern.
        $combinedEligible = ($mode === 'zusammen') && $this->firstTypeResourceNeeding($db, $user, $mainItems, 'pickup', $altChoices) > 0;
        $slots = $combinedEligible
            ? $this->filterSlotsByBundleAvailability($db, $user, $mainItems, $f['slots'], $loanEndYmd, $tz, $altChoices)
            : $f['slots'];
        return [
            'certified' => false,
            'slots' => $slots,
            'days' => $this->groupPickupByDay($slots, $tz),
            'typeId' => $f['typeId'],
            'memberId' => $f['memberId'],
            'earliestLabel' => $f['earliestLabel'],
            'blocked' => empty($slots),
            // Task A: Wie viele einführungspflichtige Geräte-Typen deckt dieser EINE Termin ab?
            // (>1 → Hinweis im Picker, dass ein gemeinsamer Termin alle Geräte abdeckt.)
            'coveredDevices' => $this->einfCoveredDeviceLabels($db, $user, $mainItems),
        ];
    }

    /**
     * Gerät, dessen Einführungspflicht für [$start..$end] TATSÄCHLICH gilt.
     *
     * firstTypeResourceNeeding() prüft typbasiert und schließt auto-Alternativgruppen bewusst nie ein
     * (altGroupItemExcluded) — es findet dort also immer die vorderste Option. Bundle 6: Shure hat
     * einfuehrung='notwendig', der nachrangige Yeti nur 'moeglich'. An einem Tag, an dem das Shure belegt
     * ist und der Resolver in Wahrheit das Yeti zuteilt, hätte der Nutzer trotzdem eine zwingende
     * Shure-Einführung vorgesetzt bekommen — und ohne freien Termin wäre der Submit gesperrt gewesen,
     * obwohl die Buchung zulässig ist. Der POST prüft in Schritt 4 längst gegen die AUFGELÖSTEN Geräte
     * (firstResourceNeedingEinf($mainResourceIds)); hier wird der Render-/AJAX-Pfad daran angeglichen.
     *
     * Bewusst ohne Admin-/Zertifikats-Gate: buildEinfVm() braucht den $rid auch für Admins, um die
     * Kurzfassung („keine Einführung nötig") aufzulösen. Schlägt die Auflösung fehl (Zeitraum nicht
     * erfüllbar), bleibt die typbasierte Schätzung als Rückfall — lieber einen Termin zu viel anbieten
     * als einen nötigen zu verschweigen.
     *
     * @param array[] $mainItems keep-gefilterte Main-Items
     * @return int Ressourcen-ID mit einfuehrung='notwendig', sonst 0
     */
    private function einfResourceForPeriod($db, UserSession $user, array $mainItems, string $start, string $end, $tz, array $altChoices): int
    {
        try {
            $begin = Date::Parse($start . ' 00:00:00', $tz);
            $stop = Date::Parse($end . ' 00:00:00', $tz)->AddDays(1);
            $phase = $this->buildResolver($user)->ResolvePhase($mainItems, $begin, $stop, $altChoices, $user, 'main');
            if ($phase->satisfiable) {
                // 0 = aufgelöst, aber kein einführungspflichtiges Gerät dabei.
                return $this->pickEinfRid($db, $user, $phase->AllResourceIds());
            }
        } catch (Exception $e) {
            Log::Error('ZHL-Bundle Einführung: Auflösung für %s..%s fehlgeschlagen (%s) — typbasierter Rückfall', $start, $end, $e->getMessage());
        }
        return $this->firstTypeResourceNeeding($db, $user, $mainItems, 'einf', $altChoices);
    }

    /** Braucht das Gerät überhaupt eine Rückgabe-Angabe? (Räume und 'nicht_noetig' nicht.) */
    private function returnStepApplies(array $ueb): bool
    {
        if (($ueb['rueckgabe'] ?? 'abgeben') === 'nicht_noetig') {
            return false;
        }
        return ($ueb['abholung'] ?? 'abholen') !== 'nicht_noetig';
    }

    /** Darf das Gerät selbst abgelegt werden? Bei Pflicht-Übergabe nicht. */
    private function ablageErlaubt(array $ueb): bool
    {
        return ($ueb['rueckgabe'] ?? 'abgeben') !== 'abgeben_persoenlich';
    }

    /** Erlaubte Ablageorte eines Geräts (Migration 038). Leer = keine Ablage. */
    private function lookupAblageorte($db, int $rid): array
    {
        $out = [];
        try {
            $cmd = new AdHocCommand(
                'SELECT l.id, l.slug, l.label, l.note FROM zhl_uebergabe_ablageort a '
                . 'JOIN zhl_return_location l ON l.id = a.location_id '
                . 'WHERE a.resource_id = @r AND l.active = 1 ORDER BY l.id'
            );
            $cmd->AddParameter(new Parameter('@r', $rid));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $out[] = [
                    'id' => (int)$row['id'],
                    'slug' => (string)$row['slug'],
                    'label' => (string)$row['label'],
                    'note' => $row['note'] !== null ? (string)$row['note'] : '',
                ];
            }
            $reader->Free();
        } catch (Exception $e) {
            Log::Error('ZHL-Bundle Rückgabe: Ablageorte für res=%s nicht lesbar: %s', $rid, $e);
        }
        return $out;
    }

    /**
     * Rückgabe-Modell des Bundles über eine Geräte-Liste.
     *
     * Ein Bundle wird als GANZES zurückgegeben, also:
     *  - Rückgabe-Angabe nötig, sobald IRGENDEIN Gerät sie braucht,
     *  - Selbst-Ablage nur, wenn KEIN Gerät eine persönliche Übergabe verlangt,
     *  - Ablageorte = SCHNITTMENGE der erlaubten Orte aller rückgabepflichtigen Geräte. Enthält das
     *    Bundle ein Videostudio-Gerät (Stativ, Objektiv …), bleibt nur das Videostudio übrig.
     *
     * Für die Anzeige kommen KANDIDATEN je Typ herein, beim Speichern die tatsächlich zugeteilten
     * Einheiten. Die Anzeige ist damit die konservativere Sicht (Schnittmenge über mehr Geräte) und
     * kann nichts versprechen, was der POST danach ablehnt.
     *
     * @param int[] $resourceIds
     * @return array{applies:bool, modes:string[], locations:array[], memberRid:int}
     */
    private function bundleReturnConfig($db, UserSession $user, array $resourceIds): array
    {
        $applies = false;
        $persoenlichNoetig = false;
        $memberRid = 0;
        $schnitt = null;
        foreach (array_values(array_unique(array_map('intval', $resourceIds))) as $rid) {
            if ($rid <= 0) {
                continue;
            }
            $ueb = $this->lookupUebergabe($db, $rid);
            if (!$this->returnStepApplies($ueb)) {
                continue;
            }
            $applies = true;
            if ($memberRid === 0) {
                $memberRid = $rid;
            }
            if (!$this->ablageErlaubt($ueb)) {
                $persoenlichNoetig = true;
                continue;
            }
            $orte = $this->lookupAblageorte($db, $rid);
            if ($schnitt === null) {
                $schnitt = $orte;
            } else {
                $ids = array_column($orte, 'id');
                $schnitt = array_values(array_filter($schnitt, fn ($o) => in_array($o['id'], $ids, true)));
            }
        }
        // Admins brauchen keine Übergabe (Nutzer-Vorgabe 2026-07-15).
        if ($user->IsAdmin) {
            return ['applies' => false, 'modes' => [], 'locations' => [], 'memberRid' => 0];
        }
        $modes = [];
        $orte = ($persoenlichNoetig || $schnitt === null) ? [] : $schnitt;
        if ($applies) {
            $modes[] = 'termin';
            if (!empty($orte)) {
                $modes[] = 'ablage';
            }
        }
        return ['applies' => $applies, 'modes' => $modes, 'locations' => $orte, 'memberRid' => $memberRid];
    }

    /**
     * Kandidaten-Geräte aller behaltenen Positionen — gleiche Iteration wie firstTypeResourceNeeding
     * (inkl. optionaler Positionen, ohne nicht gewählte Alt-Optionen).
     * @return int[]
     */
    private function bundleCandidateIdsForItems($db, array $mainItems, array $altChoices = []): array
    {
        [$autoGroups, $groupOptions] = $this->altGroupMeta($mainItems);
        $ids = [];
        foreach ($mainItems as $it) {
            if ((int)$it['quantity'] <= 0) {
                continue;
            }
            if ($this->altGroupItemExcluded($it, $autoGroups, $groupOptions, $altChoices)) {
                continue;
            }
            foreach ($this->itemResourceIds($db, $it) as $rid) {
                $ids[] = (int)$rid;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Erstes Typ-Gerät eines Main-Items, das Abholung ('pickup')/Einführung ('einf')/Rückgabe ('return')
     * braucht. $altChoices berücksichtigen (E1) — sonst könnte eine NICHT gewählte Alt-Gruppen-Option
     * (z. B. Stativ statt des gewählten Gimbal) fälschlich Abhol-/Einführungspflicht oder den falschen
     * Terminplaner-Member bestimmen. Admin-Gruppe (Nutzer-Vorgabe 2026-07-15): braucht keine Übergabe
     * (Abholung/Rückgabe) — bucht einfach und entnimmt/bringt selbst zurück, ohne Termin. 'einf' bewusst
     * NICHT hier gaten: buildEinfVm() braucht den $rid auch für Admins, um die Zertifikats-Kurzfassung
     * ("keine Einführung nötig") + coveredDevices korrekt aufzulösen.
     */
    private function firstTypeResourceNeeding($db, UserSession $user, array $mainItems, string $kind, array $altChoices = []): int
    {
        [$autoGroups, $groupOptions] = $this->altGroupMeta($mainItems);
        $einfCandidates = [];
        foreach ($mainItems as $it) {
            if ((int)$it['quantity'] <= 0) {
                continue;
            }
            if ($this->altGroupItemExcluded($it, $autoGroups, $groupOptions, $altChoices)) {
                continue;
            }
            $candidates = $this->itemResourceIds($db, $it);
            foreach ($candidates as $rid) {
                $ueb = $this->lookupUebergabe($db, (int)$rid);
                if ($kind === 'pickup' && !$user->IsAdmin && $this->pickupApplies($ueb)) {
                    return (int)$rid;
                }
                if ($kind === 'einf' && $ueb['einfuehrung'] === 'notwendig') {
                    $einfCandidates[] = (int)$rid;
                }
                if ($kind === 'return' && !$user->IsAdmin && $this->returnApplies($ueb)) {
                    return (int)$rid;
                }
            }
        }
        return $kind === 'einf' ? $this->pickEinfRid($db, $user, $einfCandidates) : 0;
    }

    /**
     * Repräsentatives Einführungsgerät für die Anzeige: das erste einführungspflichtige Gerät, das der
     * Nutzer noch NICHT kennt (wie firstResourceNeedingEinf im Commit), sonst das erste
     * einführungspflichtige überhaupt (Anzeige „keine Einführung nötig"), sonst 0.
     * Ohne diese Wahl verschwand der Einführungs-Picker, sobald nur das ERSTE Gerät bekannt war,
     * und der Commit verlangte dann doch einen Termin für ein weiteres Gerät.
     *
     * @param int[] $rids
     */
    private function pickEinfRid($db, UserSession $user, array $rids): int
    {
        $first = 0;
        foreach ($rids as $rid) {
            $rid = (int)$rid;
            if ($this->lookupUebergabe($db, $rid)['einfuehrung'] !== 'notwendig') {
                continue;
            }
            if ($first === 0) {
                $first = $rid;
            }
            if (!$user->IsAdmin && !$this->userIsCertified($db, $user->UserId, $rid)) {
                return $rid;
            }
        }
        return $first;
    }

    /**
     * Task A — Anzeige-Labels der einführungspflichtigen Geräte-Typen des Bundles (für den Hinweis,
     * dass der EINE gemeinsame Einführungs-Termin mehrere Geräte abdeckt). Ein Typ gilt als
     * einführungspflichtig, sobald irgendeine Einheit des Typs einfuehrung='notwendig' trägt — und
     * nur, wenn der User für diese Einheit NICHT bereits zertifiziert ist (sonst kein Pflichtgrund).
     * @return string[] distinkte Typ-Labels in Item-Reihenfolge
     */
    private function einfCoveredDeviceLabels($db, UserSession $user, array $mainItems): array
    {
        $labels = [];
        foreach ($mainItems as $it) {
            if ((int)$it['quantity'] <= 0) {
                continue;
            }
            $candidates = $this->itemResourceIds($db, $it);
            foreach ($candidates as $rid) {
                $ueb = $this->lookupUebergabe($db, (int)$rid);
                if ($ueb['einfuehrung'] === 'notwendig' && !$this->userIsCertified($db, $user->UserId, (int)$rid)) {
                    $label = (string)$it['type_label'];
                    if ($label !== '' && !in_array($label, $labels, true)) {
                        $labels[] = $label;
                    }
                    break; // ein Treffer je Item genügt
                }
            }
        }
        return $labels;
    }

    // --- Monats-Kalender (Tagesmodus) ---
    // Task C: Der frühere Leitgerät-only monthGrid() wurde durch monthGridForBundle() ersetzt
    // (pool-bewusst über ALLE Pflichtpositionen). Siehe unten.

    private function dayHasReservablePeriod($layout, $day): bool
    {
        foreach ($layout->GetLayout($day, false) as $p) {
            if (method_exists($p, 'IsReservable') && $p->IsReservable() && $p->BeginDate() !== null && $p->EndDate() !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Task C — Pool-bewusster Monats-Kalender fürs Bundle: ein Tag ist nur dann „frei", wenn JEDE
     * Pflichtposition des Bundles an diesem Tag erfüllbar ist (genug freie Einheiten je Geräte-Typ).
     * Pool-/alt_group-Positionen gelten als erfüllbar, sobald EINE Option genug freie Einheiten hat.
     *
     * Bisher zeigte der Kalender nur die Belegung des Leitgeräts → ein Tag konnte „frei" wirken,
     * obwohl ein anderes Pflichtgerät belegt war (Nutzer-Bug). Reuse der Resolver-Wahrheitsquellen:
     * gleiche Typ-Auflösung (resourceIdsOfType / specific_resource_id) wie der Buchungs-Resolver.
     *
     * Schedule/Layout/Zeitachse bleiben am Leitgerät verankert (alle Verleih-Geräte liegen auf
     * Schedule 5 — gleiche Periodengrenzen; Leitgerät-Layout ist repräsentativ wie zuvor).
     *
     * @param array[] $mainItems  bereits keep-gefilterte Main-Items
     * @param int     $leitId     Leitgerät (für Schedule/Layout-Referenz)
     */
    private function monthGridForBundle(UserSession $user, $db, array $mainItems, int $leitId, string $aroundYmd): array
    {
        $tz = $user->Timezone;
        $scheduleId = $this->resourceScheduleId($db, $leitId);
        // Pflicht-Anforderungen + Kandidaten-IDs (gemeinsame Wahrheitsquelle mit Task B / Slot-Filter).
        [$requirements, $allIds] = $this->bundleRequirements($db, $user, $mainItems);
        // Vorlauffrist des Bundles (strengste Frist aller Kandidaten) — bis 09/2026 fehlte sie hier
        // komplett, der Kalender bot Tage an, die der native Save zwingend ablehnte.
        $earliestYmd = Date::Now()->ToTimezone($tz)->Format('Y-m-d');
        $noticeSec = $this->bundleNoticeSeconds($user, $db, $allIds);
        $fristYmd = $this->bundleEarliestYmd($user, $db, $leitId, $noticeSec);
        if ($fristYmd !== null && $fristYmd > $earliestYmd) {
            $earliestYmd = $fristYmd;
        }
        $refYmd = ($aroundYmd > $earliestYmd) ? $aroundYmd : $earliestYmd;
        $ref = Date::Parse($refYmd . ' 00:00:00', $tz)->ToTimezone($tz);
        $year = (int)$ref->Format('Y');
        $month = (int)$ref->Format('m');
        $firstOfMonth = Date::Parse(sprintf('%04d-%02d-01 00:00:00', $year, $month), $tz);
        $dow = (int)$firstOfMonth->Format('N');
        $gridStart = $firstOfMonth->AddDays(-($dow - 1));
        $gridEnd = $gridStart->AddDays(42);
        $layout = (new ScheduleRepository())->GetLayout($scheduleId, new ScheduleLayoutFactory($tz));

        // Belegung aller Kandidaten-Einheiten EINMAL über das Gitter-Fenster laden, nach Ressource indexieren.
        $byResource = $this->loadBusyMap($gridStart, $gridEnd, $allIds);

        $weeks = [];
        for ($w = 0; $w < 6; $w++) {
            $row = [];
            for ($d = 0; $d < 7; $d++) {
                $day = $gridStart->AddDays($w * 7 + $d);
                $local = $day->ToTimezone($tz);
                $ymd = $local->Format('Y-m-d');
                $inMonth = ((int)$local->Format('n') === $month && (int)$local->Format('Y') === $year);
                $weekend = (int)$local->Format('N') >= 6;
                if ($ymd < $earliestYmd) {
                    $state = 'past';
                } elseif (!$this->dayHasReservablePeriod($layout, $day)) {
                    $state = 'closed';
                } else {
                    $dayEnd = $day->AddDays(1);
                    $state = $this->allRequirementsFreeInWindow($requirements, $byResource, $day, $dayEnd) ? 'free' : 'busy';
                }
                $row[] = ['date' => $ymd, 'dom' => (int)$local->Format('j'), 'inMonth' => $inMonth, 'state' => $state, 'weekend' => $weekend];
            }
            $weeks[] = $row;
        }
        $months = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        return [
            'monthLabel' => $months[$month] . ' ' . $year,
            'prevMonth' => $firstOfMonth->AddDays(-1)->ToTimezone($tz)->Format('Y-m-01'),
            'nextMonth' => $firstOfMonth->AddDays(35)->ToTimezone($tz)->Format('Y-m-01'),
            'thisMonth' => Date::Now()->ToTimezone($tz)->Format('Y-m-01'),
            'weeks' => $weeks,
            'minNoticeDays' => $noticeSec > 0 ? (int)ceil($noticeSec / 86400) : 0,
            'earliestLabel' => $fristYmd !== null ? Date::Parse($fristYmd . ' 00:00:00', $tz)->Format('d.m.Y') : null,
            'earliestYmd' => $fristYmd,
        ];
    }

    /**
     * Task C/B — Sind im Fenster [$winBegin,$winEnd) ALLE Anforderungen erfüllbar?
     *
     * Jede Anforderung hat ein oder mehrere alternative Options-Sets (alt_group → je Option ein Set).
     * Sie gilt als erfüllt, sobald MINDESTENS EIN Options-Set für sich genug freie, disjunkte Einheiten
     * hat (KEINE Mischung über Optionen hinweg — spiegelt den Resolver, der genau eine Option auflöst).
     * Die Zuteilung ist über Anforderungen hinweg GLOBAL DISJUNKT (eine vergebene Einheit zählt für keine
     * andere). Gierig in Anforderungs-Reihenfolge wie der Resolver (kein Backtracking; bewusst, Codex ok).
     *
     * @param array[]                        $requirements [ [ ['ids'=>int[],'qty'=>int], ...optionsets ], ... ]
     * @param array<int,IReservedItemView[]> $byResource   resource_id → belegende Items
     */
    private function allRequirementsFreeInWindow(array $requirements, array $byResource, $winBegin, $winEnd): bool
    {
        $used = []; // global disjunkt: bereits vergebene Einheiten
        foreach ($requirements as $optionSets) {
            $satisfied = false;
            foreach ($optionSets as $set) {
                $qty = (int)$set['qty'];
                $picked = [];
                foreach ($set['ids'] as $rid) {
                    $rid = (int)$rid;
                    if (isset($used[$rid])) {
                        continue;
                    }
                    if ($this->unitFreeInWindow($byResource[$rid] ?? [], $winBegin, $winEnd)) {
                        $picked[] = $rid;
                        if (count($picked) >= $qty) {
                            break;
                        }
                    }
                }
                if (count($picked) >= $qty) {
                    // Diese Option erfüllt die Anforderung → ihre Einheiten global als vergeben markieren.
                    foreach ($picked as $rid) {
                        $used[$rid] = true;
                    }
                    $satisfied = true;
                    break;
                }
            }
            if (!$satisfied) {
                return false;
            }
        }
        return true;
    }

    /**
     * Task C — Vom User buchbare, nicht-versteckte Ressourcen-IDs (gleiche Basis wie der Resolver:
     * GetAllResources(false,$user) + CanBook + nicht HIDDEN). Pro Request einmal aufgelöst.
     * @return array<int,bool> resource_id => true
     */
    private function allowedResourceIds(UserSession $user): array
    {
        if ($this->allowedCache !== null) {
            return $this->allowedCache;
        }
        $resourceService = new ResourceService(
            new ResourceRepository(),
            new SchedulePermissionService(PluginManager::Instance()->LoadPermission()),
            new AttributeService(new AttributeRepository()),
            new UserRepository(),
            new AccessoryRepository()
        );
        $out = [];
        foreach ($resourceService->GetAllResources(false, $user) as $r) {
            if ((int)$r->GetStatusId() === ResourceStatus::HIDDEN) {
                continue;
            }
            if (!$r->CanBook) {
                continue;
            }
            $out[(int)$r->GetId()] = true;
        }
        $this->allowedCache = $out;
        return $out;
    }

    /**
     * Gruppen-Metadaten aus $mainItems: welche Alt-Gruppen sind 'auto' (keine User-Wahl) + welche
     * type_labels sind je Gruppe gültige Optionen. Gemeinsame Basis für bundleRequirements() und
     * firstTypeResourceNeeding(), damit beide dieselbe Alt-Gruppen-Filterlogik verwenden.
     * @return array{0: array<string,bool>, 1: array<string,array<string,bool>>} [autoGroups, groupOptions]
     */
    private function altGroupMeta(array $mainItems): array
    {
        $autoGroups = [];
        $groupOptions = []; // group => [type_label => true]
        foreach ($mainItems as $it) {
            $g = (isset($it['alt_group']) && $it['alt_group'] !== '') ? (string)$it['alt_group'] : null;
            if ($g === null) {
                continue;
            }
            if ((string)($it['alt_mode'] ?? 'choice') === 'auto') {
                $autoGroups[$g] = true;
            }
            $tl = (string)($it['type_label'] ?? '');
            if ($tl !== '') {
                $groupOptions[$g][$tl] = true;
            }
        }
        return [$autoGroups, $groupOptions];
    }

    /**
     * E1: Gehört $it zu einer choice/multi-Alt-Gruppe mit GÜLTIGER Wahl in $altChoices, aber ist NICHT
     * die gewählte Option? Dann soll $it ignoriert werden. „Gültig" = mind. eine gewählte Option ist eine
     * echte Option der Gruppe; eine unbekannte/fehlende Wahl gilt als „keine Wahl" (alle Optionen bleiben),
     * damit eine gefälschte Eingabe nicht die ganze Gruppe wegfiltert. Wahl kann String (choice/auto) ODER
     * Array (multi) sein → auf eine Menge normalisieren, wie ZhlBundleResolver::ResolvePhase — sonst würde
     * eine Multi-Wahl (Array) per (string)-Cast zu "Array" verstümmelt und die Gruppe faktisch ungefiltert
     * bleiben. auto-Gruppen NICHT einschränken — dort pickt der Resolver automatisch die erste freie Option.
     */
    private function altGroupItemExcluded(array $it, array $autoGroups, array $groupOptions, array $altChoices): bool
    {
        $group = (isset($it['alt_group']) && $it['alt_group'] !== '') ? (string)$it['alt_group'] : null;
        if ($group === null || !empty($autoGroups[$group])) {
            return false;
        }
        $sel = $altChoices[$group] ?? null;
        $chosenSet = is_array($sel)
            ? array_flip(array_map('strval', $sel))
            : ($sel !== null && (string)$sel !== '' ? [(string)$sel => true] : []);
        $validChoice = !empty(array_intersect_key($chosenSet, $groupOptions[$group] ?? []));
        return $validChoice && !isset($chosenSet[(string)$it['type_label']]);
    }

    /**
     * Task C/B — Pflicht-Anforderungen des Bundles als Options-Sets (gemeinsame Wahrheitsquelle für
     * Kalender UND Slot-Filter). Jede Anforderung = Liste alternativer Options-Sets {ids, qty}:
     * normale Position = ein Set; alt_group = je Mitglied-Option ein Set. Kandidaten sind auf die
     * Resolver-Basis gefiltert (buchbar + nicht HIDDEN).
     *
     * E1: $altChoices (group => gewählter type_label(s)) schränkt eine choice-Gruppe auf GENAU die
     * gewählte(n) Option(en) ein — exakt wie der Resolver, der nur die gewählte(n) Option(en) auflöst.
     * Ohne (gültige) Wahl bzw. für auto-Gruppen bleiben ALLE Optionen als Alternativ-Sets erhalten
     * (Gruppe frei, sobald eine frei).
     *
     * @param array[]                      $mainItems  keep-gefilterte Main-Items
     * @param array<string,string|string[]> $altChoices group => gewählter type_label (choice/auto)
     *                                                   oder type_labels (multi); leer = keine Einschränkung
     * @return array{0: array[], 1: int[]}  [requirements, allCandidateIds]
     */
    private function bundleRequirements($db, UserSession $user, array $mainItems, array $altChoices = []): array
    {
        $allowed = $this->allowedResourceIds($user);
        [$autoGroups, $groupOptions] = $this->altGroupMeta($mainItems);
        $requirements = [];
        $altReq = [];   // group => index in $requirements
        $allIds = [];
        foreach ($mainItems as $it) {
            $qty = (int)$it['quantity'];
            if ($qty <= 0 || (int)$it['required'] !== 1) {
                continue; // Packliste + optionale Positionen blocken weder Kalender noch Slots.
            }
            if ($this->altGroupItemExcluded($it, $autoGroups, $groupOptions, $altChoices)) {
                continue; // gültige Wahl, aber nicht DIESE Option → ignorieren.
            }
            $group = (isset($it['alt_group']) && $it['alt_group'] !== '') ? (string)$it['alt_group'] : null;
            $ids = $this->itemResourceIds($db, $it);
            $ids = array_values(array_filter(array_map('intval', $ids), fn($r) => isset($allowed[$r])));
            $optionSet = ['ids' => $ids, 'qty' => $qty];
            if ($group !== null) {
                if (!isset($altReq[$group])) {
                    $altReq[$group] = count($requirements);
                    $requirements[] = [$optionSet];
                } else {
                    $requirements[$altReq[$group]][] = $optionSet;
                }
            } else {
                $requirements[] = [$optionSet];
            }
            foreach ($ids as $rid) {
                $allIds[(int)$rid] = true;
            }
        }
        return [$requirements, array_map('intval', array_keys($allIds))];
    }

    /**
     * Task B — Abhol-/Einführungs-Slots gegen die Bundle-Verfügbarkeit filtern. Ein Slot bleibt nur,
     * wenn die Bundle-Pflichtgeräte im Fenster [Slot-Tag 00:00 … Nutzungsende-Tag 24:00) durchgehend
     * frei sind (gegen die EIGENE Reservierung des Slots wird nicht geprüft — die existiert noch nicht).
     *
     * Reservierung beginnt am Abholtag → das Gerät muss schon ab dem Abholtag bis Nutzungsende frei sein.
     * Bisher konnte der Nutzer einen frühen Abhol-Slot wählen, den der native Save dann als Konflikt
     * ablehnte. Nutzt dieselbe Anforderungs-/Disjunkt-Logik wie der Kalender (bundleRequirements +
     * allRequirementsFreeInWindow). Best-effort: ohne Anforderungen/Slots bleibt die Liste unverändert.
     *
     * @param array[] $slots      Roh-Slots (mit start_utc)
     * @param string  $loanEndYmd Nutzungs-End-Tag (Y-m-d)
     * @return array[] gefilterte Slots
     */
    private function filterSlotsByBundleAvailability($db, UserSession $user, array $mainItems, array $slots, string $loanEndYmd, $tz, array $altChoices = []): array
    {
        if (empty($slots)) {
            return $slots;
        }
        [$requirements, $allIds] = $this->bundleRequirements($db, $user, $mainItems, $altChoices);
        if (empty($requirements) || empty($allIds)) {
            return $slots; // keine buchbaren Pflichtgeräte → nichts zu prüfen.
        }
        // Fenster-Ober­grenze = Ende des Nutzungs-End-Tags (lokal), in TZ. Untergrenze = frühester Slot-Tag.
        $loanEnd = Date::Parse($loanEndYmd . ' 00:00:00', $tz)->AddDays(1); // exklusiv = Beginn Folgetag
        // Belegung EINMAL über das gesamte mögliche Fenster laden (frühester Slot-Tag … Nutzungsende).
        $earliestSlotDay = null;
        foreach ($slots as $s) {
            if (empty($s['start_utc'])) {
                continue;
            }
            $d = Date::Parse($s['start_utc'], 'UTC')->ToTimezone($tz)->Format('Y-m-d');
            if ($earliestSlotDay === null || strcmp($d, $earliestSlotDay) < 0) {
                $earliestSlotDay = $d;
            }
        }
        if ($earliestSlotDay === null) {
            return $slots;
        }
        $loadBegin = Date::Parse($earliestSlotDay . ' 00:00:00', $tz);
        $byResource = $this->loadBusyMap($loadBegin, $loanEnd, $allIds);

        $out = [];
        foreach ($slots as $s) {
            if (empty($s['start_utc'])) {
                $out[] = $s; // ohne Tag nicht beurteilbar → konservativ behalten.
                continue;
            }
            $slotDay = Date::Parse($s['start_utc'], 'UTC')->ToTimezone($tz)->Format('Y-m-d');
            $winBegin = Date::Parse($slotDay . ' 00:00:00', $tz);
            // Liegt der Slot-Tag NACH dem Nutzungsende (theoretisch), Fenster = Slot-Tag selbst.
            $winEnd = $winBegin->GreaterThan($loanEnd) ? $winBegin->AddDays(1) : $loanEnd;
            if ($this->allRequirementsFreeInWindow($requirements, $byResource, $winBegin, $winEnd)) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /**
     * Belegung der gegebenen Ressourcen im Fenster [$begin,$end) EINMAL laden, nach Ressource indexiert.
     * @param int[] $resourceIds
     * @return array<int,IReservedItemView[]>
     */
    private function loadBusyMap($begin, $end, array $resourceIds): array
    {
        $byResource = [];
        if (empty($resourceIds)) {
            return $byResource;
        }
        $items = (new ResourceAvailability(new ReservationViewRepository()))->GetItemsBetween($begin, $end, $resourceIds);
        foreach ($items as $it) {
            $byResource[(int)$it->GetResourceId()][] = $it;
        }
        return $byResource;
    }

    /** Ist eine Einheit (gegebene belegende Items) im Fenster [$winBegin,$winEnd) durchgehend frei? */
    private function unitFreeInWindow(array $items, $winBegin, $winEnd): bool
    {
        foreach ($items as $it) {
            if ($it->GetStartDate()->LessThan($winEnd) && $it->GetEndDate()->GreaterThan($winBegin)) {
                return false;
            }
        }
        return true;
    }

    private function scheduleDayBounds(UserSession $user, int $scheduleId, string $dayYmd): array
    {
        $tz = $user->Timezone;
        $layout = (new ScheduleRepository())->GetLayout($scheduleId, new ScheduleLayoutFactory($tz));
        $day = Date::Parse($dayYmd . ' 00:00:00', $tz);
        $periods = $layout->GetLayout($day, false);
        $begin = null;
        $end = null;
        foreach ($periods as $p) {
            if (!method_exists($p, 'IsReservable') || !$p->IsReservable() || $p->BeginDate() === null || $p->EndDate() === null) {
                continue;
            }
            $b = $p->BeginDate();
            $e = $p->EndDate();
            if ($begin === null || $b->LessThan($begin)) {
                $begin = $b;
            }
            if ($end === null || $e->GreaterThan($end)) {
                $end = $e;
            }
        }
        if ($begin === null || $end === null) {
            return ['begin' => '09:00', 'end' => '17:00', 'endNextDay' => false];
        }
        $beginStr = $begin->ToTimezone($tz)->Format('H:i');
        $endStr = $end->ToTimezone($tz)->Format('H:i');
        return ['begin' => $beginStr, 'end' => $endStr, 'endNextDay' => ($endStr === '00:00')];
    }

    private function resourceScheduleId($db, int $rid): int
    {
        $cmd = new AdHocCommand('SELECT schedule_id FROM resources WHERE resource_id = @r LIMIT 1');
        $cmd->AddParameter(new Parameter('@r', $rid));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        return $row ? (int)$row['schedule_id'] : self::SCHEDULE_BUNDLE;
    }

    /**
     * Kryptische native Reservierungs-Fehler in verständliche ZHL-Hinweise übersetzen (Sicherheitsnetz,
     * falls trotz korrekter Zeitberechnung ein Grenzfall die native Validierung auslöst).
     * @param string[] $errors
     * @return string[]
     */
    private function friendlyErrors(array $errors): array
    {
        $map = [
            'Die angeforderte Endzeit ist nicht gültig.' => 'Der Buchungszeitraum passt nicht auf die buchbaren Zeiten dieses Geräts. Bitte wähle Start- und End-Tag neu (ggf. einen Tag kürzer).',
            'Die angeforderte Startzeit ist nicht gültig.' => 'Der gewählte Starttag liegt außerhalb der buchbaren Zeiten dieses Geräts. Bitte einen anderen Tag wählen.',
        ];
        $out = [];
        foreach ($errors as $e) {
            $out[] = $map[trim((string)$e)] ?? (string)$e;
        }
        return $out;
    }

    private function groupPickupByDay(array $slots, $tz): array
    {
        $byDay = [];
        foreach ($slots as $s) {
            $start = isset($s['start_utc']) ? Date::Parse($s['start_utc'], 'UTC')->ToTimezone($tz) : null;
            if ($start === null) {
                continue;
            }
            $ymd = $start->Format('Y-m-d');
            if (!isset($byDay[$ymd])) {
                $byDay[$ymd] = ['date' => $ymd, 'label' => self::WD[(int)$start->Format('N')] . ' ' . $start->Format('d.m.'), 'slots' => []];
            }
            $byDay[$ymd]['slots'][] = ['slot_id' => (string)$s['slot_id'], 'timeLabel' => $start->Format('H:i'), 'memberName' => !empty($s['member_name']) ? (string)$s['member_name'] : null];
        }
        ksort($byDay);
        return array_values($byDay);
    }

    // --- Terminplaner-Anbindung (gespiegelt aus ZhlBookPresenter) ---

    private function tpConfig(): array
    {
        $f = ROOT_DIR . 'config/zhl-handover.php';
        if (!is_readable($f)) {
            $f = ROOT_DIR . 'config/zhl-handover.example.php';
        }
        $c = is_readable($f) ? (require $f) : [];
        return is_array($c) ? $c : [];
    }

    /** Termintyp-Label(s) für Abholung/Rückgabe — Spiegel von ZhlBookPresenter::handoverTypeLabels. */
    private function handoverTypeLabels(): array
    {
        $c = $this->tpConfig();
        if (!empty($c['handover_type_labels']) && is_array($c['handover_type_labels'])) {
            $labels = array_values(array_filter(array_map('strval', $c['handover_type_labels']), fn($l) => $l !== ''));
            if ($labels) {
                return $labels;
            }
        }
        $defaults = ['Übergabe Medien', 'Medienübergabe', 'Abholung/Abgabe'];
        $legacy = !empty($c['handover_type_label']) ? (string)$c['handover_type_label'] : null;
        if ($legacy !== null && !in_array($legacy, $defaults, true)) {
            $defaults[] = $legacy;
        }
        return $defaults;
    }

    private function tpRequest(string $method, string $path, array $query = [], ?array $body = null): ?array
    {
        $c = $this->tpConfig();
        $base = rtrim((string)($c['terminplaner_base_url'] ?? ''), '/');
        $key = (string)($c['terminplaner_api_key'] ?? '');
        $timeout = (int)($c['http_timeout'] ?? 6);
        if ($base === '' || $key === '' || $key === 'REPLACE_WITH_CROSSBOOK_API_KEY') {
            return null;
        }
        $url = $base . $path . ($query ? ('?' . http_build_query($query)) : '');
        $header = "X-API-Key: $key\r\nUser-Agent: zhl-bundle-book/1\r\n";
        $opt = ['method' => $method, 'timeout' => $timeout, 'ignore_errors' => true];
        if ($body !== null) {
            $header = "X-API-Key: $key\r\nContent-Type: application/json\r\nUser-Agent: zhl-bundle-book/1\r\n";
            $opt['content'] = json_encode($body, JSON_UNESCAPED_UNICODE);
        }
        $opt['header'] = $header;
        $raw = @file_get_contents($url, false, stream_context_create(['http' => $opt]));
        if ($raw === false) {
            return null;
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }

    /**
     * Einheitlicher Slot-Cutoff (UTC) für Abhol-/Einführungstermine: Termine dürfen bis zum
     * gewählten Aufnahme-Starttag, 09:00 Uhr lokal, liegen. MUSS in der AJAX-Anzeige
     * (buildEinfVm/buildPickupVm) UND in der POST-Validierung identisch verwendet werden — sonst
     * bietet die Anzeige Slots an (z. B. 08:30 am Starttag), die die Validierung gegen den
     * Schedule-Beginn (mainBeginUtc, z. B. 08:00) wieder verwirft → „Termin nicht mehr verfügbar".
     */
    /**
     * Obergrenze für Abhol-/Einführungstermine: das ENDE des Starttags.
     *
     * Bundles sind immer Tagesbuchungen — der „Ausleihstart" ist kein echter Zeitpunkt, sondern „dieser
     * Tag gehört dir". Die frühere 09:00-Schranke warf jede Übergabe am Starttag weg, obwohl die
     * ZHL-Übergabezeiten nachmittags liegen; am frühesten buchbaren Tag blieb damit kein Slot übrig.
     */
    private function terminCeilingUtc(string $dayStart, $tz): string
    {
        return Date::Parse($dayStart . ' 00:00:00', $tz)->AddDays(1)->ToTimezone('UTC')->Format('Y-m-d H:i:s');
    }

    private function fetchEinfuehrungSlots(?string $typLabel, ?int $memberId, ?string $loanStartUtc, $tz, ?string $earliestDayYmd = null): array
    {
        $out = ['slots' => [], 'earliestLabel' => null, 'typeId' => null, 'memberId' => null];
        if ($typLabel === null || $typLabel === '') {
            return $out;
        }
        $q = ['type_label' => $typLabel];
        if ($memberId) {
            $q['member_id'] = $memberId;
        }
        $resp = $this->tpRequest('GET', '/api/lesson_slots.php', $q);
        if (!$resp || empty($resp['members'])) {
            return $out;
        }
        $earliest = null;
        foreach ($resp['members'] as $mem) {
            $out['typeId'] = $out['typeId'] ?? (isset($mem['type_id']) ? (int)$mem['type_id'] : null);
            $out['memberId'] = $out['memberId'] ?? (isset($mem['member_id']) ? (int)$mem['member_id'] : null);
            foreach ($mem['slots'] ?? [] as $s) {
                $startUtc = $s['start_utc'] ?? null;
                $endUtc = $s['end_utc'] ?? null;
                if (!$startUtc) {
                    continue;
                }
                // Vorlauffrist: im „Zusammen"-Modus ist der Einführungs-Slot zugleich die Übergabe und
                // zieht den Reservierungsbeginn mit — vor der Frist hat er also keine Chance.
                if ($this->slotVorFrist($startUtc, $earliestDayYmd, $tz)) {
                    continue;
                }
                if ($earliest === null || $startUtc < $earliest) {
                    $earliest = $startUtc;
                }
                if ($loanStartUtc !== null && $startUtc >= $loanStartUtc) {
                    continue;
                }
                $out['slots'][] = [
                    'slot_id' => (string)$s['slot_id'],
                    'label' => (string)($s['label'] ?? $startUtc),
                    // start_utc/end_utc mitführen, sonst bricht persistEinfuehrung mit
                    // „startUtc === null" ab → es entsteht KEINE einf-Zeile (Termin nicht gespeichert).
                    'start_utc' => (string)$startUtc,
                    'end_utc' => $endUtc !== null ? (string)$endUtc : null,
                    'type_id' => isset($mem['type_id']) ? (int)$mem['type_id'] : null,
                    'member_id' => isset($mem['member_id']) ? (int)$mem['member_id'] : null,
                    'member_name' => isset($mem['member_name']) ? (string)$mem['member_name'] : null,
                ];
            }
        }
        if ($earliest !== null) {
            $out['earliestLabel'] = Date::Parse($earliest, 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i') . ' Uhr';
        }
        return $out;
    }

    private function fetchHandoverSlots(array $typeLabels, ?int $memberId, ?string $loanStartUtc, $tz, ?string $earliestDayYmd = null): array
    {
        $out = ['slots' => [], 'earliestLabel' => null, 'typeId' => null, 'memberId' => null];
        $typeLabels = array_values(array_unique(array_filter(array_map('strval', $typeLabels), fn($l) => $l !== '')));
        if (!$typeLabels) {
            return $out;
        }
        $earliest = null;
        foreach ($typeLabels as $typeLabel) {
            $q = ['type_label' => $typeLabel];
            if ($memberId) {
                $q['member_id'] = $memberId;
            }
            $resp = $this->tpRequest('GET', '/api/lesson_slots.php', $q);
            if (!$resp || empty($resp['members'])) {
                continue;
            }
            foreach ($resp['members'] as $mem) {
                $out['typeId'] = $out['typeId'] ?? (isset($mem['type_id']) ? (int)$mem['type_id'] : null);
                $out['memberId'] = $out['memberId'] ?? (isset($mem['member_id']) ? (int)$mem['member_id'] : null);
                foreach ($mem['slots'] ?? [] as $s) {
                    $startUtc = $s['start_utc'] ?? null;
                    $endUtc = $s['end_utc'] ?? null;
                    if (!$startUtc) {
                        continue;
                    }
                    // Die Reservierung beginnt am Abholtag → Slots vor der Frist würden beim Speichern
                    // zwingend am MinNotice-Fehler scheitern. Gar nicht erst anbieten.
                    if ($this->slotVorFrist($startUtc, $earliestDayYmd, $tz)) {
                        continue;
                    }
                    if ($earliest === null || $startUtc < $earliest) {
                        $earliest = $startUtc;
                    }
                    if ($loanStartUtc !== null && $endUtc !== null && $endUtc > $loanStartUtc) {
                        continue;
                    }
                    if ($loanStartUtc !== null && $endUtc === null && $startUtc >= $loanStartUtc) {
                        continue;
                    }
                    $out['slots'][] = [
                        'slot_id' => (string)$s['slot_id'],
                        'label' => (string)($s['label'] ?? $startUtc),
                        'start_utc' => (string)$startUtc,
                        'end_utc' => $endUtc !== null ? (string)$endUtc : null,
                        'type_id' => isset($mem['type_id']) ? (int)$mem['type_id'] : null,
                        'member_id' => isset($mem['member_id']) ? (int)$mem['member_id'] : null,
                        'member_name' => isset($mem['member_name']) ? (string)$mem['member_name'] : null,
                    ];
                }
            }
        }
        if ($earliest !== null) {
            $out['earliestLabel'] = Date::Parse($earliest, 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i') . ' Uhr';
        }
        return $out;
    }

    private function createCertConfirmation($db, int $userId, int $rid): void
    {
        $cmd = new AdHocCommand('SELECT t.id, t.name, t.confirm_email FROM zhl_cert_type_resource ctr JOIN zhl_cert_type t ON t.id = ctr.cert_type_id WHERE ctr.resource_id = @r AND t.active = 1 ORDER BY t.id LIMIT 1');
        $cmd->AddParameter(new Parameter('@r', $rid));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        if (!$row) {
            return;
        }
        $ctid = (int)$row['id'];
        $chk = new AdHocCommand('SELECT token FROM zhl_cert_confirmation WHERE user_id = @u AND cert_type_id = @t AND status = @s LIMIT 1');
        $chk->AddParameter(new Parameter('@u', $userId));
        $chk->AddParameter(new Parameter('@t', $ctid));
        $chk->AddParameter(new Parameter('@s', 'pending'));
        $r2 = $db->Query($chk);
        $exists = $r2->GetRow();
        $r2->Free();
        if (!$exists) {
            $token = bin2hex(random_bytes(16));
            $ins = new AdHocCommand('INSERT INTO zhl_cert_confirmation (token, user_id, cert_type_id, resource_id, status, created_at) VALUES (@tok,@u,@t,@r,@s,@now)');
            $ins->AddParameter(new Parameter('@tok', $token));
            $ins->AddParameter(new Parameter('@u', $userId));
            $ins->AddParameter(new Parameter('@t', $ctid));
            $ins->AddParameter(new Parameter('@r', $rid));
            $ins->AddParameter(new Parameter('@s', 'pending'));
            $ins->AddParameter(new Parameter('@now', gmdate('Y-m-d H:i:s')));
            $db->Execute($ins);
        }
    }

    /**
     * Einführungstermin lokal speichern (type='einf' in zhl_booking_handover) — analog zum
     * Single-Device-Flow, damit die Detailseite den Termin je Gerät mit Datum zeigt. Eigener
     * Token je Zeile; reference_number liegt hier schon vor. Best effort.
     */
    private function persistEinfuehrung($db, string $ref, int $rid, int $staffMemberId, ?string $bookingId, ?string $startUtc, ?string $endUtc): void
    {
        if ($startUtc === null) {
            return;
        }
        try {
            $now = gmdate('Y-m-d H:i:s');
            $token = bin2hex(random_bytes(16));
            $ins = new AdHocCommand('INSERT INTO zhl_booking_handover (handover_token, type, reference_number, resource_id, terminplaner_booking_id, staff_member_id, staff_role, scheduled_start_utc, scheduled_end_utc, status, created_at, updated_at) VALUES (@tok,@type,@ref,@rid,@bid,@staff,@role,@start,@end,@status,@now,@now)');
            $ins->AddParameter(new Parameter('@tok', $token));
            $ins->AddParameter(new Parameter('@type', 'einf'));
            $ins->AddParameter(new Parameter('@ref', $ref));
            $ins->AddParameter(new Parameter('@rid', $rid));
            $ins->AddParameter(new Parameter('@bid', $bookingId));
            $ins->AddParameter(new Parameter('@staff', $staffMemberId > 0 ? $staffMemberId : null));
            $ins->AddParameter(new Parameter('@role', 'primary'));
            $ins->AddParameter(new Parameter('@start', $startUtc));
            $ins->AddParameter(new Parameter('@end', $endUtc ?? $startUtc));
            $ins->AddParameter(new Parameter('@status', 'confirmed'));
            $ins->AddParameter(new Parameter('@now', $now));
            $db->Execute($ins);
        } catch (Exception $e) {
            Log::Error('ZHL-Bundle persistEinfuehrung fehlgeschlagen (ref=%s, res=%s): %s', $ref, $rid, $e);
        }
    }

    private function persistHandover($db, string $token, int $userId, int $rid, ?string $bookingId, int $staffMemberId, ?string $pickupStartUtc, ?string $pickupEndUtc, string $loanEndUtc, ?array $returnSlot = null): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        try {
            $insTok = new AdHocCommand('INSERT INTO zhl_handover_token (handover_token, user_id, created_at) VALUES (@tok,@u,@now)');
            $insTok->AddParameter(new Parameter('@tok', $token));
            $insTok->AddParameter(new Parameter('@u', $userId));
            $insTok->AddParameter(new Parameter('@now', $now));
            $db->Execute($insTok);

            // PICKUP-Zeile nur, wenn ein Abholtermin existiert (bei reiner Rückgabe entfällt sie).
            if ($pickupStartUtc !== null) {
                $insPickup = new AdHocCommand('INSERT INTO zhl_booking_handover (handover_token, type, resource_id, terminplaner_booking_id, staff_member_id, staff_role, scheduled_start_utc, scheduled_end_utc, status, created_at, updated_at) VALUES (@tok,@type,@rid,@bid,@staff,@role,@start,@end,@status,@now,@now)');
                $insPickup->AddParameter(new Parameter('@tok', $token));
                $insPickup->AddParameter(new Parameter('@type', 'pickup'));
                $insPickup->AddParameter(new Parameter('@rid', null));
                $insPickup->AddParameter(new Parameter('@bid', $bookingId));
                $insPickup->AddParameter(new Parameter('@staff', $staffMemberId > 0 ? $staffMemberId : null));
                $insPickup->AddParameter(new Parameter('@role', 'primary'));
                $insPickup->AddParameter(new Parameter('@start', $pickupStartUtc));
                $insPickup->AddParameter(new Parameter('@end', $pickupEndUtc));
                $insPickup->AddParameter(new Parameter('@status', 'confirmed'));
                $insPickup->AddParameter(new Parameter('@now', $now));
                $db->Execute($insPickup);
            }

            // RETURN-Zeile: mit gewähltem Rückgabe-Slot (SPEC-RUECKGABE) → echte Slot-Zeiten +
            // Terminplaner-Buchung + Staff-Member; sonst Fallback = Nutzungsende (kein eigener Slot).
            $rStart = $returnSlot !== null ? (string)$returnSlot['start_utc'] : $loanEndUtc;
            $rEnd = $returnSlot !== null ? (string)($returnSlot['end_utc'] ?? $returnSlot['start_utc']) : $loanEndUtc;
            $rBid = $returnSlot !== null ? ($returnSlot['booking_id'] ?? null) : null;
            $rStaff = ($returnSlot !== null && (int)($returnSlot['member_id'] ?? 0) > 0) ? (int)$returnSlot['member_id'] : null;
            // Gewählter Rückgabeweg (Migration 038): 'termin' oder 'ablage' am freigegebenen Ort.
            $rMode = $returnSlot !== null ? (string)($returnSlot['mode'] ?? 'termin') : null;
            $rLoc = ($returnSlot !== null && (int)($returnSlot['location_id'] ?? 0) > 0) ? (int)$returnSlot['location_id'] : null;
            $insReturn = new AdHocCommand('INSERT INTO zhl_booking_handover (handover_token, type, resource_id, terminplaner_booking_id, staff_member_id, staff_role, scheduled_start_utc, scheduled_end_utc, status, return_mode, return_location_id, created_at, updated_at) VALUES (@tok,@type,@rid,@bid,@staff,@role,@start,@end,@status,@rmode,@rloc,@now,@now)');
            $insReturn->AddParameter(new Parameter('@tok', $token));
            $insReturn->AddParameter(new Parameter('@type', 'return'));
            $insReturn->AddParameter(new Parameter('@rid', null));
            $insReturn->AddParameter(new Parameter('@bid', $rBid));
            $insReturn->AddParameter(new Parameter('@staff', $rStaff));
            $insReturn->AddParameter(new Parameter('@role', $rStaff !== null ? 'primary' : null));
            $insReturn->AddParameter(new Parameter('@start', $rStart));
            $insReturn->AddParameter(new Parameter('@end', $rEnd));
            $insReturn->AddParameter(new Parameter('@status', 'confirmed'));
            $insReturn->AddParameter(new Parameter('@rmode', $rMode));
            $insReturn->AddParameter(new Parameter('@rloc', $rLoc));
            $insReturn->AddParameter(new Parameter('@now', $now));
            $db->Execute($insReturn);
            return true;
        } catch (Exception $e) {
            Log::Error('ZHL-Bundle persistHandover fehlgeschlagen (token=%s): %s', $token, $e);
            try {
                $del = new AdHocCommand('DELETE FROM zhl_booking_handover WHERE handover_token = @tok');
                $del->AddParameter(new Parameter('@tok', $token));
                $db->Execute($del);
                $delTok = new AdHocCommand('DELETE FROM zhl_handover_token WHERE handover_token = @tok');
                $delTok->AddParameter(new Parameter('@tok', $token));
                $db->Execute($delTok);
            } catch (Exception $e2) {
                Log::Error('ZHL-Bundle Cleanup nach Teil-Persistenz fehlgeschlagen (token=%s): %s', $token, $e2);
            }
            return false;
        }
    }

    private function backfillHandoverReference($db, string $token, string $referenceNumber): void
    {
        if ($referenceNumber === '') {
            return;
        }
        try {
            $u1 = new AdHocCommand('UPDATE zhl_booking_handover SET reference_number = @ref, updated_at = @now WHERE handover_token = @tok');
            $u1->AddParameter(new Parameter('@ref', $referenceNumber));
            $u1->AddParameter(new Parameter('@now', gmdate('Y-m-d H:i:s')));
            $u1->AddParameter(new Parameter('@tok', $token));
            $db->Execute($u1);
            $u2 = new AdHocCommand('UPDATE zhl_handover_token SET reference_number = @ref WHERE handover_token = @tok');
            $u2->AddParameter(new Parameter('@ref', $referenceNumber));
            $u2->AddParameter(new Parameter('@tok', $token));
            $db->Execute($u2);
        } catch (Exception $e) {
            Log::Error('ZHL-Bundle backfillHandoverReference fehlgeschlagen (token=%s): %s', $token, $e);
        }
    }

    private function resolveHandoverTokenAttributeId($db): ?int
    {
        $cmd = new AdHocCommand('SELECT custom_attribute_id FROM custom_attributes WHERE display_label = @l AND attribute_category = @c LIMIT 1');
        $cmd->AddParameter(new Parameter('@l', 'handover_token'));
        $cmd->AddParameter(new Parameter('@c', 1));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        return $row ? (int)$row['custom_attribute_id'] : null;
    }

    private function userIsCertified($db, $userId, int $rid): bool
    {
        // Zertifikat ODER frühere Ausleihe desselben Modells (Regel 08.12.2026, siehe ZhlEinfuehrungErfahrung).
        return ZhlEinfuehrungErfahrung::IstErfahren($db, (int)$userId, $rid);
    }

    /**
     * Übergabe-Modus: braucht das Gerät eine persönliche Abholung (Terminplaner-Slot)?
     * Entspannte Modi ('ablageort', 'nicht_noetig') brauchen KEINEN Abholtermin; alles andere
     * (inkl. Default/Legacy 'abholen', 'abholen_persoenlich') schon. Sichere Vorgabe: unkonfigurierte
     * Geräte = Abholung Pflicht (ZHL-Entscheidung 2026-06-26). Spiegelt ZhlBookPresenter::pickupApplies.
     */
    private function pickupApplies(array $ueb): bool
    {
        return !in_array($ueb['abholung'], ['ablageort', 'nicht_noetig'], true);
    }

    private function lookupUebergabe($db, int $rid): array
    {
        $def = ['abholung' => 'abholen', 'abholort' => null, 'einfuehrung' => 'keine', 'einfuehrung_typ' => null, 'tp_member_id' => null, 'vorlauf_toleranz_h' => 0, 'booking_mode' => 'day', 'rueckgabe' => 'abgeben'];
        $cmd = new AdHocCommand('SELECT abholung, abholort, einfuehrung, einfuehrung_typ, tp_member_id, vorlauf_toleranz_h, booking_mode, rueckgabe FROM zhl_uebergabe WHERE resource_id = @r LIMIT 1');
        $cmd->AddParameter(new Parameter('@r', $rid));
        $reader = $db->Query($cmd);
        $row = $reader->GetRow();
        $reader->Free();
        if (!$row) {
            return $def;
        }
        return [
            'abholung' => (string)($row['abholung'] ?? 'abholen'),
            'abholort' => $row['abholort'] !== null && $row['abholort'] !== '' ? (string)$row['abholort'] : null,
            'einfuehrung' => (string)($row['einfuehrung'] ?? 'keine'),
            'einfuehrung_typ' => $row['einfuehrung_typ'] !== null && $row['einfuehrung_typ'] !== '' ? (string)$row['einfuehrung_typ'] : null,
            'tp_member_id' => $row['tp_member_id'] !== null ? (int)$row['tp_member_id'] : null,
            'vorlauf_toleranz_h' => (int)($row['vorlauf_toleranz_h'] ?? 0),
            'booking_mode' => (string)($row['booking_mode'] ?? 'day'),
            'rueckgabe' => (string)($row['rueckgabe'] ?? 'abgeben'),
        ];
    }

    /** Braucht das Gerät eine persönliche Rückgabe (Terminplaner-Slot)? Spiegel von ZhlBookPresenter. */
    private function returnApplies(array $ueb): bool
    {
        return ($ueb['rueckgabe'] ?? 'abgeben') === 'abgeben_persoenlich';
    }

    /**
     * Floor für Rückgabe-Slots (SPEC-RUECKGABE): Slot-START muss >= diesem Wert liegen.
     * = max(Tagesanfang Endtag, Ausleihstart-Anker). Multi-Day → Endtag-00:00 (Rückgabe am Endtag, AK-8);
     * Same-Day → Start-Anker (kein Rückgabe-Slot VOR Nutzung). UTC 'Y-m-d H:i:s'.
     */
    private function returnFloorUtc(string $beginDate, string $beginTime, string $endDate, $tz): string
    {
        $startAnchor = Date::Parse($beginDate . ' ' . $beginTime, $tz)->ToTimezone('UTC')->Format('Y-m-d H:i:s');
        $endDayStart = Date::Parse($endDate . ' 00:00:00', $tz)->ToTimezone('UTC')->Format('Y-m-d H:i:s');
        return strcmp($startAnchor, $endDayStart) >= 0 ? $startAnchor : $endDayStart;
    }

    /** Rückgabe-Slots (Typ „Übergabe Medien", Slot-START ab Floor). Spiegel von ZhlBookPresenter. */
    private function fetchReturnSlots(array $typeLabels, ?int $memberId, ?string $floorUtc, $tz): array
    {
        $out = ['slots' => [], 'earliestLabel' => null, 'typeId' => null, 'memberId' => null];
        $typeLabels = array_values(array_unique(array_filter(array_map('strval', $typeLabels), fn($l) => $l !== '')));
        if (!$typeLabels) {
            return $out;
        }
        $earliest = null;
        foreach ($typeLabels as $typeLabel) {
            $q = ['type_label' => $typeLabel];
            if ($memberId) {
                $q['member_id'] = $memberId;
            }
            $resp = $this->tpRequest('GET', '/api/lesson_slots.php', $q);
            if (!$resp || empty($resp['members'])) {
                continue;
            }
            foreach ($resp['members'] as $mem) {
                $out['typeId'] = $out['typeId'] ?? (isset($mem['type_id']) ? (int)$mem['type_id'] : null);
                $out['memberId'] = $out['memberId'] ?? (isset($mem['member_id']) ? (int)$mem['member_id'] : null);
                foreach ($mem['slots'] ?? [] as $s) {
                    $startUtc = $s['start_utc'] ?? null;
                    $endUtc = $s['end_utc'] ?? null;
                    if (!$startUtc) {
                        continue;
                    }
                    if ($floorUtc !== null && strcmp((string)$startUtc, $floorUtc) < 0) {
                        continue;
                    }
                    if ($earliest === null || $startUtc < $earliest) {
                        $earliest = $startUtc;
                    }
                    $out['slots'][] = [
                        'slot_id' => (string)$s['slot_id'],
                        'label' => (string)($s['label'] ?? $startUtc),
                        'start_utc' => (string)$startUtc,
                        'end_utc' => $endUtc !== null ? (string)$endUtc : null,
                        'type_id' => isset($mem['type_id']) ? (int)$mem['type_id'] : null,
                        'member_id' => isset($mem['member_id']) ? (int)$mem['member_id'] : null,
                        'member_name' => isset($mem['member_name']) ? (string)$mem['member_name'] : null,
                    ];
                }
            }
        }
        if ($earliest !== null) {
            $out['earliestLabel'] = Date::Parse($earliest, 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i') . ' Uhr';
        }
        return $out;
    }

    // --- Doppel-Submit-Nonce (leichtgewichtig, in der Session) ---

    private function issueNonce(): string
    {
        $nonce = bin2hex(random_bytes(16));
        $server = ServiceLocator::GetServer();
        $list = $server->GetSession('zhl_bundle_nonces');
        if (!is_array($list)) {
            $list = [];
        }
        $list[$nonce] = time();
        // Alte Nonces (> 1h) aufräumen, damit die Session nicht wächst.
        $cutoff = time() - 3600;
        foreach ($list as $k => $ts) {
            if ((int)$ts < $cutoff) {
                unset($list[$k]);
            }
        }
        $server->SetSession('zhl_bundle_nonces', $list);
        return $nonce;
    }

    private function consumeNonce(string $nonce): bool
    {
        if ($nonce === '') {
            return false;
        }
        $server = ServiceLocator::GetServer();
        $list = $server->GetSession('zhl_bundle_nonces');
        if (!is_array($list) || !isset($list[$nonce])) {
            return false;
        }
        unset($list[$nonce]);
        $server->SetSession('zhl_bundle_nonces', $list);
        return true;
    }

    // --- Eingabe-Helfer ---

    private function clampAfterDays(int $d): int
    {
        if ($d < 3) {
            return 3;
        }
        if ($d > 7) {
            return 7;
        }
        return $d;
    }

    private function today($tz): string
    {
        return Date::Now()->ToTimezone($tz)->Format('Y-m-d');
    }

    private function isYmd($v): bool
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)
            && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4));
    }

    private function readInt($key, $default)
    {
        $v = isset($_GET[$key]) ? (string)$_GET[$key] : '';
        return ($v === '' || !is_numeric($v)) ? $default : (int)$v;
    }

    private function readDate($key, $tz)
    {
        $v = isset($_GET[$key]) ? (string)$_GET[$key] : '';
        return $this->isYmd($v) ? $v : $this->today($tz);
    }

    private function post($key)
    {
        return isset($_POST[$key]) ? (string)$_POST[$key] : '';
    }
}
