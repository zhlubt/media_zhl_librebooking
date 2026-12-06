<?php
/**
 * ZHL Rückgabe am Ablageort: gemeinsame Helfer (kein direkter Web-Aufruf).
 *
 * Ablauf seit Migration 040 (Paul, 2026-12-06):
 *   1. Person scannt den QR am Ablageort (Cateringwagen / Videostudio), OHNE Konto.
 *   2. Kreuzt die abgelegten Geräte an (Liste der gerade verliehenen Geräte, nur Gerätenamen) oder
 *      beschreibt sie im Freitext, macht ein oder mehrere Fotos, gibt optional ihre Uni-Adresse an.
 *   3. Vorgang = zhl_self_return_batch (+ Fotos, + je Gerät eine zhl_self_return-Zeile mit der
 *      wahrscheinlichsten Buchung). Mail an das Team (zhlmedien@ + weitere), Beleg an die Adresse.
 *   4. Die Seite „Rückgaben" zeigt offene Vorgänge oben. Das Team prüft je Gerät (da / fehlt /
 *      nicht dabei), bestätigt „alles da" und „alles zurückgeräumt".
 *   5. Sind alle Geräte einer Buchung zurück, wird die Buchung geschlossen (Rückgabe 'done',
 *      Reservierung endet jetzt) und die ausleihende Person bekommt eine Bestätigung.
 *
 * Eingebunden von: zhl-return-drop.php, zhl-ablage-pruefen.php, zhl-return-locations-admin.php,
 * zhl-return-qr.php, zhl-return-schild.php, zhl-return-photo.php, zhl-resource-return.php,
 * zhl-handover-check.php, ZhlRueckgabenPresenter, ZhlDashboardPresenter, Jobs/zhl_ablage_erinnerung.php.
 *
 * Raw PDO via zhl_handover_db(). Mail-Helfer stehen in zhl-return-mail-lib.php.
 */

declare(strict_types=1);

require_once(__DIR__ . '/zhl-handover-lib.php');
require_once(dirname(__DIR__) . '/Domain/Values/ReservationStatus.php');

if (!defined('ZHL_RETURN_LIB')) {
    define('ZHL_RETURN_LIB', 1);
}

/** Geräte mit diesem Rückgabe-Modus müssen persönlich zurück (z. B. Pocket Cam), nie Ablage. */
const ZHL_RETURN_EXCLUDED_MODE = 'abgeben_persoenlich';

/** Räume (Video-/Podcaststudio) haben keine Abholung und tauchen nie in der Ablage auf. */
const ZHL_RETURN_ROOM_PICKUP_MODE = 'nicht_noetig';

/** Wie lange nach dem Reservierungsende eine nicht abgeschlossene Ausleihe noch angeboten wird. */
const ZHL_RETURN_LOOKBACK_DAYS = 21;

/** Höchstzahl Fotos je Abgabe und Größe je Foto. */
const ZHL_RETURN_MAX_PHOTOS = 6;
const ZHL_RETURN_MAX_PHOTO_BYTES = 15 * 1024 * 1024;

/** Mengenbegrenzung der öffentlichen Seite (je Stunde). */
const ZHL_RETURN_RATE_PER_IP = 10;
const ZHL_RETURN_RATE_GLOBAL = 60;
const ZHL_RETURN_RATE_PER_RECEIPT = 5;

/** Erlaubte Domains für die Beleg-Adresse (wie bei der Registrierung). */
const ZHL_RETURN_RECEIPT_DOMAINS = ['uni-bayreuth.de', 'myubt.de'];

/** Offene Vorgänge (noch zu prüfen). */
const ZHL_RETURN_OPEN_STATES = ['open', 'partial'];

/** Erlaubte Bild-MIME-Typen → Dateiendung. */
function zhl_return_allowed_image_types(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
    ];
}

/**
 * Absolute Basis-URL zum /Web/-Verzeichnis (für QR-Inhalt + Links in Mails), mit Fallback.
 * `script.url` zeigt bereits auf das Web-Verzeichnis, daher nur den Slash ergänzen.
 */
function zhl_return_base_url(): string
{
    try {
        $url = rtrim((string)Configuration::Instance()->GetScriptUrl(), '/');
        if ($url !== '') {
            return $url . '/';
        }
    } catch (Throwable $e) {
        // Fallback unten
    }
    return '/Web/';
}

/** HTML-Escape-Kurzform. */
function zhl_return_h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** UTC-Zeitstempel → lokale Anzeige „d.m.Y H:i". */
function zhl_return_fmt_local(?string $utc, string $format = 'd.m.Y H:i'): string
{
    if ($utc === null || $utc === '') {
        return '';
    }
    $tz = 'Europe/Berlin';
    try {
        $tz = (string)Configuration::Instance()->GetDefaultTimezone();
    } catch (Throwable $e) {
        // Fallback
    }
    try {
        return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz))->format($format);
    } catch (Throwable $e) {
        return '';
    }
}

// --------------------------------------------------------------------------------------------------
// Einstellungen (zhl_settings, roh per PDO, damit auch die öffentliche Seite ohne ZhlSettings läuft)
// --------------------------------------------------------------------------------------------------

function zhl_return_setting(string $key, string $default = ''): string
{
    try {
        $stmt = zhl_handover_db()->prepare('SELECT v FROM zhl_settings WHERE k = ? LIMIT 1');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

function zhl_return_setting_set(string $key, string $value): void
{
    $stmt = zhl_handover_db()->prepare(
        'INSERT INTO zhl_settings (k, v, updated_at) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE v = VALUES(v), updated_at = VALUES(updated_at)'
    );
    $stmt->execute([$key, $value, gmdate('Y-m-d H:i:s')]);
}

/** Haupt-Empfänger im Team (zhl_settings.self_return_notify_email, sonst zhlmedien@). */
function zhl_return_notify_email(): string
{
    $v = trim(zhl_return_setting('self_return_notify_email'));
    if ($v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL)) {
        return $v;
    }
    return 'zhlmedien@uni-bayreuth.de';
}

/** Weitere Empfänger (zhl_settings.self_return_notify_extra, Komma/Leerzeichen/Zeilen getrennt). */
function zhl_return_notify_extra(): array
{
    return zhl_return_parse_emails(zhl_return_setting('self_return_notify_extra'));
}

/** Alle Team-Empfänger, ohne Dubletten. */
function zhl_return_team_recipients(): array
{
    $out = [];
    foreach (array_merge([zhl_return_notify_email()], zhl_return_notify_extra()) as $e) {
        $out[strtolower($e)] = $e;
    }
    return array_values($out);
}

/** Adressliste aus Freitext lesen; ungültige Einträge fallen still weg. */
function zhl_return_parse_emails(string $raw): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
        $part = trim($part);
        if ($part !== '' && filter_var($part, FILTER_VALIDATE_EMAIL)) {
            $out[strtolower($part)] = $part;
        }
    }
    return array_values($out);
}

/** Beleg-Adresse erlaubt? Nur gültige Adressen der Uni-Domains. */
function zhl_return_receipt_email_ok(string $email): bool
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $domain = strtolower(substr((string)strrchr($email, '@'), 1));
    return in_array($domain, ZHL_RETURN_RECEIPT_DOMAINS, true);
}

// --------------------------------------------------------------------------------------------------
// Mengenbegrenzung der öffentlichen Seite
// --------------------------------------------------------------------------------------------------

/**
 * Gekürzte Kennung des Absenders, nur für die Mengenbegrenzung (keine Klar-IP in der DB).
 */
function zhl_return_client_ip_hash(): string
{
    // Den LETZTEN Eintrag nehmen: den hängt unser Proxy an. Frühere Einträge kann der Client selbst
    // mitschicken, damit ließe sich die Begrenzung mit wechselnden Werten umgehen.
    $ip = '';
    $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff !== '') {
        $parts = array_values(array_filter(array_map('trim', explode(',', $xff)), static fn(string $p): bool => $p !== ''));
        $ip = $parts !== [] ? (string)end($parts) : '';
    }
    if ($ip === '') {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }
    return hash('sha256', 'zhl-return|' . $ip);
}

/** true, wenn noch eine Abgabe angenommen werden darf (je Absender und insgesamt je Stunde). */
function zhl_return_rate_ok(string $ipHash): bool
{
    $pdo = zhl_handover_db();
    $since = gmdate('Y-m-d H:i:s', time() - 3600);
    $own = $pdo->prepare('SELECT COUNT(*) FROM zhl_self_return_batch WHERE ip_hash = ? AND created_at > ?');
    $own->execute([$ipHash, $since]);
    if ((int)$own->fetchColumn() >= ZHL_RETURN_RATE_PER_IP) {
        return false;
    }
    $all = $pdo->prepare('SELECT COUNT(*) FROM zhl_self_return_batch WHERE created_at > ?');
    $all->execute([$since]);
    return (int)$all->fetchColumn() < ZHL_RETURN_RATE_GLOBAL;
}

/** true, wenn an diese Beleg-Adresse in der letzten Stunde noch nicht zu oft geschickt wurde. */
function zhl_return_receipt_rate_ok(string $email): bool
{
    $stmt = zhl_handover_db()->prepare(
        'SELECT COUNT(*) FROM zhl_self_return_batch WHERE receipt_email = ? AND created_at > ?'
    );
    $stmt->execute([$email, gmdate('Y-m-d H:i:s', time() - 3600)]);
    return (int)$stmt->fetchColumn() < ZHL_RETURN_RATE_PER_RECEIPT;
}

// --------------------------------------------------------------------------------------------------
// Standorte
// --------------------------------------------------------------------------------------------------

/** Standort per QR-Token (für die Drop-Seite nur aktive). */
function zhl_return_location_by_qr(string $token, bool $activeOnly = true): ?array
{
    if (!preg_match('/^[a-f0-9]{8,64}$/', $token)) {
        return null;
    }
    $sql = 'SELECT * FROM zhl_return_location WHERE qr_token = ?';
    if ($activeOnly) {
        $sql .= ' AND active = 1';
    }
    $stmt = zhl_handover_db()->prepare($sql . ' LIMIT 1');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function zhl_return_location_by_id(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare('SELECT * FROM zhl_return_location WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function zhl_return_locations_all(bool $activeOnly = false): array
{
    $sql = 'SELECT * FROM zhl_return_location';
    if ($activeOnly) {
        $sql .= ' WHERE active = 1';
    }
    $sql .= ' ORDER BY active DESC, label';
    return zhl_handover_db()->query($sql)->fetchAll();
}

function zhl_return_location_create(string $label, ?string $slug, ?string $note, bool $active): int
{
    $label = trim($label);
    if ($label === '') {
        throw new InvalidArgumentException('Label fehlt.');
    }
    $slug = $slug !== null && trim($slug) !== '' ? $slug : $label;
    $slug = strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $slug));
    $slug = trim($slug, '-');
    if ($slug === '') {
        $slug = 'ort-' . bin2hex(random_bytes(3));
    }
    $token = bin2hex(random_bytes(16));
    $pdo = zhl_handover_db();
    $stmt = $pdo->prepare(
        'INSERT INTO zhl_return_location (slug, label, qr_token, active, note, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$slug, $label, $token, $active ? 1 : 0, ($note ?? '') !== '' ? $note : null, gmdate('Y-m-d H:i:s')]);
    return (int)$pdo->lastInsertId();
}

function zhl_return_location_update(int $id, string $label, ?string $note, bool $active): void
{
    if ($id <= 0) {
        return;
    }
    $stmt = zhl_handover_db()->prepare(
        'UPDATE zhl_return_location SET label = ?, note = ?, active = ?, updated_at = ? WHERE id = ?'
    );
    $stmt->execute([trim($label), ($note ?? '') !== '' ? $note : null, $active ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
}

/** QR-Token neu erzeugen (alter QR wird ungültig). */
function zhl_return_location_regenerate_token(int $id): ?string
{
    if ($id <= 0) {
        return null;
    }
    $token = bin2hex(random_bytes(16));
    $stmt = zhl_handover_db()->prepare(
        'UPDATE zhl_return_location SET qr_token = ?, updated_at = ? WHERE id = ?'
    );
    $stmt->execute([$token, gmdate('Y-m-d H:i:s'), $id]);
    return $token;
}

// --------------------------------------------------------------------------------------------------
// Offene Ausleihen (Grundlage für Geräteliste und Zuordnung)
// --------------------------------------------------------------------------------------------------

/**
 * Offene Ausleihen je Gerät: eine Zeile je (Buchung, Gerät).
 *
 * Offen = Reservierung aktiv (status Created), hat begonnen, endete höchstens
 * ZHL_RETURN_LOOKBACK_DAYS Tage vorher, hat noch KEINE erledigte Rückgabe, und für genau dieses
 * Gerät liegt noch keine gemeldete oder bestätigte Ablage vor. Ausgenommen: Pflicht-Rückgabe-Geräte
 * und Räume. Grundwahrheit sind die nativen Reservierungen, nicht zhl_booking_handover (Admin-
 * Buchungen und Ablage-Buchungen haben oft keine Rückgabe-Zeile).
 *
 * @param int $locationId >0: zusätzlich location_allowed für diesen Ablageort berechnen
 * @param int $resourceId >0: nur dieses Gerät
 * @return array<int,array<string,mixed>>
 */
function zhl_return_open_loans(int $locationId = 0, int $resourceId = 0): array
{
    $now = gmdate('Y-m-d H:i:s');
    $lookback = gmdate('Y-m-d H:i:s', time() - ZHL_RETURN_LOOKBACK_DAYS * 86400);
    $sql = "SELECT ri.reference_number, ri.series_id, rs.owner_id, rs.title,
                   ri.start_date, ri.end_date,
                   rr.resource_id, r.name AS resource_name,
                   us.fname, us.lname, us.email AS owner_email, us.language AS owner_language,
                   (SELECT h.id FROM zhl_booking_handover h
                     WHERE h.reference_number = ri.reference_number AND h.type = 'return'
                       AND h.status <> 'cancelled'
                     ORDER BY h.id DESC LIMIT 1) AS return_handover_id,
                   CASE
                       WHEN ? = 0 THEN 1
                       WHEN NOT EXISTS(SELECT 1 FROM zhl_uebergabe_ablageort a
                                        WHERE a.resource_id = rr.resource_id) THEN 1
                       ELSE EXISTS(SELECT 1 FROM zhl_uebergabe_ablageort a
                                    WHERE a.resource_id = rr.resource_id AND a.location_id = ?)
                   END AS location_allowed,
                   (SELECT GROUP_CONCAT(l.label ORDER BY l.id SEPARATOR ' oder ')
                      FROM zhl_uebergabe_ablageort a JOIN zhl_return_location l ON l.id = a.location_id
                     WHERE a.resource_id = rr.resource_id AND l.active = 1) AS erlaubte_orte
              FROM reservation_instances ri
              JOIN reservation_series rs ON rs.series_id = ri.series_id
              JOIN reservation_resources rr ON rr.series_id = ri.series_id
              JOIN resources r ON r.resource_id = rr.resource_id
              LEFT JOIN zhl_uebergabe u ON u.resource_id = rr.resource_id
              LEFT JOIN users us ON us.user_id = rs.owner_id
             WHERE rs.status_id = ?
               AND ri.start_date <= ?
               AND ri.end_date >= ?
               AND COALESCE(u.rueckgabe, 'abgeben') <> ?
               AND COALESCE(u.abholung, '') <> ?
               AND NOT EXISTS(SELECT 1 FROM zhl_booking_handover hd
                               WHERE hd.reference_number = ri.reference_number
                                 AND hd.type = 'return' AND hd.status = 'done')
               AND NOT EXISTS(SELECT 1 FROM zhl_self_return sr
                               WHERE sr.reference_number = ri.reference_number
                                 AND sr.resource_id = rr.resource_id
                                 AND sr.status IN ('reported','confirmed'))";
    $params = [$locationId, $locationId, ReservationStatus::Created, $now, $lookback,
        ZHL_RETURN_EXCLUDED_MODE, ZHL_RETURN_ROOM_PICKUP_MODE];
    if ($resourceId > 0) {
        $sql .= ' AND rr.resource_id = ?';
        $params[] = $resourceId;
    }
    $sql .= ' ORDER BY r.name, ri.start_date';
    $stmt = zhl_handover_db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['active_now'] = (string)$row['end_date'] >= $now;
        $row['owner_name'] = trim((string)($row['fname'] ?? '') . ' ' . (string)($row['lname'] ?? ''));
    }
    unset($row);
    return $rows;
}

/**
 * Geräteliste für die öffentliche Seite: je Gerät EINE Zeile (keine Buchungsdaten, keine Namen).
 * own = das Gerät steckt in einer Ausleihe des eingeloggten Kontos (dann vorausgewählt).
 *
 * @return array<int,array{resource_id:int,resource_name:string,own:bool,location_allowed:bool,erlaubte_orte:string}>
 */
function zhl_return_droppable_devices(int $locationId, int $ownerId = 0): array
{
    $byRes = [];
    foreach (zhl_return_open_loans($locationId) as $l) {
        $rid = (int)$l['resource_id'];
        if (!isset($byRes[$rid])) {
            $byRes[$rid] = [
                'resource_id' => $rid,
                'resource_name' => (string)$l['resource_name'],
                'own' => false,
                'location_allowed' => (bool)(int)$l['location_allowed'],
                'erlaubte_orte' => (string)($l['erlaubte_orte'] ?? ''),
            ];
        }
        if ($ownerId > 0 && (int)$l['owner_id'] === $ownerId) {
            $byRes[$rid]['own'] = true;
        }
    }
    $list = array_values($byRes);
    usort($list, static function (array $a, array $b): int {
        return [$b['own'], $b['location_allowed'], $a['resource_name']]
            <=> [$a['own'], $a['location_allowed'], $b['resource_name']];
    });
    return $list;
}

/**
 * Wahrscheinlichste Buchung für ein abgelegtes Gerät: zuerst eine Ausleihe des abgebenden Kontos,
 * dann eine gerade laufende (frühester Beginn), sonst die zuletzt beendete.
 */
function zhl_return_best_loan(int $resourceId, int $ownerId = 0): ?array
{
    $loans = zhl_return_open_loans(0, $resourceId);
    if (empty($loans)) {
        return null;
    }
    if ($ownerId > 0) {
        foreach ($loans as $l) {
            if ((int)$l['owner_id'] === $ownerId) {
                return $l;
            }
        }
    }
    $active = array_values(array_filter($loans, static fn(array $l): bool => (bool)$l['active_now']));
    if (!empty($active)) {
        usort($active, static fn(array $a, array $b): int => strcmp((string)$a['start_date'], (string)$b['start_date']));
        return $active[0];
    }
    usort($loans, static fn(array $a, array $b): int => strcmp((string)$b['end_date'], (string)$a['end_date']));
    return $loans[0];
}

/**
 * Buchungen für die laufende Transaktion sperren (reservation_instances, sortiert gegen Deadlocks).
 * Serialisiert Abgaben und Prüfungen, die dieselbe Buchung betreffen.
 */
function zhl_return_lock_refs(PDO $pdo, array $refs): void
{
    $refs = array_values(array_unique(array_filter(array_map('strval', $refs), static fn(string $r): bool => $r !== '')));
    if (empty($refs)) {
        return;
    }
    sort($refs);
    $in = implode(',', array_fill(0, count($refs), '?'));
    $stmt = $pdo->prepare("SELECT reservation_instance_id FROM reservation_instances WHERE reference_number IN ($in) ORDER BY reference_number FOR UPDATE");
    $stmt->execute($refs);
    $stmt->fetchAll();
}

/** true, wenn die Buchung schon eine erledigte Rückgabe hat (sperrend gelesen, also aktueller Stand). */
function zhl_return_ref_done(PDO $pdo, string $ref): bool
{
    $stmt = $pdo->prepare(
        "SELECT id FROM zhl_booking_handover
          WHERE reference_number = ? AND type = 'return' AND status = 'done' LIMIT 1 LOCK IN SHARE MODE"
    );
    $stmt->execute([$ref]);
    return $stmt->fetch() !== false;
}

/** true, wenn für (Buchung, Gerät) schon eine gemeldete oder bestätigte Ablage existiert (sperrend gelesen). */
function zhl_return_already_reported(PDO $pdo, string $ref, int $resourceId): bool
{
    $stmt = $pdo->prepare(
        "SELECT id FROM zhl_self_return
          WHERE reference_number = ? AND resource_id = ? AND status IN ('reported','confirmed')
          LIMIT 1 LOCK IN SHARE MODE"
    );
    $stmt->execute([$ref, $resourceId]);
    return $stmt->fetch() !== false;
}

// --------------------------------------------------------------------------------------------------
// Fotos
// --------------------------------------------------------------------------------------------------

/**
 * Hochgeladenes Foto prüfen und PRIVAT unter <root>/uploads/zhl-return/<Jahr>/<zufall>.<ext> ablegen.
 * @param array $file ein Eintrag im $_FILES-Format (name/tmp_name/error/size)
 * @return array{ok:bool, path?:string, error?:string}
 */
function zhl_return_store_photo(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        return ['ok' => false, 'error' => 'Ein Foto wurde nicht vollständig übertragen. Bitte erneut versuchen.'];
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > ZHL_RETURN_MAX_PHOTO_BYTES) {
        return ['ok' => false, 'error' => 'Ein Foto ist zu groß (höchstens 15 MB je Foto).'];
    }
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
    $allowed = zhl_return_allowed_image_types();
    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Bitte nur Fotos hochladen (JPEG, PNG, WebP oder HEIC).'];
    }
    $year = gmdate('Y');
    $dir = dirname(__DIR__) . '/uploads/zhl-return/' . $year;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Fotos können gerade nicht gespeichert werden. Bitte dem ZHL-Team Bescheid geben.'];
    }
    $name = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    if (!@move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
        return ['ok' => false, 'error' => 'Fotos können gerade nicht gespeichert werden. Bitte dem ZHL-Team Bescheid geben.'];
    }
    @chmod($dir . '/' . $name, 0640);
    return ['ok' => true, 'path' => 'zhl-return/' . $year . '/' . $name];
}

/** $_FILES['x'] mit name[]-Feldern in eine Liste einzelner Dateien umbauen; leere Felder fallen weg. */
function zhl_return_normalize_files($field): array
{
    if (!is_array($field) || !isset($field['error'])) {
        return [];
    }
    if (!is_array($field['error'])) {
        return (int)$field['error'] === UPLOAD_ERR_NO_FILE ? [] : [$field];
    }
    $out = [];
    foreach ($field['error'] as $i => $err) {
        if ((int)$err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = [
            'name' => $field['name'][$i] ?? '',
            'type' => $field['type'][$i] ?? '',
            'tmp_name' => $field['tmp_name'][$i] ?? '',
            'error' => (int)$err,
            'size' => (int)($field['size'][$i] ?? 0),
        ];
    }
    return $out;
}

/** Absoluter Pfad zu einem gespeicherten Foto (relativ ab uploads/), oder null. */
function zhl_return_photo_abs_path(string $relPath): ?string
{
    if ($relPath === '' || strpos($relPath, '..') !== false || $relPath[0] === '/') {
        return null;
    }
    if (!preg_match('#^zhl-return/[0-9]{4}/[A-Za-z0-9._-]+$#', $relPath)) {
        return null;
    }
    $abs = dirname(__DIR__) . '/uploads/' . $relPath;
    return is_file($abs) ? $abs : null;
}

/** Fotos löschen (nach fehlgeschlagenem Speichern, damit keine Waisen liegen bleiben). */
function zhl_return_discard_photos(array $relPaths): void
{
    foreach ($relPaths as $p) {
        $abs = zhl_return_photo_abs_path((string)$p);
        if ($abs !== null) {
            @unlink($abs);
        }
    }
}

// --------------------------------------------------------------------------------------------------
// Abgabe anlegen
// --------------------------------------------------------------------------------------------------

/**
 * Abgabe speichern: Vorgang + Fotos + je Gerät eine Zeile mit der wahrscheinlichsten Buchung.
 * Geräte werden NUR aus der aktuellen Liste offener Ausleihen angenommen (manipulierte Formulare
 * laufen ins Leere); ortsfremde Geräte werden abgewiesen.
 *
 * @param int[]    $resourceIds angekreuzte Geräte
 * @param string[] $photoPaths  bereits gespeicherte Fotos (relativ)
 * @return int Vorgangs-ID (0 = nichts gespeichert)
 */
function zhl_return_create_batch(
    int $locationId,
    int $userId,
    ?string $receiptEmail,
    array $resourceIds,
    ?string $deviceText,
    ?string $note,
    array $photoPaths,
    string $ipHash
): int {
    if ($locationId <= 0 || empty($photoPaths)) {
        return 0;
    }
    $allowed = [];
    foreach (zhl_return_droppable_devices($locationId, $userId) as $d) {
        if ($d['location_allowed']) {
            $allowed[$d['resource_id']] = $d;
        }
    }
    $chosen = [];
    foreach ($resourceIds as $rid) {
        $rid = (int)$rid;
        if (isset($allowed[$rid])) {
            $chosen[$rid] = $allowed[$rid];
        }
    }
    $deviceText = $deviceText !== null ? trim($deviceText) : '';
    if (empty($chosen) && $deviceText === '') {
        return 0;
    }

    $pdo = zhl_handover_db();
    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // Zuordnung je Gerät unter Sperre der Buchung festlegen und erneut prüfen: zwei gleichzeitige
        // Abgaben desselben Geräts dürfen nicht beide eine offene Meldung anlegen. Ohne offene Ausleihe
        // entsteht keine Gerätezeile (die Angabe bleibt über den Freitext beim Team sichtbar).
        $loans = [];
        foreach (array_keys($chosen) as $rid) {
            $loans[$rid] = zhl_return_best_loan($rid, $userId);
        }
        zhl_return_lock_refs($pdo, array_map(static fn(?array $l): string => (string)($l['reference_number'] ?? ''), $loans));
        foreach ($loans as $rid => $loan) {
            if ($loan === null
                || zhl_return_ref_done($pdo, (string)$loan['reference_number'])
                || zhl_return_already_reported($pdo, (string)$loan['reference_number'], $rid)) {
                unset($chosen[$rid], $loans[$rid]);
            }
        }
        if (empty($chosen) && $deviceText === '') {
            $pdo->rollBack();
            return 0;
        }

        $pdo->prepare(
            'INSERT INTO zhl_self_return_batch
                (location_id, user_id, receipt_email, device_text, note, reported_at, status, ip_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $locationId,
            $userId > 0 ? $userId : null,
            ($receiptEmail ?? '') !== '' ? $receiptEmail : null,
            $deviceText !== '' ? mb_substr($deviceText, 0, 500) : null,
            ($note ?? '') !== '' ? mb_substr((string)$note, 0, 500) : null,
            $now,
            'open',
            $ipHash,
            $now,
        ]);
        $batchId = (int)$pdo->lastInsertId();

        $photoIns = $pdo->prepare('INSERT INTO zhl_self_return_photo (batch_id, photo_path, created_at) VALUES (?, ?, ?)');
        foreach ($photoPaths as $p) {
            $photoIns->execute([$batchId, $p, $now]);
        }

        $rowIns = $pdo->prepare(
            'INSERT INTO zhl_self_return
                (batch_id, location_id, user_id, email, handover_id, reference_number, resource_id,
                 photo_path, note, reported_at, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($loans as $rid => $loan) {
            $rowIns->execute([
                $batchId,
                $locationId,
                $userId > 0 ? $userId : null,
                ($receiptEmail ?? '') !== '' ? $receiptEmail : null,
                $loan['return_handover_id'] !== null ? (int)$loan['return_handover_id'] : null,
                (string)$loan['reference_number'],
                $rid,
                $photoPaths[0],
                null,
                $now,
                'reported',
                $now,
            ]);
        }
        $pdo->commit();
        return $batchId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('zhl_return_create_batch: ' . $e->getMessage());
        return 0;
    }
}

// --------------------------------------------------------------------------------------------------
// Vorgänge lesen
// --------------------------------------------------------------------------------------------------

function zhl_return_batch_get(int $batchId): ?array
{
    if ($batchId <= 0) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare(
        'SELECT b.*, l.label AS location_label, u.fname, u.lname, u.email AS user_email
           FROM zhl_self_return_batch b
           LEFT JOIN zhl_return_location l ON l.id = b.location_id
           LEFT JOIN users u ON u.user_id = b.user_id
          WHERE b.id = ? LIMIT 1'
    );
    $stmt->execute([$batchId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Gerätezeilen eines Vorgangs, angereichert um Gerätename und Buchung (Titel, ausleihende Person). */
function zhl_return_batch_rows(int $batchId): array
{
    $stmt = zhl_handover_db()->prepare(
        "SELECT sr.*, r.name AS resource_name,
                rs.title AS booking_title, rs.owner_id,
                us.fname AS owner_fname, us.lname AS owner_lname, us.email AS owner_email,
                ri.start_date, ri.end_date
           FROM zhl_self_return sr
           LEFT JOIN resources r ON r.resource_id = sr.resource_id
           LEFT JOIN reservation_instances ri ON ri.reference_number = sr.reference_number
           LEFT JOIN reservation_series rs ON rs.series_id = ri.series_id
           LEFT JOIN users us ON us.user_id = rs.owner_id
          WHERE sr.batch_id = ?
          ORDER BY r.name, sr.id"
    );
    $stmt->execute([$batchId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['owner_name'] = trim((string)($row['owner_fname'] ?? '') . ' ' . (string)($row['owner_lname'] ?? ''));
        if ($row['owner_name'] === '') {
            $row['owner_name'] = (string)($row['owner_email'] ?? '');
        }
        if (($row['resource_name'] ?? '') === '') {
            $row['resource_name'] = 'Gerät #' . (int)$row['resource_id'];
        }
    }
    unset($row);
    return $rows;
}

function zhl_return_batch_photos(int $batchId): array
{
    $stmt = zhl_handover_db()->prepare('SELECT * FROM zhl_self_return_photo WHERE batch_id = ? ORDER BY id');
    $stmt->execute([$batchId]);
    return $stmt->fetchAll();
}

function zhl_return_photo_get(int $photoId): ?array
{
    if ($photoId <= 0) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare(
        'SELECT p.*, b.user_id FROM zhl_self_return_photo p
           JOIN zhl_self_return_batch b ON b.id = p.batch_id
          WHERE p.id = ? LIMIT 1'
    );
    $stmt->execute([$photoId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Anzahl offener (noch zu prüfender) Vorgänge, für Dashboard-Zähler. */
function zhl_return_open_batch_count(): int
{
    try {
        return (int)zhl_handover_db()
            ->query("SELECT COUNT(*) FROM zhl_self_return_batch WHERE status IN ('open','partial')")
            ->fetchColumn();
    } catch (Throwable $e) {
        return 0; // Migration 040 noch nicht gelaufen
    }
}

/**
 * Offene Vorgänge für die Seite „Rückgaben", älteste zuerst, mit Geräten und Foto-IDs.
 * @return array<int,array<string,mixed>>
 */
function zhl_return_open_batches(): array
{
    try {
        $batches = zhl_handover_db()->query(
            "SELECT b.*, l.label AS location_label
               FROM zhl_self_return_batch b
               LEFT JOIN zhl_return_location l ON l.id = b.location_id
              WHERE b.status IN ('open','partial')
              ORDER BY b.reported_at, b.id"
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    $nowTs = time();
    foreach ($batches as &$b) {
        $id = (int)$b['id'];
        $b['rows'] = zhl_return_batch_rows($id);
        $b['photoIds'] = array_map(static fn(array $p): int => (int)$p['id'], zhl_return_batch_photos($id));
        $b['photoPreview'] = array_slice($b['photoIds'], 0, 3);
        $b['photoMore'] = max(0, count($b['photoIds']) - 3);
        $b['reportedLabel'] = zhl_return_fmt_local((string)$b['reported_at']);
        $ageH = (int)floor(($nowTs - strtotime((string)$b['reported_at'] . ' UTC')) / 3600);
        $b['ageHours'] = max(0, $ageH);
        $b['ageLabel'] = $ageH < 1 ? 'gerade eben' : ($ageH < 24 ? 'vor ' . $ageH . ' Std.' : 'vor ' . intdiv($ageH, 24) . ' Tag' . (intdiv($ageH, 24) === 1 ? '' : 'en'));
        $names = [];
        $borrowers = [];
        $missing = [];
        foreach ($b['rows'] as $r) {
            if ($r['status'] === 'cancelled') {
                continue;
            }
            $names[] = (string)$r['resource_name'];
            if ($r['status'] === 'missing') {
                $missing[] = (string)$r['resource_name'];
            }
            if (($r['owner_name'] ?? '') !== '') {
                $borrowers[$r['owner_name']] = true;
            }
        }
        $b['devicesLabel'] = implode(', ', $names);
        $b['borrowersLabel'] = implode(', ', array_keys($borrowers));
        $b['missingLabel'] = implode(', ', $missing);
    }
    unset($b);
    return $batches;
}

/** Offene Ablage je Buchungsnummer (für die Kennzeichnung in den Listen): ref => [batch_id, location_label]. */
function zhl_return_open_by_refs(array $refs): array
{
    $refs = array_values(array_filter(array_map('strval', $refs), static fn(string $r): bool => $r !== ''));
    if (empty($refs)) {
        return [];
    }
    try {
        $in = implode(',', array_fill(0, count($refs), '?'));
        $stmt = zhl_handover_db()->prepare(
            "SELECT sr.reference_number, sr.batch_id, l.label AS location_label
               FROM zhl_self_return sr
               JOIN zhl_self_return_batch b ON b.id = sr.batch_id
               LEFT JOIN zhl_return_location l ON l.id = b.location_id
              WHERE sr.reference_number IN ($in) AND sr.status IN ('reported','missing')
                AND b.status IN ('open','partial')
              ORDER BY b.reported_at"
        );
        $stmt->execute($refs);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[(string)$r['reference_number']] ??= ['batch_id' => (int)$r['batch_id'], 'location_label' => (string)$r['location_label']];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

// --------------------------------------------------------------------------------------------------
// Prüfen durch das Team
// --------------------------------------------------------------------------------------------------

/** Buchungsnummern, denen ein Gerät beim Prüfen zugeordnet werden darf. */
function zhl_return_assignable_refs(int $resourceId, string $currentRef = ''): array
{
    $out = [];
    foreach (zhl_return_open_loans(0, $resourceId) as $l) {
        $out[(string)$l['reference_number']] = $l;
    }
    if ($currentRef !== '' && !isset($out[$currentRef])) {
        $out[$currentRef] = null; // bisherige Zuordnung bleibt wählbar
    }
    return $out;
}

/** Jüngste nicht stornierte Rückgabe-Zeile einer Buchung. */
function zhl_return_handover_for_ref(PDO $pdo, string $ref): ?array
{
    if ($ref === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT * FROM zhl_booking_handover
          WHERE reference_number = ? AND type = 'return' AND status <> 'cancelled'
          ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$ref]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** true, wenn für ALLE Geräte der Buchung eine bestätigte Ablage vorliegt. */
function zhl_return_ref_complete(PDO $pdo, string $ref): bool
{
    // Sperrend lesen: so sieht die Prüfung auch Bestätigungen, die eine parallele Prüfung derselben
    // Buchung gerade festgeschrieben hat (sonst hielten beide die Buchung für unvollständig).
    $dev = $pdo->prepare(
        'SELECT rr.resource_id FROM reservation_instances ri
           JOIN reservation_resources rr ON rr.series_id = ri.series_id
          WHERE ri.reference_number = ? LOCK IN SHARE MODE'
    );
    $dev->execute([$ref]);
    $need = array_map('intval', array_column($dev->fetchAll(), 'resource_id'));
    if (empty($need)) {
        return false;
    }
    $back = $pdo->prepare(
        "SELECT DISTINCT resource_id FROM zhl_self_return
          WHERE reference_number = ? AND status = 'confirmed' LOCK IN SHARE MODE"
    );
    $back->execute([$ref]);
    $have = array_map('intval', array_column($back->fetchAll(), 'resource_id'));
    return array_diff($need, $have) === [];
}

/**
 * Buchung als zurückgegeben abschließen: Rückgabe-Zeile auf 'done' (fehlt sie, wird eine angelegt,
 * damit Übersichten und die Verkürzung greifen) und Reservierung auf JETZT verkürzen, damit das
 * Gerät sofort wieder buchbar ist. Läuft innerhalb der Transaktion des Aufrufers.
 */
function zhl_return_close_ref(PDO $pdo, string $ref, int $locationId, string $now): void
{
    $upd = $pdo->prepare(
        "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
          WHERE reference_number = ? AND type = 'return' AND status IN ('requested','confirmed')"
    );
    $upd->execute([$now, $ref]);
    if ($upd->rowCount() === 0 && zhl_return_handover_for_ref($pdo, $ref) === null) {
        $pdo->prepare(
            "INSERT INTO zhl_booking_handover
                (handover_token, type, reference_number, status, return_mode, return_location_id,
                 created_at, updated_at)
             VALUES (?, 'return', ?, 'done', 'ablage', ?, ?, ?)"
        )->execute([bin2hex(random_bytes(16)), $ref, $locationId > 0 ? $locationId : null, $now, $now]);
    }
    $pdo->prepare(
        'UPDATE reservation_instances SET end_date = LEAST(end_date, ?)
          WHERE reference_number = ? AND end_date > ? AND ? > start_date'
    )->execute([$now, $ref, $now, $now]);
}

/**
 * Vorgang prüfen und bestätigen.
 *
 * @param array<int,array{state:string,ref?:string,note?:string}> $decisions zhl_self_return.id => Entscheidung
 *        state: ok (da und vollständig) | missing (fehlt/unvollständig) | none (nicht abgelegt, falsch angekreuzt)
 * @param array<int,array{resource_id:int,ref?:string}> $added zusätzlich gefundene Geräte (aus dem Freitext)
 * @return array{ok:bool, error?:string, refs?:array} refs = je Buchung die Daten für die Mail an die ausleihende Person
 */
function zhl_return_batch_confirm(
    int $batchId,
    array $decisions,
    array $added,
    int $checkerId,
    string $checkerName,
    string $checkNote
): array {
    $pdo = zhl_handover_db();
    $now = gmdate('Y-m-d H:i:s');

    // Zusätzliche Geräte ohne gewählte Buchung vorab zuordnen, damit auch diese Buchung gesperrt wird.
    foreach ($added as $i => $a) {
        if ((int)($a['resource_id'] ?? 0) > 0 && (string)($a['ref'] ?? '') === '') {
            $best = zhl_return_best_loan((int)$a['resource_id']);
            $added[$i]['ref'] = (string)($best['reference_number'] ?? '');
        }
    }

    $pdo->beginTransaction();
    try {
        // Sperrreihenfolge überall gleich: erst Buchungen (sortiert), dann Vorgang, dann Zeilen.
        // Zwei Prüfungen derselben Buchung laufen damit nacheinander, und die zweite sieht die erste;
        // auch das Nachreichen in einen anderen Vorgang (siehe unten) erzeugt so keinen Zyklus.
        $cur = $pdo->prepare('SELECT reference_number FROM zhl_self_return WHERE batch_id = ?');
        $cur->execute([$batchId]);
        $lockRefs = array_column($cur->fetchAll(), 'reference_number');
        foreach ($decisions as $d) {
            $lockRefs[] = (string)($d['ref'] ?? '');
        }
        foreach ($added as $a) {
            $lockRefs[] = (string)($a['ref'] ?? '');
        }
        zhl_return_lock_refs($pdo, $lockRefs);

        $bs = $pdo->prepare('SELECT * FROM zhl_self_return_batch WHERE id = ? FOR UPDATE');
        $bs->execute([$batchId]);
        $batch = $bs->fetch();
        if (!$batch || !in_array($batch['status'], ZHL_RETURN_OPEN_STATES, true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Dieser Vorgang ist bereits abgeschlossen.'];
        }
        $locationId = (int)$batch['location_id'];

        // Zusätzliche Geräte als eigene Zeilen anlegen (gelten sofort als „da").
        $rowIns = $pdo->prepare(
            "INSERT INTO zhl_self_return
                (batch_id, location_id, user_id, email, reference_number, resource_id,
                 reported_at, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'reported', ?)"
        );
        foreach ($added as $a) {
            $rid = (int)($a['resource_id'] ?? 0);
            if ($rid <= 0) {
                continue;
            }
            // Nur Geräte aus einer offenen Ausleihe (damit gelten auch hier die Ausschlüsse für
            // Pflicht-Rückgabe und Räume). Den Ablageort prüfen wir bewusst nicht: was das Team dort
            // vorfindet, ist zurück, auch wenn es eigentlich an den anderen Ort gehört hätte.
            $refs = array_filter(zhl_return_assignable_refs($rid), static fn($l): bool => $l !== null);
            $ref = (string)($a['ref'] ?? '');
            if ($ref === '' || !array_key_exists($ref, $refs)
                || zhl_return_ref_done($pdo, $ref) || zhl_return_already_reported($pdo, $ref, $rid)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Ein zusätzliches Gerät gehört zu keiner offenen Ausleihe. Bitte die Seite neu öffnen.'];
            }
            $rowIns->execute([$batchId, $locationId, $batch['user_id'], $batch['receipt_email'],
                $ref !== '' ? $ref : null, $rid, $batch['reported_at'], $now]);
            $decisions[(int)$pdo->lastInsertId()] = ['state' => 'ok', 'ref' => $ref, 'note' => ''];
        }

        $rs = $pdo->prepare('SELECT * FROM zhl_self_return WHERE batch_id = ? FOR UPDATE');
        $rs->execute([$batchId]);
        $rows = $rs->fetchAll();

        // Jede noch offene Zeile braucht eine Entscheidung.
        foreach ($rows as $r) {
            if (!in_array($r['status'], ['reported', 'missing'], true)) {
                continue;
            }
            $state = (string)($decisions[(int)$r['id']]['state'] ?? '');
            if (!in_array($state, ['ok', 'missing', 'none'], true)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Bitte für jedes Gerät angeben: da, fehlt oder nicht abgelegt.'];
            }
        }

        $checkIns = $pdo->prepare(
            "INSERT INTO zhl_handover_check
                (handover_token, reference_number, resource_id, type, overall_condition,
                 checked_by_user_id, condition_note, signature_name, created_at)
             VALUES (?, ?, ?, 'return', ?, ?, ?, ?, ?)"
        );
        $rowUpd = $pdo->prepare(
            'UPDATE zhl_self_return
                SET status = ?, reference_number = ?, handover_id = ?, check_note = ?,
                    confirmed_handover_check_id = ?
              WHERE id = ?'
        );
        $locLabel = (string)(zhl_return_location_by_id($locationId)['label'] ?? 'Ablageort');
        $perRef = [];
        $anyMissing = false;

        foreach ($rows as $r) {
            if (!in_array($r['status'], ['reported', 'missing'], true)) {
                continue;
            }
            $id = (int)$r['id'];
            $d = $decisions[$id];
            $state = (string)$d['state'];
            $rid = (int)$r['resource_id'];
            $ref = array_key_exists('ref', $d) ? (string)$d['ref'] : (string)($r['reference_number'] ?? '');
            if ($ref !== (string)($r['reference_number'] ?? '') && $ref !== '' && !array_key_exists($ref, zhl_return_assignable_refs($rid))) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Eine gewählte Buchung passt nicht zum Gerät. Bitte die Seite neu öffnen.'];
            }
            $note = mb_substr(trim((string)($d['note'] ?? '')), 0, 500);
            $handover = zhl_return_handover_for_ref($pdo, $ref);

            if ($state === 'ok') {
                $checkId = null;
                if ($ref !== '') {
                    $checkIns->execute([
                        $handover['handover_token'] ?? null,
                        $ref,
                        $rid ?: null,
                        'ok',
                        $checkerId > 0 ? $checkerId : null,
                        trim('Ablage ' . $locLabel . ', Vorgang #' . $batchId . ($note !== '' ? ': ' . $note : '')),
                        $checkerName !== '' ? mb_substr($checkerName, 0, 255) : null,
                        $now,
                    ]);
                    $checkId = (int)$pdo->lastInsertId();
                }
                $rowUpd->execute(['confirmed', $ref !== '' ? $ref : null, $handover['id'] ?? null,
                    $note !== '' ? $note : null, $checkId, $id]);
            } elseif ($state === 'missing') {
                $anyMissing = true;
                $rowUpd->execute(['missing', $ref !== '' ? $ref : null, $handover['id'] ?? null,
                    $note !== '' ? $note : null, null, $id]);
            } else {
                $rowUpd->execute(['cancelled', $r['reference_number'], $r['handover_id'],
                    $note !== '' ? $note : null, null, $id]);
                continue;
            }
            if ($ref !== '') {
                $perRef[$ref][$state][] = $rid;
            }
        }

        // Was in einer früheren Abgabe als „fehlt" offen blieb und jetzt da ist, dort mit erledigen,
        // sonst bliebe der alte Vorgang für immer „teilweise".
        $laterFound = $pdo->prepare(
            "UPDATE zhl_self_return
                SET status = 'confirmed',
                    check_note = LEFT(CONCAT(COALESCE(CONCAT(check_note, '; '), ''), ?), 500)
              WHERE reference_number = ? AND resource_id = ? AND status = 'missing' AND batch_id <> ?"
        );
        $otherBatches = $pdo->prepare(
            "SELECT DISTINCT batch_id FROM zhl_self_return
              WHERE reference_number = ? AND resource_id = ? AND status = 'missing' AND batch_id <> ?"
        );
        $touched = [];
        foreach ($perRef as $ref => $states) {
            foreach ($states['ok'] ?? [] as $rid) {
                $otherBatches->execute([(string)$ref, (int)$rid, $batchId]);
                $touched = array_merge($touched, array_map('intval', array_column($otherBatches->fetchAll(), 'batch_id')));
                $laterFound->execute(['nachgereicht mit Abgabe Nr. ' . $batchId, (string)$ref, (int)$rid, $batchId]);
            }
        }
        if (!empty($touched)) {
            zhl_return_batch_refresh($touched);
        }

        // Buchungen schließen, deren Geräte jetzt alle zurück sind.
        $refsOut = [];
        foreach ($perRef as $ref => $states) {
            $complete = zhl_return_ref_complete($pdo, (string)$ref);
            if ($complete) {
                zhl_return_close_ref($pdo, (string)$ref, $locationId, $now);
            }
            $refsOut[(string)$ref] = [
                'ok' => $states['ok'] ?? [],
                'missing' => $states['missing'] ?? [],
                'closed' => $complete,
            ];
        }

        $pdo->prepare(
            'UPDATE zhl_self_return_batch
                SET status = ?, checked_by_user_id = ?, checked_by_name = ?, checked_at = ?
              WHERE id = ?'
        )->execute([
            $anyMissing ? 'partial' : 'confirmed',
            $checkerId > 0 ? $checkerId : null,
            $checkerName !== '' ? mb_substr($checkerName, 0, 190) : null,
            $now,
            $batchId,
        ]);
        if ($checkNote !== '') {
            zhl_return_batch_append_note($pdo, $batchId, zhl_return_fmt_local($now) . ' ' . $checkerName . ': ' . mb_substr($checkNote, 0, 400));
        }

        $pdo->commit();
        return ['ok' => true, 'refs' => $refsOut, 'status' => $anyMissing ? 'partial' : 'confirmed'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('zhl_return_batch_confirm: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Speichern fehlgeschlagen. Bitte erneut versuchen.'];
    }
}

/** Zeile an die Prüf-Notiz eines Vorgangs anhängen (eine Zeile je Prüfung). */
function zhl_return_batch_append_note(PDO $pdo, int $batchId, string $line): void
{
    $pdo->prepare(
        "UPDATE zhl_self_return_batch
            SET check_note = LEFT(IF(check_note IS NULL OR check_note = '', ?, CONCAT(check_note, '\n', ?)), 1000)
          WHERE id = ?"
    )->execute([$line, $line, $batchId]);
}

/** Vorgang verwerfen (Test, Irrtum, nichts abgelegt). Buchungen bleiben unverändert. */
function zhl_return_batch_cancel(int $batchId, int $checkerId, string $checkerName, string $reason): bool
{
    $pdo = zhl_handover_db();
    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare(
            "UPDATE zhl_self_return_batch
                SET status = 'cancelled', checked_by_user_id = ?, checked_by_name = ?, checked_at = ?
              WHERE id = ? AND status IN ('open','partial')"
        );
        $upd->execute([$checkerId > 0 ? $checkerId : null, mb_substr($checkerName, 0, 190), $now, $batchId]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        zhl_return_batch_append_note($pdo, $batchId, zhl_return_fmt_local($now) . ' ' . $checkerName . ': verworfen, ' . mb_substr($reason, 0, 400));
        $pdo->prepare("UPDATE zhl_self_return SET status = 'cancelled' WHERE batch_id = ? AND status IN ('reported','missing')")
            ->execute([$batchId]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('zhl_return_batch_cancel: ' . $e->getMessage());
        return false;
    }
}

/** Vorgangsstatus nach Änderungen von außen (persönliche Checkliste) nachziehen. */
function zhl_return_batch_refresh(array $batchIds): void
{
    $pdo = zhl_handover_db();
    foreach (array_unique(array_map('intval', $batchIds)) as $bid) {
        if ($bid <= 0) {
            continue;
        }
        $c = $pdo->prepare(
            "SELECT SUM(status = 'reported') AS rep, SUM(status = 'missing') AS mis
               FROM zhl_self_return WHERE batch_id = ?"
        );
        $c->execute([$bid]);
        $cnt = $c->fetch() ?: ['rep' => 0, 'mis' => 0];
        if ((int)$cnt['rep'] > 0) {
            continue;
        }
        $pdo->prepare(
            "UPDATE zhl_self_return_batch SET status = ?, checked_at = COALESCE(checked_at, ?)
              WHERE id = ? AND status IN ('open','partial')"
        )->execute([(int)$cnt['mis'] > 0 ? 'partial' : 'confirmed', gmdate('Y-m-d H:i:s'), $bid]);
    }
}

// --------------------------------------------------------------------------------------------------
// Bestand: Anzeige in Geräte-/Rückgabe-Seiten und Bestätigung über die persönliche Checkliste
// --------------------------------------------------------------------------------------------------

/** Jüngste offene Ablage zu einer Rückgabe-Zeile (über handover_id oder Buchungsnummer), oder null. */
function zhl_return_self_for_handover(int $handoverId): ?array
{
    if ($handoverId <= 0) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare(
        "SELECT sr.*, l.label AS location_label
           FROM zhl_self_return sr
           LEFT JOIN zhl_return_location l ON l.id = sr.location_id
          WHERE sr.status = 'reported'
            AND (sr.handover_id = ?
                 OR sr.reference_number = (SELECT h.reference_number FROM zhl_booking_handover h WHERE h.id = ?))
          ORDER BY sr.reported_at DESC, sr.id DESC LIMIT 1"
    );
    $stmt->execute([$handoverId, $handoverId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Jüngste offene Ablage zu einem Gerät, oder null. */
function zhl_return_self_for_resource(int $resourceId): ?array
{
    if ($resourceId <= 0) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare(
        "SELECT sr.*, l.label AS location_label
           FROM zhl_self_return sr
           LEFT JOIN zhl_return_location l ON l.id = sr.location_id
          WHERE sr.resource_id = ? AND sr.status = 'reported'
          ORDER BY sr.reported_at DESC, sr.id DESC LIMIT 1"
    );
    $stmt->execute([$resourceId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Eine einzelne Ablage-Zeile (Altlinks zhl-return-photo.php?id=). */
function zhl_return_get(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare('SELECT * FROM zhl_self_return WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Persönliche Checkliste (zhl-handover-check.php) hat eine Rückgabe abgeschlossen: zugehörige
 * Ablagen als bestätigt markieren, je Gerät, und den Vorgangsstatus nachziehen. Best effort.
 */
function zhl_return_mark_confirmed_for_handover(int $handoverId, ?int $checkId, ?int $resourceId = null): void
{
    if ($handoverId <= 0) {
        return;
    }
    try {
        $pdo = zhl_handover_db();
        $refStmt = $pdo->prepare('SELECT reference_number FROM zhl_booking_handover WHERE id = ?');
        $refStmt->execute([$handoverId]);
        $ref = (string)($refStmt->fetchColumn() ?: '');

        $where = "(handover_id = ? OR (? <> '' AND reference_number = ?)) AND status IN ('reported','missing')";
        $params = [$handoverId, $ref, $ref];
        if ($resourceId !== null && $resourceId > 0) {
            $where .= ' AND (resource_id = ? OR resource_id IS NULL)';
            $params[] = $resourceId;
        }
        $sel = $pdo->prepare("SELECT DISTINCT batch_id FROM zhl_self_return WHERE $where");
        $sel->execute($params);
        $batchIds = array_map('intval', array_column($sel->fetchAll(), 'batch_id'));

        $upd = $pdo->prepare(
            "UPDATE zhl_self_return SET status = 'confirmed', confirmed_handover_check_id = ? WHERE $where"
        );
        $upd->execute(array_merge([$checkId], $params));
        zhl_return_batch_refresh($batchIds);
    } catch (Throwable $e) {
        error_log('zhl_return_mark_confirmed_for_handover: ' . $e->getMessage());
    }
}

/**
 * Ablagen bestätigen anhand derselben Schlüssel, mit denen die Checkliste die Rückgabe auf 'done'
 * setzt (Token bevorzugt, sonst Buchungsnummer). Best effort.
 */
function zhl_return_confirm_for_handover_keys(string $token, string $ref, ?int $resourceId, ?int $checkId): void
{
    try {
        $pdo = zhl_handover_db();
        if ($token !== '' && zhl_handover_valid_token($token)) {
            $sql = "SELECT id FROM zhl_booking_handover WHERE type='return' AND handover_token = ?";
            $params = [$token];
        } elseif ($ref !== '') {
            $sql = "SELECT id FROM zhl_booking_handover WHERE type='return' AND reference_number = ?";
            $params = [$ref];
        } else {
            return;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            zhl_return_mark_confirmed_for_handover((int)$r['id'], $checkId, $resourceId);
        }
    } catch (Throwable $e) {
        error_log('zhl_return_confirm_for_handover_keys: ' . $e->getMessage());
    }
}
