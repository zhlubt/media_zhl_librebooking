<?php

require_once(ROOT_DIR . 'Pages/ZhlBundleBookPage.php');
require_once(ROOT_DIR . 'Presenters/ZhlPaketBookPresenter.php');

/**
 * ZHL — „Eigenes Paket" (11/2026): Geräte aus dem Korb der Geräteübersicht in EINER Reservierung.
 *
 * Erbt Seiten- und Terminlogik von [[ZhlBundleBookPage]] und nutzt dessen Template; der Presenter
 * baut die Positionen aus dem Korb (pos[<resource_id>]=<Anzahl>).
 */
class ZhlPaketBookPage extends ZhlBundleBookPage
{
    public function __construct()
    {
        parent::__construct('ZhlTitlePaketBook');
        $this->presenter = new ZhlPaketBookPresenter($this);
    }

    /**
     * Das Bundle-Formular muss auf DIESE Seite zurückposten und den Korb mittragen — sonst wüsste
     * der Presenter beim Absenden bzw. beim Blättern im Kalender nicht mehr, worum es ging.
     */
    public function BindBundle(array $vm)
    {
        $extra = $this->presenter->CartFields();
        $query = '';
        foreach ($extra as $k => $v) {
            $query .= '&' . rawurlencode($k) . '=' . rawurlencode($v);
        }
        $vm['subtitle'] = 'Dein selbst zusammengestelltes Paket. Wähle den <strong>Zeitraum</strong>: Alle Geräte werden in '
            . '<strong>einer Reservierung</strong> gebucht, mit einem Abholtermin und einer Rückgabe.';
        $vm['formAction'] = 'zhl-paket-book.php';
        $vm['backLink'] = 'zhl-dashboard.php';
        $vm['backLabel'] = 'zurück zur Geräteübersicht (Paket ändern)';
        $vm['extraFields'] = $extra;
        $vm['extraQuery'] = $query;
        parent::BindBundle($vm);
    }

    public function BindSuccess(array $vm)
    {
        $vm['successTitle'] = 'Paket gebucht';
        $vm['successSub'] = 'Alle Geräte stehen in EINER Reservierung: ein Abholtermin, eine Rückgabe.';
        $vm['successMoreLink'] = 'zhl-dashboard.php';
        $vm['successMoreLabel'] = 'Weitere Geräte buchen';
        $vm['clearPaket'] = true;
        parent::BindSuccess($vm);
    }

    public function RedirectToDashboard()
    {
        // Leerer oder ungültiger Korb → zurück in die Geräteübersicht.
        $this->Redirect('zhl-dashboard.php');
    }

    public function RedirectToSuccess(string $query)
    {
        $this->Redirect('zhl-paket-book.php?' . $query);
    }
}
