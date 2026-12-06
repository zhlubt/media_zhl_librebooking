<?php
/**
 * ZHL: Login-Seite im ZHL-Studio-Look.
 *
 * Dockt upgrade-sicher an LibreBookings Login an: erbt die komplette
 * Authentifizierungs-Logik von LoginPage und tauscht nur das Template.
 * Keine Core-Datei wird verändert. Aufruf über Web/zhl-login.php.
 */

require_once(ROOT_DIR . 'Pages/LoginPage.php');
require_once(ROOT_DIR . 'Presenters/LoginPresenter.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlWebAuthentication.php');

class ZhlLoginPage extends LoginPage
{
    public function __construct()
    {
        parent::__construct();
        // Gleicher Presenter, aber mit ZhlWebAuthentication: korrektes, zu schwaches Passwort führt zum
        // Pflichtwechsel (zhl-passwort-neu.php) statt zur Anmeldung.
        $this->presenter = new LoginPresenter(
            $this,
            new ZhlWebAuthentication(PluginManager::Instance()->LoadAuthentication(), $this, ServiceLocator::GetServer())
        );
    }

    public function PageLoad()
    {
        // Presenter füllt alle Login-Variablen (Prompts, Register-/Reset-URL, Fehler).
        $this->presenter->PageLoad();
        // Vom Aktivierungslink umgeleitet (Token bereits verbraucht, z. B. Outlook-Vorab-Abruf):
        // freundlicher Hinweis statt Fehlerseite. Siehe Pages/ZhlActivationPage.php.
        $this->Set('ReactivatedNotice', isset($_GET['reaktiviert']) && $_GET['reaktiviert'] === '1');
        // Frist für den Passwortwechsel abgelaufen oder zu viele Fehlversuche (ZhlPasswordUpgradePage).
        $this->Set('PasswordUpgradeExpired', isset($_GET['pwfrist']) && $_GET['pwfrist'] === '1');
        $this->Display('zhl-login.tpl');
    }
}
