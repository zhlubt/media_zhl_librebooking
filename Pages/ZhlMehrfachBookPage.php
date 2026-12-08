<?php

require_once(ROOT_DIR . 'Pages/ZhlBundleBookPage.php');
require_once(ROOT_DIR . 'Presenters/ZhlMehrfachBookPresenter.php');

interface IZhlMehrfachBookPage extends IZhlBundleBookPage
{
    /** Auswahlschritt: Geräte-Typ, Anzahl, Modellwahl. */
    public function BindChooser(array $vm);
}

/**
 * ZHL — „Mehrere Geräte desselben Typs" (Weg 2, 08/2026).
 *
 * Erbt Seiten- und Terminlogik von [[ZhlBundleBookPage]]; nur das Template und der Auswahlschritt
 * sind eigen. Der Presenter synthetisiert die Bundle-Position aus Typ/Anzahl/Modell.
 */
class ZhlMehrfachBookPage extends ZhlBundleBookPage implements IZhlMehrfachBookPage
{
    public function __construct()
    {
        parent::__construct('ZhlTitleMehrfachBook');
        $this->presenter = new ZhlMehrfachBookPresenter($this);
    }

    protected function TemplateName(): string
    {
        return 'zhl-mehrfach-book.tpl';
    }

    /**
     * Das wiederverwendete Bundle-Formular muss auf DIESE Seite zurückposten und die Auswahl
     * (Typ/Anzahl/Modell) mittragen — sonst wüsste der Presenter beim Absenden nicht mehr,
     * worum es ging.
     */
    public function BindBundle(array $vm)
    {
        $extra = [];
        foreach (['typ', 'anzahl', 'modell'] as $k) {
            $v = $_REQUEST[$k] ?? null;
            if ($v !== null && !is_array($v) && trim((string)$v) !== '') {
                $extra[$k] = (string)$v;
            }
        }
        $query = '';
        foreach ($extra as $k => $v) {
            $query .= '&' . rawurlencode($k) . '=' . rawurlencode($v);
        }
        $vm['subtitle'] = 'Wähle den <strong>Zeitraum</strong>. Alle Geräte werden in <strong>einer Reservierung</strong> '
            . 'gebucht — ein Abholtermin, eine Rückgabe, eine Genehmigung. Welche Einheiten du bekommst, '
            . 'steht unten, sobald ein Zeitraum gewählt ist.';
        $vm['formAction'] = 'zhl-mehrfach-book.php';
        $vm['backLink'] = 'zhl-mehrfach-book.php';
        $vm['backLabel'] = 'andere Auswahl treffen';
        $vm['extraFields'] = $extra;
        $vm['extraQuery'] = $query;
        parent::BindBundle($vm);
    }

    public function BindSuccess(array $vm)
    {
        $vm['successTitle'] = 'Geräte gebucht';
        $vm['successSub'] = 'Alle Geräte stehen in EINER Reservierung — ein Abholtermin, eine Rückgabe.';
        $vm['successMoreLink'] = 'zhl-mehrfach-book.php';
        $vm['successMoreLabel'] = 'Weitere Geräte buchen';
        parent::BindSuccess($vm);
    }

    public function BindChooser(array $vm)
    {
        foreach ($vm as $key => $value) {
            $this->Set(ucfirst($key), $value);
        }
        $this->Set('Mode', 'chooser');
        $this->Set('HideNavBar', false);
        $this->Display($this->TemplateName());
    }

    public function RedirectToDashboard()
    {
        // Ohne gültige Auswahl zurück auf den Auswahlschritt statt in den Bundle-Assistenten.
        $this->Redirect('zhl-mehrfach-book.php');
    }

    public function RedirectToSuccess(string $query)
    {
        $this->Redirect('zhl-mehrfach-book.php?' . $query);
    }
}
