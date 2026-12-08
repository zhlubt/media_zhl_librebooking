<?php

require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(ROOT_DIR . 'Presenters/ZhlBundleBookPresenter.php');

/**
 * ZHL Bundle-Buchung (SPEC-BUNDLE-BOOKING). SecurePage — KEIN HideNavBar (zeigt die grüne ZHL-Chrome).
 * GET = Bundle-Formular (Kalender + Alternativen + After-Phase + Packliste). POST = ein/zwei native
 * Reservierungen über die ZhlReservationFacade (Multi-Resource). CSRF + Post-Redirect-Get.
 */
class ZhlBundleBookPage extends SecurePage implements IZhlBundleBookPage
{
    protected $presenter;

    /** @param string $titleKey Seitentitel (Sprachschlüssel); Mehrfach- und Paketbuchung geben ihren eigenen mit. */
    public function __construct(string $titleKey = 'ZhlTitleBundleBook')
    {
        parent::__construct($titleKey);
        $this->presenter = new ZhlBundleBookPresenter($this);
    }

    public function PageLoad()
    {
        $user = ServiceLocator::GetServer()->GetUserSession();
        if ($this->IsPost()) {
            $this->EnforceCSRFCheck();
            $this->presenter->HandlePost($user);
            return;
        }
        // AJAX: Abhol-/Einführungstermine zum gewählten Aufnahme-Start nachladen (ohne Reload → Formularzustand bleibt).
        if (isset($_GET['ajax']) && $_GET['ajax'] === 'slots') {
            $this->presenter->AjaxSlots($user);
            return;
        }
        // AJAX: Monats-Kalender blättern, ohne die Auswahl zu verlieren (monatsübergreifender Zeitraum).
        if (isset($_GET['ajax']) && $_GET['ajax'] === 'month') {
            $this->presenter->AjaxMonth($user);
            return;
        }
        $this->presenter->PageLoad($user);
    }

    /** Template dieser Seite — [[ZhlMehrfachBookPage]] setzt ein eigenes davor. */
    protected function TemplateName(): string
    {
        return 'zhl-bundle-book.tpl';
    }

    public function BindBundle(array $vm)
    {
        foreach ($vm as $key => $value) {
            $this->Set(ucfirst($key), $value);
        }
        $this->Set('Mode', 'form');
        $this->Set('HideNavBar', false);
        $this->Display($this->TemplateName());
    }

    public function BindSuccess(array $vm)
    {
        foreach ($vm as $key => $value) {
            $this->Set(ucfirst($key), $value);
        }
        $this->Set('Mode', 'success');
        $this->Set('HideNavBar', false);
        $this->Display($this->TemplateName());
    }

    public function RedirectToDashboard()
    {
        $this->Redirect('zhl-assistant.php');
    }

    public function RedirectToSuccess(string $query)
    {
        $this->Redirect('zhl-bundle-book.php?' . $query);
    }

    /** Ein-Positions-Bundle → Weg 2 „mehrere Geräte desselben Typs" (Menge/Modell wählbar). */
    public function RedirectToMehrfach(string $typeLabel, int $quantity)
    {
        $this->Redirect('zhl-mehrfach-book.php?typ=' . rawurlencode($typeLabel)
            . '&anzahl=' . max(1, $quantity) . '&modell=gleich');
    }

    public function RedirectToResourceBooking(int $rid, int $sid)
    {
        $q = 'zhl-book.php?rid=' . $rid;
        if ($sid > 0) {
            $q .= '&sid=' . $sid;
        }
        $this->Redirect($q);
    }
}

interface IZhlBundleBookPage
{
    public function BindBundle(array $vm);
    public function BindSuccess(array $vm);
    public function RedirectToDashboard();
    public function RedirectToSuccess(string $query);
    public function RedirectToMehrfach(string $typeLabel, int $quantity);
    public function RedirectToResourceBooking(int $rid, int $sid);
}
