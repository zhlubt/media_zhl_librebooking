<?php

require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'Pages/Ajax/ReservationUpdatePage.php');
require_once(ROOT_DIR . 'Pages/Ajax/ReservationApprovalPage.php');

/**
 * Facade für IReservationUpdatePage — erlaubt es ZHL-Seiten, eine BESTEHENDE Reservierung über den
 * nativen Update-Pfad zu ändern (ReservationPresenterFactory::Update → ReservationUpdatePresenter →
 * ReservationHandler). Damit bleibt die komplette native Validierung — insbesondere die
 * Konfliktprüfung (ResourceAvailabilityRule, NICHT admin-befreit) — die letzte Instanz.
 *
 * ACHTUNG (der Grund, warum diese Klasse existiert): ReservationUpdatePresenter::BuildReservation()
 * behandelt die Getter als VOLLSTÄNDIGEN SOLL-ZUSTAND, nicht als Patch. Eine Facade, die (wie
 * ZhlReservationFacade beim Anlegen) überall „nichts" liefert, würde beim Ändern still
 * Zusatzgeräte, Reservierungs-Attribute, Teilnehmende, Zubehör, Gäste, Reminder und die
 * Wiederholung LÖSCHEN. Deshalb wird hier ALLES aus dem Bestand
 * (ReservationViewRepository::GetReservationForEditing) gespiegelt und nur das geändert, was die
 * jeweilige Aktion ändern soll.
 *
 * Aktuell genutzt für: Ausleihe verlängern (nur das Ende wandert nach hinten).
 */
class ZhlReservationUpdateFacade implements IReservationUpdatePage, IReservationApprovalPage
{
    /** @var ReservationView Bestand (Quelle für alle unveränderten Werte) */
    private $view;
    /** @var string Zeitzone, in der Datums-/Zeit-Strings interpretiert werden (Session-TZ) */
    private $timezone;

    /** @var string 'Y-m-d' — neues Ende */
    private $endDate;
    /** @var string 'H:i' — neues Ende */
    private $endTime;

    // Ergebnis (vom Handler/Presenter zurückgeschrieben)
    private $saved = false;
    private $errors = [];
    private $warnings = [];
    private $referenceNumber = '';
    private $requiresApproval = false;

    private function __construct(ReservationView $view, string $timezone)
    {
        $this->view = $view;
        $this->timezone = $timezone;
        $this->endDate = $view->EndDate->ToTimezone($timezone)->Format('Y-m-d');
        $this->endTime = $view->EndDate->ToTimezone($timezone)->Format('H:i');
    }

    /**
     * Verlängerung: identischer Bestand, nur ein neues Ende.
     *
     * @param ReservationView $view Bestand aus GetReservationForEditing()
     * @param string $timezone Session-Zeitzone
     * @param Date $newEnd neues Ende (beliebige TZ, wird konvertiert)
     */
    public static function ForNewEnd(ReservationView $view, string $timezone, Date $newEnd): self
    {
        $facade = new self($view, $timezone);
        $local = $newEnd->ToTimezone($timezone);
        $facade->endDate = $local->Format('Y-m-d');
        $facade->endTime = $local->Format('H:i');
        return $facade;
    }

    // --- Identität / Umfang ---
    public function GetReferenceNumber()
    {
        return $this->view->ReferenceNumber;
    }

    /**
     * FullSeries: ändert die bestehende Serie in place. ThisInstance/FutureInstances würden eine
     * NEUE Serie abspalten (SeriesUpdateScope::…), wobei bestehende Anhänge an der alten Serie
     * hängen blieben — für eine Einzelbuchung („eine Ausleihe") ist FullSeries das Richtige.
     */
    public function GetSeriesUpdateScope()
    {
        return SeriesUpdateScope::FullSeries;
    }

    public function GetRemovedAttachmentIds()
    {
        return [];
    }

    // --- Eckdaten (unverändert außer dem Ende) ---
    public function GetUserId()
    {
        return $this->view->OwnerId;
    }
    public function GetResourceId()
    {
        return $this->view->ResourceId;
    }
    /** Zusatzgeräte MÜSSEN mitgegeben werden — sonst fliegen sie aus der Buchung. */
    public function GetResources()
    {
        $out = [];
        foreach ($this->view->AdditionalResourceIds as $rid) {
            $rid = (int)$rid;
            if ($rid > 0 && $rid !== (int)$this->view->ResourceId) {
                $out[$rid] = $rid;
            }
        }
        return array_values($out);
    }
    /**
     * Titel/Beschreibung müssen ENCODED zurückkommen: der native Presenter ruft auf beiden
     * htmlspecialchars_decode() auf (weil Page::GetForm die Formularwerte encodiert). Ein roher
     * DB-Wert würde dabei still verändert (aus „&amp;" würde „&") — also hier spiegelbildlich
     * encodieren, damit der Decode exakt den Bestandswert wiederherstellt.
     */
    public function GetTitle()
    {
        return htmlspecialchars((string)$this->view->Title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    public function GetDescription()
    {
        return htmlspecialchars((string)$this->view->Description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    public function GetStartDate()
    {
        return $this->view->StartDate->ToTimezone($this->timezone)->Format('Y-m-d');
    }
    public function GetStartTime()
    {
        return $this->view->StartDate->ToTimezone($this->timezone)->Format('H:i');
    }
    public function GetEndDate()
    {
        return $this->endDate;
    }
    public function GetEndTime()
    {
        return $this->endTime;
    }

    // --- Bestand spiegeln ---
    public function GetParticipants()
    {
        return $this->userIds($this->view->Participants);
    }
    public function GetInvitees()
    {
        return $this->userIds($this->view->Invitees);
    }
    public function GetParticipatingGuests()
    {
        return is_array($this->view->ParticipatingGuests) ? $this->view->ParticipatingGuests : [];
    }
    public function GetInvitedGuests()
    {
        return is_array($this->view->InvitedGuests) ? $this->view->InvitedGuests : [];
    }
    /** @return object[] je Element ->Id, ->Quantity, ->Name (Vertrag von ReservationUpdatePresenter::GetAccessories) */
    public function GetAccessories()
    {
        $out = [];
        foreach ($this->view->Accessories as $a) {
            $out[] = (object)[
                'Id' => $a->AccessoryId,
                'Quantity' => $a->QuantityReserved,
                'Name' => $a->Name,
            ];
        }
        return $out;
    }
    /** @return object[] je Element ->Id, ->Value (Vertrag von ReservationUpdatePresenter::GetAttributes) */
    public function GetAttributes()
    {
        $out = [];
        foreach ($this->view->Attributes as $attr) {
            $out[] = (object)[
                'Id' => $attr->AttributeId,
                'Value' => $attr->Value,
            ];
        }
        return $out;
    }
    /** Keine NEUEN Uploads; bestehende Anhänge bleiben unangetastet (nur GetRemovedAttachmentIds löscht). */
    public function GetAttachments()
    {
        return [];
    }
    public function GetAllowParticipation()
    {
        return (bool)$this->view->AllowParticipation;
    }
    public function GetTermsOfServiceAcknowledgement()
    {
        return true;
    }

    // --- Reminder: false würde einen bestehenden Reminder ENTFERNEN ---
    public function HasStartReminder()
    {
        return $this->view->StartReminder !== null;
    }
    public function GetStartReminderValue()
    {
        return $this->view->StartReminder !== null ? $this->view->StartReminder->GetValue() : '';
    }
    public function GetStartReminderInterval()
    {
        return $this->view->StartReminder !== null ? $this->view->StartReminder->GetInterval() : '';
    }
    public function HasEndReminder()
    {
        return $this->view->EndReminder !== null;
    }
    public function GetEndReminderValue()
    {
        return $this->view->EndReminder !== null ? $this->view->EndReminder->GetValue() : '';
    }
    public function GetEndReminderInterval()
    {
        return $this->view->EndReminder !== null ? $this->view->EndReminder->GetInterval() : '';
    }

    // --- Wiederholung: Bestand spiegeln (ZHL-Buchungen sind einmalig, aber nichts stillschweigend kippen) ---
    public function GetRepeatType()
    {
        return $this->view->RepeatType ?: RepeatType::None;
    }
    public function GetRepeatInterval()
    {
        return $this->view->RepeatInterval;
    }
    public function GetRepeatWeekdays()
    {
        return is_array($this->view->RepeatWeekdays) ? $this->view->RepeatWeekdays : [];
    }
    public function GetRepeatMonthlyType()
    {
        return $this->view->RepeatMonthlyType;
    }
    /**
     * Wird IMMER via Date::Parse ausgewertet (auch bei RepeatType::None) → nie leer liefern.
     * Fallback ist das neue Ende.
     */
    public function GetRepeatTerminationDate()
    {
        $t = $this->view->RepeatTerminationDate;
        if ($t instanceof Date && !($t instanceof NullDate)) {
            return $t->ToTimezone($this->timezone)->Format('Y-m-d');
        }
        return $this->endDate;
    }
    public function GetRepeatCustomDates()
    {
        $out = [];
        foreach ((array)$this->view->CustomRepeatDates as $d) {
            if ($d instanceof Date && !($d instanceof NullDate)) {
                $out[] = $d->ToTimezone($this->timezone)->Format('Y-m-d');
            } elseif (is_string($d) && $d !== '') {
                $out[] = $d;
            }
        }
        return $out;
    }

    // --- Ergebnis (IReservationSaveResultsView) ---
    public function SetReferenceNumber($referenceNumber)
    {
        $this->referenceNumber = $referenceNumber;
    }
    public function SetRequiresApproval($requiresApproval)
    {
        $this->requiresApproval = (bool)$requiresApproval;
    }
    public function SetSaveSuccessfulMessage($succeeded)
    {
        $this->saved = (bool)$succeeded;
    }
    public function SetErrors($errors)
    {
        $this->errors = is_array($errors) ? $errors : [$errors];
    }
    public function SetWarnings($warnings)
    {
        $this->warnings = is_array($warnings) ? $warnings : [$warnings];
    }
    public function SetRetryMessages($messages)
    {
    }
    public function SetCanBeRetried($canBeRetried)
    {
    }
    public function SetRetryParameters($retryParameters)
    {
    }
    /** IMMER leer: ein Retry-Parameter aus dem Request könnte Konflikte überspringen. */
    public function GetRetryParameters()
    {
        return [];
    }
    public function SetCanJoinWaitList($canJoinWaitlist)
    {
    }

    // --- ZHL-Ergebnis-Accessoren ---
    public function WasSaved()
    {
        return $this->saved;
    }
    public function GetErrors()
    {
        return $this->errors;
    }
    public function GetWarnings()
    {
        return $this->warnings;
    }
    public function ReferenceNumber()
    {
        return $this->referenceNumber;
    }
    public function RequiresApproval()
    {
        return $this->requiresApproval;
    }

    /** @param ReservationUserView[] $users @return int[] */
    private function userIds(array $users): array
    {
        $ids = [];
        foreach ($users as $u) {
            $id = (int)$u->UserId;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }
}
