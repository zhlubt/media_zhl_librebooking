<?php

/**
 * ZHL: tägliche Erinnerung an ungeprüfte Abgaben am Ablageort (Migration 040, Paul 2026-12-06).
 *
 * Montag bis Freitag ab 07:30 Europe/Berlin, einmal pro Tag: liegt eine Abgabe seit mehr als
 * MIN_AGE_HOURS ungeprüft (Status offen oder teilweise), geht eine Sammelmail an das Team
 * (zhl_settings.self_return_notify_email + self_return_notify_extra). Nichts offen = keine Mail.
 *
 * Läuft über den ZHL-Cron-Runner (Web/zhl-cron.php). CLI-only (JobCop). Manuell testbar:
 *   php -f Jobs/zhl_ablage_erinnerung.php -- --force            (sofort, an das Team)
 *   php -f Jobs/zhl_ablage_erinnerung.php -- --force --to=me@x  (sofort, an eine Test-Adresse)
 * --force umgeht Wochentag/Uhrzeit/Tagesmarker und setzt den Tagesmarker NICHT.
 */

define('ROOT_DIR', __DIR__ . '/../');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'Jobs/JobCop.php');
require_once(ROOT_DIR . 'lib/Email/namespace.php');
require_once(ROOT_DIR . 'Web/zhl-return-mail-lib.php');

JobCop::EnsureCommandLine();

/** Abgaben, die über Nacht liegen geblieben sind. */
const MIN_AGE_HOURS = 12;

$argv = $_SERVER['argv'] ?? [];
$force = in_array('--force', $argv, true);
$toOverride = null;
foreach ($argv as $a) {
    if (strpos($a, '--to=') === 0 && filter_var(substr($a, 5), FILTER_VALIDATE_EMAIL)) {
        $toOverride = substr($a, 5);
    }
}

$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
$today = $now->format('Y-m-d');
echo 'zhl_ablage_erinnerung ' . $now->format('Y-m-d H:i') . " (Europe/Berlin)\n";

if (!$force) {
    if ((int)$now->format('N') > 5 || (int)$now->format('Hi') < 730) {
        echo "skip: nicht Mo-Fr ab 07:30\n";
        return;
    }
    if (zhl_return_setting('self_return_reminder_last') === $today) {
        echo "skip: heute bereits erledigt\n";
        return;
    }
}

$emailEnabled = Configuration::Instance()->GetKey(ConfigKeys::EMAIL_ENABLED, new BooleanConverter());
if (!$emailEnabled) {
    echo "abort: E-Mail-Versand ist deaktiviert (EMAIL_ENABLED)\n";
    return;
}

$n = zhl_return_send_reminder(MIN_AGE_HOURS, $toOverride);
if (!$force) {
    zhl_return_setting_set('self_return_reminder_last', $today);
}
echo $n > 0 ? "sent: $n Abgabe(n)\n" : "ok: nichts offen\n";
