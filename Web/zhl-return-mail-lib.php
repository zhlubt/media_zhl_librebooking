<?php
/**
 * ZHL Rückgabe am Ablageort: Mails (Team-Hinweis, Abgabe-Beleg, Bestätigung an die ausleihende
 * Person, tägliche Erinnerung). Setzt ein gebootstrapptes Framework voraus (EmailService,
 * EmailAddress, Configuration). Alle Funktionen sind best effort: ein Mailfehler kippt nie die
 * bereits gespeicherte Abgabe oder Prüfung.
 *
 * Der native EmailService kennt genau EINEN Anhang. Bei mehreren Fotos wird daraus eine Collage
 * (GD) gebaut; klappt das nicht (z. B. HEIC ohne Decoder), geht das erste Foto mit, und die Mail
 * nennt die Anzahl. Alle Fotos sieht das Team auf der Prüfseite.
 */

declare(strict_types=1);

require_once(__DIR__ . '/zhl-return-lib.php');

/** Höchstgröße eines Anhangs, darüber wird er weggelassen (Mailserver-Grenzen). */
const ZHL_RETURN_MAIL_MAX_ATTACHMENT = 12 * 1024 * 1024;

/** Kantenlänge einer Kachel in der Collage. */
const ZHL_RETURN_COLLAGE_TILE = 900;

/** Mail verschicken (Klartext im ZHL-Layout), optional mit einem Bild-Anhang. */
function zhl_return_mail_send(array $to, string $subject, string $text, ?array $attachment = null, ?string $lang = null): void
{
    if (empty($to)) {
        return;
    }
    try {
        require_once(dirname(__DIR__) . '/Presenters/ZhlTerminRequestEmail.php');
        $mail = new ZhlTerminRequestEmail($to, [], $subject, $text, $lang);
        if ($attachment !== null && $attachment['bytes'] !== '' && strlen($attachment['bytes']) <= ZHL_RETURN_MAIL_MAX_ATTACHMENT) {
            $mail->AddStringAttachment($attachment['bytes'], $attachment['name'], $attachment['mime']);
        }
        ServiceLocator::GetEmailService()->Send($mail);
    } catch (Throwable $e) {
        Log::Error('zhl_return_mail_send (%s): %s', $subject, $e);
    }
}

/**
 * Anhang für einen Vorgang: ein Foto direkt, mehrere als Collage.
 * @return array{bytes:string,name:string,mime:string}|null
 */
function zhl_return_photo_attachment(int $batchId): ?array
{
    $paths = [];
    foreach (zhl_return_batch_photos($batchId) as $p) {
        $abs = zhl_return_photo_abs_path((string)$p['photo_path']);
        if ($abs !== null) {
            $paths[] = $abs;
        }
    }
    if (empty($paths)) {
        return null;
    }
    if (count($paths) > 1) {
        $collage = zhl_return_build_collage($paths);
        if ($collage !== null) {
            return ['bytes' => $collage, 'name' => 'abgabe-' . $batchId . '-fotos.jpg', 'mime' => 'image/jpeg'];
        }
    }
    $bytes = (string)@file_get_contents($paths[0]);
    if ($bytes === '') {
        return null;
    }
    $ext = strtolower(pathinfo($paths[0], PATHINFO_EXTENSION)) ?: 'jpg';
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    return ['bytes' => $bytes, 'name' => 'abgabe-' . $batchId . '.' . $ext, 'mime' => $mime !== '' ? $mime : 'image/jpeg'];
}

/** Collage aus JPEG/PNG/WebP (zwei Spalten). null, wenn GD fehlt oder ein Bild nicht lesbar ist. */
function zhl_return_build_collage(array $absPaths): ?string
{
    if (!function_exists('imagecreatetruecolor')) {
        return null;
    }
    $images = [];
    foreach ($absPaths as $p) {
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($p);
        $img = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($p),
            'image/png' => @imagecreatefrompng($p),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($p) : false,
            default => false,
        };
        if ($img === false) {
            return null;
        }
        $images[] = $img;
    }
    $cols = 2;
    $tile = ZHL_RETURN_COLLAGE_TILE;
    $gap = 8;
    $rows = (int)ceil(count($images) / $cols);
    $canvas = imagecreatetruecolor($cols * $tile + ($cols - 1) * $gap, $rows * $tile + ($rows - 1) * $gap);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    foreach ($images as $i => $img) {
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min($tile / $w, $tile / $h);
        $nw = (int)round($w * $scale);
        $nh = (int)round($h * $scale);
        $x = ($i % $cols) * ($tile + $gap) + intdiv($tile - $nw, 2);
        $y = intdiv($i, $cols) * ($tile + $gap) + intdiv($tile - $nh, 2);
        imagecopyresampled($canvas, $img, $x, $y, 0, 0, $nw, $nh, $w, $h);
    }
    ob_start();
    imagejpeg($canvas, null, 82);
    $out = (string)ob_get_clean();
    return $out !== '' ? $out : null;
}

/** Gerätenamen eines Vorgangs (ohne verworfene Zeilen). */
function zhl_return_batch_device_names(array $rows, array $states = ['reported', 'confirmed', 'missing']): array
{
    $out = [];
    foreach ($rows as $r) {
        if (in_array($r['status'], $states, true)) {
            $out[] = (string)$r['resource_name'];
        }
    }
    return $out;
}

/** Hinweis an das Team: es liegt etwas am Ablageort. */
function zhl_return_notify_team(int $batchId): void
{
    $b = zhl_return_batch_get($batchId);
    if ($b === null) {
        return;
    }
    $rows = zhl_return_batch_rows($batchId);
    $photos = zhl_return_batch_photos($batchId);
    $loc = (string)($b['location_label'] ?? 'Ablageort');

    $lines = [
        'Am Ablageort „' . $loc . '" wurde etwas abgegeben. Bitte prüfen und zurückräumen.',
        '',
        'Zeitpunkt: ' . zhl_return_fmt_local((string)$b['reported_at']) . ' Uhr',
        'Abgabe-Nr.: ' . $batchId,
    ];
    if (!empty($rows)) {
        $lines[] = '';
        $lines[] = 'Angekreuzte Geräte (vermutete Buchung):';
        foreach ($rows as $r) {
            $who = ($r['owner_name'] ?? '') !== '' ? ' (' . $r['owner_name'] . ')' : ' (keine offene Buchung gefunden)';
            $lines[] = '  • ' . $r['resource_name'] . $who;
        }
    }
    if (($b['device_text'] ?? '') !== '') {
        $lines[] = '';
        $lines[] = 'Sonstiges laut Angabe: ' . $b['device_text'];
    }
    if (($b['note'] ?? '') !== '') {
        $lines[] = 'Notiz: ' . $b['note'];
    }
    $lines[] = '';
    if ((int)($b['user_id'] ?? 0) > 0) {
        $lines[] = 'Abgegeben mit Konto: ' . trim(($b['fname'] ?? '') . ' ' . ($b['lname'] ?? '')) . ' <' . ($b['user_email'] ?? '') . '>';
    } elseif (($b['receipt_email'] ?? '') !== '') {
        $lines[] = 'Beleg ging an: ' . $b['receipt_email'] . ' (Adresse nicht geprüft)';
    } else {
        $lines[] = 'Ohne Konto und ohne E-Mail-Adresse abgegeben.';
    }
    $lines[] = 'Fotos: ' . count($photos) . (count($photos) > 1 ? ' (als Collage angehängt)' : ' (angehängt)');
    $lines[] = '';
    $lines[] = 'Prüfen und bestätigen:';
    $lines[] = zhl_return_base_url() . 'zhl-ablage-pruefen.php?id=' . $batchId;
    $lines[] = '';
    $lines[] = 'Erst nach der Bestätigung gilt die Buchung als zurückgegeben und die ausleihende Person bekommt Bescheid.';

    $to = [];
    foreach (zhl_return_team_recipients() as $e) {
        $to[] = new EmailAddress($e, 'ZHL Medien');
    }
    zhl_return_mail_send($to, 'Abgabe am ' . $loc . ': bitte prüfen (Nr. ' . $batchId . ')',
        implode("\n", $lines), zhl_return_photo_attachment($batchId));
}

/** Abgabe-Beleg an die freiwillig angegebene Adresse (nur Gerätenamen, keine Buchungsdaten). */
function zhl_return_send_receipt(int $batchId): void
{
    $b = zhl_return_batch_get($batchId);
    if ($b === null || ($b['receipt_email'] ?? '') === '') {
        return;
    }
    $rows = zhl_return_batch_rows($batchId);
    $loc = (string)($b['location_label'] ?? 'Ablageort');
    $lines = [
        'Hallo,',
        '',
        'vielen Dank! Ihre Abgabe am Ablageort „' . $loc . '" ist bei uns eingegangen.',
        '',
        'Abgabe-Nr.: ' . $batchId,
        'Zeitpunkt:  ' . zhl_return_fmt_local((string)$b['reported_at']) . ' Uhr',
    ];
    $names = zhl_return_batch_device_names($rows);
    if (!empty($names)) {
        $lines[] = 'Geräte:';
        foreach ($names as $n) {
            $lines[] = '  • ' . $n;
        }
    }
    if (($b['device_text'] ?? '') !== '') {
        $lines[] = 'Ihre Angabe: ' . $b['device_text'];
    }
    $lines = array_merge($lines, [
        '',
        'Ihre Fotos sind als Nachweis angehängt.',
        '',
        'Wie geht es weiter? Das ZHL-Medienteam prüft die Abgabe und räumt alles zurück. Danach bekommt',
        'das Konto, das die Geräte ausgeliehen hat, eine Bestätigung, und die Ausleihe ist abgeschlossen.',
        'Bei Fragen antworten Sie einfach auf diese Mail.',
        '',
        'Viele Grüße',
        'Medienausleihe des ZHL',
    ]);
    zhl_return_mail_send([new EmailAddress((string)$b['receipt_email'])],
        'Abgabe-Beleg Nr. ' . $batchId . ' (' . $loc . ')', implode("\n", $lines), zhl_return_photo_attachment($batchId));
}

/**
 * Nach der Prüfung: Mail an das Konto, das ausgeliehen hat, je Buchung.
 * @param array $refs aus zhl_return_batch_confirm(): ref => [ok=>rid[], missing=>rid[], closed=>bool]
 */
function zhl_return_mail_owners(int $batchId, array $refs): void
{
    if (empty($refs)) {
        return;
    }
    $b = zhl_return_batch_get($batchId);
    $loc = (string)($b['location_label'] ?? 'Ablageort');
    $pdo = zhl_handover_db();
    $ownerStmt = $pdo->prepare(
        'SELECT rs.title, us.fname, us.lname, us.email, us.language
           FROM reservation_instances ri
           JOIN reservation_series rs ON rs.series_id = ri.series_id
           JOIN users us ON us.user_id = rs.owner_id
          WHERE ri.reference_number = ? LIMIT 1'
    );
    $nameStmt = $pdo->prepare('SELECT name FROM resources WHERE resource_id = ?');
    $resName = static function (int $rid) use ($nameStmt): string {
        $nameStmt->execute([$rid]);
        return (string)($nameStmt->fetchColumn() ?: 'Gerät #' . $rid);
    };

    foreach ($refs as $ref => $info) {
        $ownerStmt->execute([(string)$ref]);
        $o = $ownerStmt->fetch();
        if (!$o || !filter_var((string)$o['email'], FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $name = trim((string)$o['fname'] . ' ' . (string)$o['lname']);
        $ok = array_map($resName, $info['ok'] ?? []);
        $missing = array_map($resName, $info['missing'] ?? []);
        if (empty($ok) && empty($missing)) {
            continue;
        }
        $title = (string)($o['title'] ?? '') !== '' ? '„' . $o['title'] . '"' : 'Ihre Ausleihe';
        $lines = [($name !== '' ? 'Hallo ' . $name . ',' : 'Hallo,'), ''];
        if (!empty($info['closed'])) {
            $subject = 'Rückgabe bestätigt: ' . ((string)($o['title'] ?? '') !== '' ? $o['title'] : 'Ihre Ausleihe');
            $lines[] = 'wir haben die Rückgabe für ' . $title . ' geprüft. Alles ist da und zurückgeräumt.';
            $lines[] = 'Die Ausleihe ist damit abgeschlossen.';
        } elseif (!empty($missing)) {
            $subject = 'Rückgabe unvollständig: ' . ((string)($o['title'] ?? '') !== '' ? $o['title'] : 'Ihre Ausleihe');
            $lines[] = 'wir haben die Abgabe für ' . $title . ' am Ablageort „' . $loc . '" geprüft.';
            $lines[] = 'Leider fehlt noch etwas. Bitte bringen Sie die fehlenden Teile zurück oder melden Sie sich bei uns.';
        } else {
            $subject = 'Teilrückgabe bestätigt: ' . ((string)($o['title'] ?? '') !== '' ? $o['title'] : 'Ihre Ausleihe');
            $lines[] = 'wir haben einen Teil der Geräte für ' . $title . ' zurückgenommen.';
            $lines[] = 'Die übrigen Geräte dieser Ausleihe sind noch offen.';
        }
        if (!empty($ok)) {
            $lines[] = '';
            $lines[] = 'Zurückgenommen:';
            foreach ($ok as $n) {
                $lines[] = '  • ' . $n;
            }
        }
        if (!empty($missing)) {
            $lines[] = '';
            $lines[] = 'Fehlt oder unvollständig:';
            foreach ($missing as $n) {
                $lines[] = '  • ' . $n;
            }
        }
        $lines = array_merge($lines, [
            '',
            'Abgabe am ' . $loc . ', ' . zhl_return_fmt_local((string)($b['reported_at'] ?? '')) . ' Uhr (Abgabe-Nr. ' . $batchId . ').',
            '',
            'Viele Grüße',
            'Medienausleihe des ZHL',
        ]);
        zhl_return_mail_send([new EmailAddress((string)$o['email'], $name !== '' ? $name : (string)$o['email'])],
            $subject, implode("\n", $lines), null, ($o['language'] ?? '') !== '' ? (string)$o['language'] : null);
    }
}

/**
 * Erinnerung an das Team: Abgaben, die länger als $minAgeHours ungeprüft liegen.
 * @return int Anzahl der genannten Vorgänge (0 = keine Mail)
 */
function zhl_return_send_reminder(int $minAgeHours, ?string $toOverride = null): int
{
    $due = array_values(array_filter(zhl_return_open_batches(), static fn(array $b): bool => $b['ageHours'] >= $minAgeHours));
    if (empty($due)) {
        return 0;
    }
    $lines = [
        'Am Ablageort liegt seit mehr als ' . $minAgeHours . ' Stunden etwas ungeprüft (über Nacht liegen geblieben):',
        '',
    ];
    foreach ($due as $b) {
        $lines[] = '• Nr. ' . $b['id'] . ', ' . $b['location_label'] . ', abgegeben ' . $b['reportedLabel'] . ' Uhr ('
            . $b['ageLabel'] . ')' . ($b['status'] === 'partial' ? ', teilweise geprüft, fehlt: ' . $b['missingLabel'] : '');
        if ($b['devicesLabel'] !== '') {
            $lines[] = '  Geräte: ' . $b['devicesLabel'];
        }
        if (($b['device_text'] ?? '') !== '') {
            $lines[] = '  Angabe: ' . $b['device_text'];
        }
        $lines[] = '  ' . zhl_return_base_url() . 'zhl-ablage-pruefen.php?id=' . (int)$b['id'];
    }
    $lines[] = '';
    $lines[] = 'Übersicht: ' . zhl_return_base_url() . 'zhl-medienmanager.php';
    $to = [];
    foreach ($toOverride !== null ? [$toOverride] : zhl_return_team_recipients() as $e) {
        $to[] = new EmailAddress($e, 'ZHL Medien');
    }
    zhl_return_mail_send($to, 'Erinnerung: ' . count($due) . ' Abgabe' . (count($due) === 1 ? '' : 'n') . ' am Ablageort ungeprüft',
        implode("\n", $lines));
    return count($due);
}
