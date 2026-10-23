<?php

require_once(ROOT_DIR . 'lib/Common/Validators/namespace.php');

/**
 * ZHL: Passwortregeln an EINER Stelle.
 *
 * Prüft über den nativen PasswordComplexityValidator (liest password.* aus der Config) und baut den
 * Hinweistext aus denselben Werten. So können Formular-Hinweis und tatsächliche Prüfung nicht
 * auseinanderlaufen. Seit LibreBooking 7.1 gelten standardmäßig 8 Zeichen, eine Ziffer, Groß- und
 * Kleinbuchstaben und ein Sonderzeichen (Paul-Entscheid 23.10.2026: neue Regeln übernehmen).
 */
class ZhlPasswordPolicy
{
    public static function IsCompliant(string $password): bool
    {
        $validator = new PasswordComplexityValidator($password);
        $validator->Validate();
        return $validator->IsValid();
    }

    /** Mindestlänge wie im nativen Validator (leer → 6). */
    public static function MinLength(): int
    {
        $length = (int)Configuration::Instance()->GetKey(ConfigKeys::PASSWORD_MINIMUM_LENGTH, new IntConverter());
        return $length > 0 ? $length : 6;
    }

    /**
     * Regeltext für Hinweise und Fehlermeldungen.
     * @return array{de:string, en:string}
     */
    public static function Describe(): array
    {
        $config = Configuration::Instance();
        $numbers = (int)$config->GetKey(ConfigKeys::PASSWORD_MINIMUM_NUMBERS, new IntConverter());
        $special = (int)$config->GetKey(ConfigKeys::PASSWORD_MINIMUM_SPECIALCHAR, new IntConverter());
        $case = (bool)$config->GetKey(ConfigKeys::PASSWORD_UPPER_AND_LOWER, new BooleanConverter());

        $de = [];
        $en = [];
        if ($case) {
            $de[] = 'Groß- und Kleinbuchstaben';
            $en[] = 'upper and lower case letters';
        }
        if ($numbers > 0) {
            $de[] = $numbers === 1 ? 'mindestens eine Ziffer' : "mindestens $numbers Ziffern";
            $en[] = $numbers === 1 ? 'at least one digit' : "at least $numbers digits";
        }
        if ($special > 0) {
            $de[] = $special === 1 ? 'mindestens ein Sonderzeichen (z. B. ! ? # %)' : "mindestens $special Sonderzeichen (z. B. ! ? # %)";
            $en[] = $special === 1 ? 'at least one special character (e.g. ! ? # %)' : "at least $special special characters (e.g. ! ? # %)";
        }

        $length = self::MinLength();
        return [
            'de' => "Mindestens $length Zeichen" . ($de ? ', darunter ' . self::Join($de, 'und') : '') . '.',
            'en' => "At least $length characters" . ($en ? ', including ' . self::Join($en, 'and') : '') . '.',
        ];
    }

    private static function Join(array $parts, string $and): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }
        $last = array_pop($parts);
        return implode(', ', $parts) . " $and $last";
    }
}
