<?php

/**
 * ZHL: Zustand "Passwort muss erneuert werden" zwischen Login und Wechselseite.
 *
 * Wer sich mit korrektem, aber nach den aktuellen Regeln zu schwachem Passwort anmeldet, bekommt
 * KEINE Anmeldesitzung. Stattdessen merkt sich die PHP-Sitzung für 15 Minuten, wer sich gerade
 * ausgewiesen hat; zhl-passwort-neu.php setzt damit das neue Passwort und meldet erst dann an.
 * Kein Token in der URL, keine eigene Tabelle. Läuft die Frist ab, beginnt man wieder beim Login.
 */
class ZhlPasswordUpgrade
{
    private const SESSION_KEY = 'zhl_password_upgrade';
    public const LIFETIME_SECONDS = 900;
    public const MAX_ATTEMPTS = 10;
    public const PAGE = 'zhl-passwort-neu.php';

    public static function Begin(int $userId, string $email, ?string $resumeUrl): void
    {
        ServiceLocator::GetServer()->SetSession(self::SESSION_KEY, [
            'user_id' => $userId,
            'email' => $email,
            'resume' => (string)$resumeUrl,
            'expires' => time() + self::LIFETIME_SECONDS,
            'nonce' => bin2hex(random_bytes(16)),
            'attempts' => 0,
        ]);
    }

    /** @return array{user_id:int,email:string,resume:string,expires:int,nonce:string,attempts:int}|null */
    public static function Current(): ?array
    {
        $state = ServiceLocator::GetServer()->GetSession(self::SESSION_KEY);
        if (!is_array($state) || empty($state['user_id']) || (int)($state['expires'] ?? 0) < time()) {
            self::End();
            return null;
        }
        return $state;
    }

    /** Zählt einen Fehlversuch; true, solange noch Versuche übrig sind. */
    public static function CountAttempt(): bool
    {
        $state = self::Current();
        if ($state === null) {
            return false;
        }
        $state['attempts'] = (int)$state['attempts'] + 1;
        if ($state['attempts'] >= self::MAX_ATTEMPTS) {
            self::End();
            return false;
        }
        ServiceLocator::GetServer()->SetSession(self::SESSION_KEY, $state);
        return true;
    }

    public static function End(): void
    {
        ServiceLocator::GetServer()->SetSession(self::SESSION_KEY, null);
    }
}
