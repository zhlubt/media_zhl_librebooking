<?php

require_once(ROOT_DIR . 'Pages/Page.php');
require_once(ROOT_DIR . 'Pages/Authentication/ILoginBasePage.php');
require_once(ROOT_DIR . 'Presenters/Authentication/LoginRedirector.php');
require_once(ROOT_DIR . 'lib/Application/Authentication/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlPasswordPolicy.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlPasswordUpgrade.php');
require_once(ROOT_DIR . 'Web/zhl-audit-lib.php');

/**
 * ZHL: Pflicht-Passwortwechsel nach dem Login (siehe ZhlWebAuthentication).
 *
 * Erreichbar nur mit dem Sitzungszustand aus ZhlPasswordUpgrade, also direkt nachdem sich jemand mit
 * korrektem, aber zu schwachem Passwort ausgewiesen hat. Bewusst keine SecurePage: bis zum neuen
 * Passwort gibt es keine Anmeldesitzung. Nach dem Speichern wird regulär angemeldet und wie beim
 * normalen Login weitergeleitet.
 */
class ZhlPasswordUpgradePage extends Page implements ILoginBasePage
{
    private const FIELD_NEW = 'zhlNewPassword';
    private const FIELD_REPEAT = 'zhlNewPasswordRepeat';
    private const FIELD_NONCE = 'zhlNonce';

    /** @var string */
    private $resumeUrl = '';

    public function __construct()
    {
        parent::__construct('ChangePassword');
    }

    public function PageLoad()
    {
        $state = ZhlPasswordUpgrade::Current();
        if ($state === null) {
            // Schon angemeldet (z. B. Zurück-Taste nach dem Speichern): kein Hinweis, einfach weiter.
            if ($this->server->GetUserSession()->IsLoggedIn()) {
                LoginRedirector::Redirect(page: $this, resumeUrl: $this->GetResumeUrl());
                return;
            }
            $this->Redirect(Pages::LOGIN . '?pwfrist=1');
            return;
        }
        $this->resumeUrl = $state['resume'];

        $errors = [];
        if ($this->IsPostBack()) {
            $errors = $this->Save($state);
            if (!$errors) {
                return; // Save() hat angemeldet und weitergeleitet
            }
            if (!ZhlPasswordUpgrade::CountAttempt()) {
                $this->Redirect(Pages::LOGIN . '?pwfrist=1');
                return;
            }
            $state = ZhlPasswordUpgrade::Current();
        }

        $rules = ZhlPasswordPolicy::Describe();
        $this->Set('Email', $state['email']);
        $this->Set('Nonce', $state['nonce']);
        $this->Set('Errors', $errors);
        $this->Set('RulesDe', $rules['de']);
        $this->Set('RulesEn', $rules['en']);
        $this->Set('MinLength', ZhlPasswordPolicy::MinLength());
        $this->Display('zhl-passwort-neu.tpl');
    }

    /**
     * @return array<int, array{de:string, en:string}> Fehler; leer = gespeichert, angemeldet, weitergeleitet
     */
    private function Save(array $state): array
    {
        $nonce = (string)$this->GetRawForm(self::FIELD_NONCE);
        if (!hash_equals($state['nonce'], $nonce)) {
            return [['de' => 'Die Seite ist abgelaufen. Bitte noch einmal versuchen.', 'en' => 'This page has expired. Please try again.']];
        }

        $new = (string)$this->GetRawForm(self::FIELD_NEW);
        $repeat = (string)$this->GetRawForm(self::FIELD_REPEAT);
        if ($new !== $repeat) {
            return [['de' => 'Die beiden Eingaben stimmen nicht überein.', 'en' => 'The two entries do not match.']];
        }
        if (!ZhlPasswordPolicy::IsCompliant($new)) {
            return [['de' => 'Das neue Passwort erfüllt die Regeln unten noch nicht.', 'en' => 'The new password does not meet the rules below yet.']];
        }

        $userRepository = new UserRepository();
        $user = $userRepository->LoadById((int)$state['user_id']);
        if (!$user instanceof User || $user instanceof NullUser || (int)$user->Id() <= 0) {
            ZhlPasswordUpgrade::End();
            $this->Redirect(Pages::LOGIN);
            return [];
        }

        $sameAsOld = new PasswordValidator($new, $user);
        $sameAsOld->Validate();
        if ($sameAsOld->IsValid()) {
            return [['de' => 'Bitte ein anderes Passwort als das bisherige wählen.', 'en' => 'Please choose a password different from your current one.']];
        }

        $encrypted = (new PasswordEncryption())->EncryptPassword($new);
        $user->ChangePassword($encrypted->EncryptedPassword(), $encrypted->Salt());
        $userRepository->Update($user);
        ZhlPasswordUpgrade::End();

        zhl_audit_log([
            'action' => 'password.upgrade',
            'actor_user_id' => (int)$user->Id(),
            'actor_name' => $user->FullName(),
            'entity_type' => 'user',
            'entity_id' => (string)$user->Id(),
            'detail' => 'Passwort beim Login erneuert (alte Regeln nicht mehr erfuellt)',
        ]);

        $authentication = new WebAuthentication(PluginManager::Instance()->LoadAuthentication(), $this->server);
        $authentication->Login($state['email'], new WebLoginContext(new LoginData(language: Resources::GetInstance()->CurrentLanguage)));
        LoginRedirector::Redirect(page: $this, resumeUrl: $this->GetResumeUrl());
        return [];
    }

    public function GetResumeUrl()
    {
        return $this->resumeUrl;
    }
}
