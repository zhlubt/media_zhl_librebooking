<?php

require_once(ROOT_DIR . 'lib/Application/Authentication/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlPasswordPolicy.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlPasswordUpgrade.php');

/**
 * ZHL: WebAuthentication mit Passwort-Erneuerung beim Login.
 *
 * Nur hier liegt das eingegebene Passwort im Klartext vor. Ist es korrekt, erfüllt aber die aktuellen
 * Regeln nicht (Konten aus der Zeit vor LibreBooking 7.1, temporäre Passwörter aus "Passwort
 * vergessen", von Admins gesetzte Passwörter), wird NICHT angemeldet: Login() leitet auf
 * zhl-passwort-neu.php um, die Anmeldung folgt erst mit dem neuen Passwort.
 *
 * Eingehängt über ZhlLoginPage (Konstruktor-Parameter des nativen LoginPresenter), keine Core-Datei
 * geändert. Gilt damit für Web/index.php und Web/zhl-login.php.
 */
class ZhlWebAuthentication extends WebAuthentication
{
    /** @var string|null Login-Kennung, deren Passwort eben korrekt, aber zu schwach war */
    private $weakLogin = null;

    /** @var ILoginBasePage */
    private $page;

    public function __construct(IAuthentication $authentication, ILoginBasePage $page, $server = null)
    {
        parent::__construct($authentication, $server);
        $this->page = $page;
    }

    public function Validate($username, $password)
    {
        $this->weakLogin = null;
        $valid = parent::Validate($username, $password);
        if ($valid && !ZhlPasswordPolicy::IsCompliant((string)$password)) {
            $this->weakLogin = strtolower(trim((string)$username));
        }
        return $valid;
    }

    public function Login($username, $loginContext)
    {
        if ($this->weakLogin === null || $this->weakLogin !== strtolower(trim((string)$username))) {
            parent::Login($username, $loginContext);
            return;
        }

        $user = (new UserRepository())->LoadByUsername($this->weakLogin);
        if (!$user instanceof User || $user instanceof NullUser || (int)$user->Id() <= 0) {
            // Sollte nach erfolgreicher Prüfung nicht vorkommen; dann lieber normal anmelden als aussperren.
            Log::Error('ZhlWebAuthentication: Nutzer %s nach Validate nicht ladbar', $this->weakLogin);
            parent::Login($username, $loginContext);
            return;
        }

        ZhlPasswordUpgrade::Begin((int)$user->Id(), (string)$user->EmailAddress(), $this->page->GetResumeUrl());
        Log::Debug('Passwort von Nutzer %s erfuellt die Regeln nicht, Wechsel erzwungen', $user->Id());
        $this->page->Redirect(ZhlPasswordUpgrade::PAGE);
    }
}
