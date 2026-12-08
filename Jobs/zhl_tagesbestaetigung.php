<?php

/**
 * ZHL: Tagesbestätigung der Übergaben (Migration 041, Paul 08.12.2026).
 *
 * Montag bis Freitag ab 16:00 Europe/Berlin, einmal pro Tag:
 *   1. Zertifikate aus erfolgreichen Ausleihen nachziehen (auch Rückgaben, die auf anderem Weg
 *      erledigt wurden: Rückgaben-Seite, Ablage-Prüfung, Checkliste, „Ausleihe beenden").
 *   2. Je Person mit offenen Übergaben eine Mail an diese Person, CC an das Team-Postfach
 *      (zhl_settings.self_return_notify_email, sonst zhlmedien@). Punkte ohne bekannte Person oder
 *      Adresse gehen direkt an das Team-Postfach. Nichts offen = keine Mail.
 *
 * Läuft über den ZHL-Cron-Runner (Web/zhl-cron.php). CLI-only (JobCop). Manuell testbar:
 *   php -f Jobs/zhl_tagesbestaetigung.php -- --dry               (zeigt, was ginge, schreibt und sendet nichts)
 *   php -f Jobs/zhl_tagesbestaetigung.php -- --dry --now=2026-12-11T16:00   (Vorschau für einen Zeitpunkt, Ortszeit)
 *   php -f Jobs/zhl_tagesbestaetigung.php -- --dry --html=/tmp/vorschau        (zusätzlich je Mail eine HTML-Datei)
 *   php -f Jobs/zhl_tagesbestaetigung.php -- --force             (sofort, an die echten Empfänger)
 *   php -f Jobs/zhl_tagesbestaetigung.php -- --force --to=me@x   (sofort, alle Mails nur an eine Test-Adresse)
 * --force und --dry umgehen Wochentag/Uhrzeit/Tagesmarker und setzen den Tagesmarker NICHT.
 */

define('ROOT_DIR', __DIR__ . '/../');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'Jobs/JobCop.php');
require_once(ROOT_DIR . 'lib/Email/namespace.php');
require_once(ROOT_DIR . 'Web/zhl-return-lib.php');
require_once(ROOT_DIR . 'Presenters/ZhlTagesbestaetigungEmail.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlCertPermission.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTagesbestaetigung.php');

JobCop::EnsureCommandLine();

/** Werktags ab dieser Uhrzeit (HHMM, Europe/Berlin). Paul: „da sind die meisten Übergaben abgeschlossen". */
const SEND_FROM_HHMM = 1600;
const LAST_WEEKDAY = 5;

$argv = $_SERVER['argv'] ?? [];
$force = in_array('--force', $argv, true);
$dry = in_array('--dry', $argv, true);
$toOverride = null;
$htmlDir = null;
$nowArg = 'now';
foreach ($argv as $a) {
    if (strpos($a, '--to=') === 0 && filter_var(substr($a, 5), FILTER_VALIDATE_EMAIL)) {
        $toOverride = substr($a, 5);
    }
    if (strpos($a, '--html=') === 0 && is_dir(substr($a, 7))) {
        $htmlDir = rtrim(substr($a, 7), '/');
    }
    // Nur zusammen mit --dry: Vorschau für einen anderen Zeitpunkt.
    if (strpos($a, '--now=') === 0 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', substr($a, 6))) {
        $nowArg = substr($a, 6);
    }
}
if (!$dry) {
    $nowArg = 'now';
}

$now = new DateTimeImmutable($nowArg, new DateTimeZone('Europe/Berlin'));
$nowUtc = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$today = $now->format('Y-m-d');
echo 'zhl_tagesbestaetigung ' . $now->format('Y-m-d H:i') . " (Europe/Berlin)\n";

$pdo = zhl_handover_db();
if (ZhlTagesbestaetigung::Cutoff($pdo) === null) {
    echo "skip: Migration 041 fehlt (kein Stichtag)\n";
    return;
}
if (!$force && !$dry) {
    if ((int)$now->format('N') > LAST_WEEKDAY || (int)$now->format('Hi') < SEND_FROM_HHMM) {
        echo "skip: nicht Mo-Fr ab 16:00\n";
        return;
    }
    if (zhl_return_setting(ZhlTagesbestaetigung::SETTING_MAIL_LAST) === $today) {
        echo "skip: heute bereits erledigt\n";
        return;
    }
}

// 1. Zertifikate
try {
    $c = ZhlTagesbestaetigung::GrantForLoans($pdo, $dry, null, $nowUtc);
    echo 'certs: ' . $c['candidates'] . ' Vermerke, ' . ($dry ? 'nicht geschrieben' : $c['granted'] . ' vergeben') . "\n";
} catch (Throwable $e) {
    echo 'certs: FEHLER ' . $e->getMessage() . "\n";
}
// Buchungsrecht für alle gültigen Zertifikate nachziehen (Reparaturpfad, falls es nach einer
// Bestätigung nicht geklappt hat). Idempotent.
if (!$dry) {
    try {
        ZhlCertPermission::EnsureBookablePdo($pdo);
    } catch (Throwable $e) {
        echo 'permissions: FEHLER ' . $e->getMessage() . "\n";
    }
}

// 2. Mails
$items = ZhlTagesbestaetigung::OpenItems($pdo, $nowUtc);
$members = ZhlTagesbestaetigung::Members($pdo);
$groups = ZhlTagesbestaetigung::GroupByRecipient($items, $members);
$team = zhl_return_notify_email();
$base = zhl_return_base_url();
$emailEnabled = Configuration::Instance()->GetKey(ConfigKeys::EMAIL_ENABLED, new BooleanConverter());
if (!$emailEnabled && !$dry) {
    echo "abort: E-Mail-Versand ist deaktiviert (EMAIL_ENABLED)\n";
    return;
}

// Tagesmarker VOR dem Versand atomar setzen: überlappen sich zwei Cron-Läufe, versendet nur einer
// (Codex 08.12.2026). Scheitert ein Versand, stehen die Punkte morgen wieder in der Mail.
if (!$force && !$dry && !zhl_tb_claim_day($pdo, $today)) {
    echo "skip: heute bereits erledigt (paralleler Lauf)\n";
    return;
}

$sent = 0;
foreach ($groups as $email => $g) {
    $staffIds = array_values(array_unique(array_map(static fn(array $it): int => (int)$it['staffId'], $g['items'])));
    $personal = $email !== '' && strcasecmp($email, $team) !== 0;
    $fuer = $personal && count($staffIds) === 1 ? $staffIds[0] : null;
    $link = $base . 'zhl-bestaetigung.php' . ($fuer !== null ? '?fuer=' . $fuer : '');
    $subject = 'Bitte bestätigen: ' . count($g['items']) . ' Übergabe' . (count($g['items']) === 1 ? '' : 'n') . ' in der Medienausleihe';
    $subtitle = 'Stand ' . $now->format('d.m.Y, H:i') . ' Uhr';
    $html = ZhlTagesbestaetigungEmail::Render($subject, $subtitle,
        ZhlTagesbestaetigung::MailHtml($g['items'], $g['name'], $base, $fuer, $members, $now->getTimezone()->getName()), $personal);
    if ($dry) {
        echo '--- an ' . ($personal ? $email . ', CC ' . $team : $team) . ': ' . $subject . "\n"
            . zhl_tb_mail_text($g['items'], $g['name'], $link, $members) . "\n";
        if ($htmlDir !== null) {
            $file = $htmlDir . '/tagesbestaetigung_' . ($email !== '' ? preg_replace('/[^a-z0-9]+/', '_', $email) : 'team') . '.html';
            file_put_contents($file, $html);
            echo "    HTML: $file\n";
        }
        continue;
    }
    if ($toOverride !== null) {
        $to = [new EmailAddress($toOverride)];
        $cc = [];
    } elseif ($email === '' || strcasecmp($email, $team) === 0) {
        $to = [new EmailAddress($team, 'ZHL Medien')];
        $cc = [];
    } else {
        $to = [new EmailAddress($email, $g['name'])];
        $cc = [new EmailAddress($team, 'ZHL Medien')];
    }
    try {
        ServiceLocator::GetEmailService()->Send(new ZhlTagesbestaetigungEmail($to, $cc, $subject, $subtitle,
            ZhlTagesbestaetigung::MailHtml($g['items'], $g['name'], $base, $fuer, $members, $now->getTimezone()->getName()),
            $personal));
        $sent++;
    } catch (Throwable $e) {
        echo 'mail: FEHLER ' . $e->getMessage() . "\n";
    }
}

echo empty($groups) ? "ok: nichts offen\n" : 'sent: ' . $sent . ' Mail(s), ' . count($items) . " Punkt(e)\n";

/** Tagesmarker setzen, wenn er noch nicht auf heute steht. true = dieser Lauf hat den Tag. */
function zhl_tb_claim_day(PDO $pdo, string $today): bool
{
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT IGNORE INTO zhl_settings (k, v, updated_at) VALUES (?, ?, ?)')
        ->execute([ZhlTagesbestaetigung::SETTING_MAIL_LAST, '', $now]);
    $st = $pdo->prepare('UPDATE zhl_settings SET v = ?, updated_at = ? WHERE k = ? AND v <> ?');
    $st->execute([$today, $now, ZhlTagesbestaetigung::SETTING_MAIL_LAST, $today]);
    return $st->rowCount() === 1;
}

/**
 * Mailtext: offene Punkte nach Tag, „fehlt" zuerst.
 *
 * @param array<int,array<string,mixed>> $items
 * @param array<int,array{name:?string,email:?string}> $members
 */
function zhl_tb_mail_text(array $items, string $name, string $link, array $members): string
{
    $first = trim(explode(' ', $name)[0] ?? '');
    $lines = [
        $first !== '' ? 'Hallo ' . $first . ',' : 'Hallo,',
        '',
        'bitte kurz bestätigen, was bei diesen Übergaben passiert ist. Ein Klick je Punkt genügt:',
        $link,
        '',
    ];
    $missing = array_filter($items, static fn(array $it): bool => !empty($it['missing']));
    $open = array_filter($items, static fn(array $it): bool => empty($it['missing']));
    if (!empty($missing)) {
        $lines[] = 'Fehlt noch:';
        foreach ($missing as $it) {
            $lines[] = zhl_tb_mail_line($it, $members);
        }
        $lines[] = '';
    }
    $day = '';
    foreach ($open as $it) {
        $d = zhl_return_fmt_local((string)$it['dueUtc'], 'd.m.Y');
        if ($d !== $day) {
            $lines[] = ($day === '' ? '' : "\n") . $d . ':';
            $day = $d;
        }
        $lines[] = zhl_tb_mail_line($it, $members);
    }
    $lines[] = '';
    $lines[] = 'Ausgabe: persönlich übergeben, vor die Tür gestellt, nur einen Teil mitgenommen oder nicht abgeholt.';
    $lines[] = 'Rückgabe: zurück oder fehlt. Einführung: gemacht, ausgefallen oder nicht nötig.';
    $lines[] = 'Offene Punkte stehen morgen wieder in der Mail.';
    return implode("\n", $lines);
}

/** @param array<int,array{name:?string,email:?string}> $members */
function zhl_tb_mail_line(array $it, array $members): string
{
    $kind = ZhlTagesbestaetigung::KIND_LABELS[(string)$it['kind']] ?? (string)$it['kind'];
    $parts = [
        (!empty($it['timed']) ? zhl_return_fmt_local((string)$it['dueUtc'], 'H:i') . ' ' . $kind : $kind . ' ohne Termin'),
        $it['ownerName'] !== '' ? (string)$it['ownerName'] : 'unbekannt',
        (string)$it['devices'],
    ];
    if ((string)$it['title'] !== '') {
        $parts[] = (string)$it['title'];
    }
    if ((int)$it['staffId'] > 0 && !empty($members[(int)$it['staffId']]['name'])) {
        $parts[] = 'Termin bei ' . $members[(int)$it['staffId']]['name'];
    }
    return '• ' . implode(' · ', array_filter($parts, static fn(string $p): bool => $p !== ''));
}
