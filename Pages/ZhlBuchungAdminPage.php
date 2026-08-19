<?php

require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(ROOT_DIR . 'Presenters/ZhlBuchungAdminPresenter.php');

/**
 * ZHL „Buchungsakte" — Admin-Read-only-Sicht auf eine (auch fremde) Buchung (?ref=):
 * Eckdaten, Ausleihende:r, Geräte mit Einführungsstatus, Übergabetermine; für stornierte
 * Refs der Schnappschuss aus zhl_cancelled_booking. Nur fürs ZHL-Team; verlinkt aus den
 * „Vorhaben"-Titeln der Ausleihen-/Rückgaben-Listen und der Geräteakte. Die Owner-Sicht
 * (zhl-booking-detail.php) bleibt unverändert.
 */
class ZhlBuchungAdminPage extends SecurePage implements IZhlBuchungAdminPage
{
    /** @var ZhlBuchungAdminPresenter */
    private $presenter;

    public function __construct()
    {
        parent::__construct('ZhlBuchungAdminTitle');
        $this->presenter = new ZhlBuchungAdminPresenter($this);
    }

    public function PageLoad()
    {
        $user = ServiceLocator::GetServer()->GetUserSession();
        if (!($user->IsAdmin || $user->IsResourceAdmin || $user->IsScheduleAdmin || $user->IsGroupAdmin)) {
            http_response_code(403);
            echo 'Nur für das ZHL-Team (Admin).';
            return;
        }

        $ref = trim((string)$this->GetQuerystring('ref'));

        // Aktionen (Genehmigen/Verlängern/Stornieren/Ablehnen/Beenden). Erfolgreiche Aktionen leiten
        // im Presenter weiter; im Fehlerfall kommen Texte zurück und die Akte wird mit Fehlerbox neu
        // gerendert (so bleiben die nativen Konflikt-Meldungen im Wortlaut sichtbar).
        $actionErrors = [];
        if ($this->IsPost()) {
            $this->EnforceCSRFCheck();
            $action = trim((string)$this->GetForm('zhl_action'));
            if ($action === '') {
                $action = 'beenden'; // Rückwärtskompatibel: das alte Formular kannte nur diese Aktion
            }
            $result = $this->presenter->HandleAction($user, $ref, $action, [
                'end_date' => (string)$this->GetForm('end_date'),
                'end_time' => (string)$this->GetForm('end_time'),
                'grund' => (string)$this->GetForm('grund'),
            ]);
            if ($result === null) {
                return; // Presenter hat weitergeleitet
            }
            $actionErrors = $result;
        }

        if ($ref === '' || !$this->presenter->PageLoad($user, $ref)) {
            http_response_code(404);
            echo 'Buchung nicht gefunden.';
            return;
        }

        // Nach einem Fehler die Eingaben zurückgeben, statt sie aus der DB zu überschreiben.
        $this->Set('GrundInput', '');
        if (!empty($actionErrors)) {
            $postedDate = (string)$this->GetForm('end_date');
            $postedTime = (string)$this->GetForm('end_time');
            if ($postedDate !== '') {
                $this->Set('EndDateInput', $postedDate);
            }
            if ($postedTime !== '') {
                $this->Set('EndTimeInput', $postedTime);
            }
            $this->Set('GrundInput', (string)$this->GetForm('grund'));
        }

        $done = (string)$this->GetQuerystring('erledigt');
        $known = ['beendet', 'verlaengert', 'verlaengert_hinweis', 'genehmigt',
            'storniert', 'storniert_hinweis', 'abgelehnt', 'abgelehnt_hinweis'];
        $this->Set('ActionErrors', $actionErrors);
        $this->Set('DoneFlash', in_array($done, $known, true) ? $done : '');
        $this->Set('EndedFlash', $done === 'beendet');
        $this->Set('EndedError', $done === 'fehler');
        $this->Set('HideNavBar', false);
        $this->Display('zhl-buchung-admin.tpl');
    }

    public function BindBuchung(array $vm)
    {
        foreach ($vm as $key => $value) {
            $this->Set(ucfirst($key), $value);
        }
    }

    public function RedirectAfterAction(string $ref, string $code)
    {
        // Auch nach Storno/Ablehnung zurück in die Akte: dort greift der Storno-Schnappschuss
        // (zhl_cancelled_booking) und zeigt die Buchung als storniert — die Aktion ist damit belegt.
        $this->Redirect('zhl-buchung-admin.php?ref=' . urlencode($ref) . '&erledigt=' . urlencode($code));
    }

    public function RedirectToList(string $code)
    {
        $this->Redirect('zhl-medienmanager-ausleihen.php?erledigt=' . urlencode($code));
    }
}
