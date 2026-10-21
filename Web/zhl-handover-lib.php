<?php
/**
 * ZHL Übergabe-Modul — gemeinsame Helfer (kein direkter Web-Aufruf).
 *
 * Wird von Web/zhl-handover-select.php (Pull aus terminplaner) und
 * Web/zhl-handover-notify.php (optionaler Push) eingebunden. Hält die
 * Konfigurations-, HTTP- und DB-Logik an EINER Stelle.
 *
 * Bewusst leichtgewichtig (raw PDO aus config.php, wie Web/zhl-welcome.php) —
 * eindeutig ZHL-eigene Datei, upgrade-sicher, kein LibreBooking-Core.
 */

declare(strict_types=1);

if (!defined('ZHL_HANDOVER_LIB')) {
    define('ZHL_HANDOVER_LIB', 1);
}

/** Konfiguration laden (config/zhl-handover.php, sonst .example als Fallback). */
function zhl_handover_config(): array
{
    $root = dirname(__DIR__);
    $file = $root . '/config/zhl-handover.php';
    if (!is_readable($file)) {
        // Fallback nur als Struktur-Quelle; der Platzhalter-Key lässt jeden
        // terminplaner-Aufruf bewusst ins Leere laufen (kein stilles Fehlverhalten).
        error_log('zhl-handover: config/zhl-handover.php fehlt — nutze .example (Modul inaktiv).');
        $file = $root . '/config/zhl-handover.example.php';
    }
    $conf = require $file;
    return is_array($conf) ? $conf : [];
}

/** PDO auf die LibreBooking-DB (aus config/config.php). */
function zhl_handover_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $conf = require dirname(__DIR__) . '/config/config.php';
    $db = $conf['settings']['database'] ?? [];
    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $db['hostspec'] ?? '127.0.0.1', $db['name'] ?? ''),
        $db['user'] ?? '',
        $db['password'] ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    return $pdo;
}

/**
 * custom_attribute_id des Ressourcen-Attributs „Geräte-Typ" (Kategorie 4).
 *
 * Die ID ist NICHT stabil — sie hängt davon ab, in welcher Reihenfolge die Attribute in der
 * jeweiligen Installation angelegt wurden (auf media.zhl-ubt.de ist es 10, in älteren Ständen 15).
 * Deshalb wie im übrigen ZHL-Code über das LABEL auflösen, nie hart verdrahten. 0 = Attribut fehlt.
 */
function zhl_geraete_typ_attr_id(PDO $pdo): int
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }
    $stmt = $pdo->prepare(
        'SELECT custom_attribute_id FROM custom_attributes
         WHERE display_label = ? AND attribute_category = 4 ORDER BY custom_attribute_id'
    );
    $stmt->execute(['Geräte-Typ']);
    $ids = array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'custom_attribute_id'));
    // Auf display_label liegt kein UNIQUE — bei versehentlichen Duplikaten würde LIMIT 1 stillschweigend
    // irgendeine ID nehmen. Wir nehmen die kleinste und machen den Fall im Log sichtbar.
    if (count($ids) > 1) {
        error_log('zhl_geraete_typ_attr_id: „Geräte-Typ" existiert mehrfach (IDs ' . implode(',', $ids) . ') — nutze ' . $ids[0]);
    }
    $id = $ids[0] ?? 0;
    return $id;
}

/**
 * Alle Geräte EINER Buchung (Reservierung), Primärgerät zuerst.
 *
 * Kanonische Quelle ist `reservation_resources` — NICHT `zhl_booking_handover.resource_id`.
 * Dort steht bei Mehrgeräte-Buchungen nur ein Repräsentativgerät: Anjas Buchung über sechs
 * VR-Brillen hatte genau eine Handover-Zeile, und entsprechend nannte auch die Mahnung nur
 * eine Brille. Das PHP-seitige Pendant ist [[ZhlBookingDevices]] (Framework-DB statt PDO).
 *
 * @return array<int,array{id:int,name:string}>
 */
function zhl_booking_device_list(PDO $pdo, string $reference): array
{
    $reference = trim($reference);
    if ($reference === '') {
        return [];
    }
    $stmt = $pdo->prepare(
        'SELECT rr.resource_id AS id, r.name
           FROM reservation_instances ri
           JOIN reservation_resources rr ON rr.series_id = ri.series_id
           JOIN resources r ON r.resource_id = rr.resource_id
          WHERE ri.reference_number = ?
          ORDER BY rr.resource_level_id, r.name'
    );
    $stmt->execute([$reference]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
    }
    return $out;
}

/**
 * SQL-Ausdruck: Gerätenamen der Buchung, kommasepariert — für Listen und Kalender.
 *
 * Seit Migration 023 ist `zhl_booking_handover.resource_id` bei Abholung/Rückgabe NULL
 * („gilt für die ganze Buchung"). Die Namen kommen deshalb aus der Reservierung. Erwartet den
 * Alias `h` für zhl_booking_handover.
 */
function zhl_handover_devices_sql(): string
{
    return "(SELECT GROUP_CONCAT(r2.name ORDER BY rr2.resource_level_id, r2.name SEPARATOR ', ')
               FROM reservation_instances ri2
               JOIN reservation_resources rr2 ON rr2.series_id = ri2.series_id
               JOIN resources r2 ON r2.resource_id = rr2.resource_id
              WHERE ri2.reference_number = h.reference_number)";
}

/**
 * SQL-Ausdruck: Rückgabeorte der Buchung (distinkt) — Gegenstück zu zhl_handover_devices_sql().
 */
function zhl_handover_rueckgabeorte_sql(): string
{
    return "(SELECT GROUP_CONCAT(DISTINCT ue2.rueckgabeort SEPARATOR ' / ')
               FROM reservation_instances ri3
               JOIN reservation_resources rr3 ON rr3.series_id = ri3.series_id
               JOIN zhl_uebergabe ue2 ON ue2.resource_id = rr3.resource_id
              WHERE ri3.reference_number = h.reference_number AND ue2.rueckgabeort <> '')";
}

/** GET an einen terminplaner-Endpunkt; gibt dekodiertes JSON oder null zurück. */
function zhl_handover_get(string $path, array $query): ?array
{
    $conf = zhl_handover_config();
    $base = rtrim((string)($conf['terminplaner_base_url'] ?? ''), '/');
    $key = (string)($conf['terminplaner_api_key'] ?? '');
    $timeout = (int)($conf['http_timeout'] ?? 6);
    if ($base === '' || $key === '' || $key === 'REPLACE_WITH_CROSSBOOK_API_KEY') {
        return null;
    }

    $url = $base . $path . '?' . http_build_query($query);
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => "X-API-Key: $key\r\nUser-Agent: zhl-handover/1 (buchung.zhl-ubt.de)\r\n",
        'timeout' => $timeout,
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** Token-Format prüfen. */
function zhl_handover_valid_token(string $token): bool
{
    return (bool)preg_match('/^[A-Za-z0-9]{8,64}$/', $token);
}

/**
 * Übergabe-Buchungen für ein Token aus terminplaner ziehen und in
 * zhl_booking_handover als 'confirmed' upserten (Transaktion + Unique-Constraint
 * gegen Doppelbelegung). Gibt die bestätigten Typen zurück, z.B. ['pickup','return'].
 *
 * @return array{pickup: ?array, return: ?array} bestätigte Übergaben je Typ
 */
function zhl_handover_sync(string $token): array
{
    $result = ['pickup' => null, 'return' => null];
    if (!zhl_handover_valid_token($token)) {
        return $result;
    }

    $lookup = zhl_handover_get('/api/handover_lookup.php', ['token' => $token]);
    if (!$lookup || ($lookup['status'] ?? '') !== 'ok') {
        return $result;
    }

    $pdo = zhl_handover_db();
    $now = gmdate('Y-m-d H:i:s');

    foreach ($lookup['bookings'] ?? [] as $b) {
        $type = $b['handover_type'] ?? null;
        if (!in_array($type, ['pickup', 'return'], true)) {
            continue; // ohne klaren Typ nicht eintragen
        }
        // Upsert auf (handover_token, type) — Unique-Constraint verhindert Doppel.
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO zhl_booking_handover
                    (handover_token, type, terminplaner_booking_id, staff_member_id,
                     staff_role, scheduled_start_utc, scheduled_end_utc, status,
                     created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'confirmed', ?, ?)
                 ON DUPLICATE KEY UPDATE
                     terminplaner_booking_id = VALUES(terminplaner_booking_id),
                     staff_member_id = VALUES(staff_member_id),
                     staff_role = VALUES(staff_role),
                     scheduled_start_utc = VALUES(scheduled_start_utc),
                     scheduled_end_utc = VALUES(scheduled_end_utc),
                     status = 'confirmed',
                     updated_at = VALUES(updated_at)"
            );
            $stmt->execute([
                $token,
                $type,
                $b['booking_id'] ?? null,
                isset($b['staff_member_id']) ? (int)$b['staff_member_id'] : null,
                in_array($b['staff_role'] ?? '', ['primary', 'backup'], true) ? $b['staff_role'] : null,
                $b['start_utc'] ?? null,
                $b['end_utc'] ?? null,
                $now,
                $now,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('zhl_handover_sync: ' . $e->getMessage());
            continue;
        }
        $result[$type] = $b;
    }

    return $result;
}

/** User-ID, der ein Token erzeugt hat, oder null (Token noch nicht vergeben). */
function zhl_handover_token_owner(string $token): ?int
{
    if (!zhl_handover_valid_token($token)) {
        return null;
    }
    $stmt = zhl_handover_db()->prepare('SELECT user_id FROM zhl_handover_token WHERE handover_token = ?');
    $stmt->execute([$token]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * Token für einen User beanspruchen (idempotent). Gibt true zurück, wenn das Token
 * danach diesem User gehört (frisch beansprucht ODER ihm bereits gehörend), false,
 * wenn es einem anderen User gehört.
 */
function zhl_handover_claim_token(string $token, int $userId, ?string $ref): bool
{
    if (!zhl_handover_valid_token($token) || $userId <= 0) {
        return false;
    }
    $pdo = zhl_handover_db();
    $stmt = $pdo->prepare(
        'INSERT INTO zhl_handover_token (handover_token, user_id, reference_number, created_at)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE handover_token = handover_token' // no-op: nie Eigentümer überschreiben
    );
    $stmt->execute([$token, $userId, $ref, gmdate('Y-m-d H:i:s')]);
    return zhl_handover_token_owner($token) === $userId;
}

/** Strukturiertes Zubehör einer Ressource (resource_accessories ⋈ accessories). */
function zhl_handover_resource_accessories(int $resourceId): array
{
    $stmt = zhl_handover_db()->prepare(
        'SELECT a.accessory_id, a.accessory_name, ra.minimum_quantity, ra.maximum_quantity
         FROM resource_accessories ra JOIN accessories a ON a.accessory_id = ra.accessory_id
         WHERE ra.resource_id = ? ORDER BY a.accessory_name'
    );
    $stmt->execute([$resourceId]);
    return $stmt->fetchAll();
}

/**
 * Übergabe-Datensätze für die Admin-Übersicht „Persönliche Übergaben", gefiltert.
 * $upcomingOnly blendet erledigte/vergangene Termine aus (scheduled_start_utc < jetzt
 * UND status IN (done)) — 'requested'/'confirmed' ohne Termin oder in der Zukunft bleiben.
 */
function zhl_handover_list(
    ?string $status = null,
    ?string $type = null,
    ?string $ref = null,
    bool $upcomingOnly = false
): array {
    $devices = zhl_handover_devices_sql();
    // Eine Subquery genügt: resource_name IST bei pickup/return die Geräteliste (r.name ist dort
    // NULL). Sie zweimal zu berechnen kostete nur.
    $sql = "SELECT h.*, COALESCE(r.name, $devices) AS resource_name,
                   EXISTS(SELECT 1 FROM zhl_handover_check c
                          WHERE c.type = h.type
                            AND (c.reference_number = h.reference_number OR c.handover_token = h.handover_token)) AS has_check
            FROM zhl_booking_handover h
            LEFT JOIN resources r ON r.resource_id = h.resource_id
            WHERE 1=1";
    $params = [];
    if ($status !== null && in_array($status, ['requested', 'confirmed', 'done', 'cancelled'], true)) {
        $sql .= ' AND h.status = ?';
        $params[] = $status;
    }
    if ($type !== null && in_array($type, ['pickup', 'return', 'einf'], true)) {
        $sql .= ' AND h.type = ?';
        $params[] = $type;
    }
    if ($ref !== null && $ref !== '') {
        $sql .= ' AND h.reference_number = ?';
        $params[] = $ref;
    }
    if ($upcomingOnly) {
        $sql .= " AND h.status <> 'done'";
    }
    $sql .= ' ORDER BY h.updated_at DESC, h.id DESC LIMIT 200';
    $stmt = zhl_handover_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Ausleihenden-Namen zu einer Übergabe auflösen (Block D, Medienmanager-Tagesseite).
 *
 * Bevorzugt die LB-Reservierung über reference_number (zuverlässigste Quelle, da der
 * Eigentümer der Reservierung der Ausleihende ist):
 *   reference_number → reservation_instances → reservation_series.owner_id → users.
 * Fällt auf das handover_token zurück (zhl_handover_token.user_id → users), falls noch
 * keine reference_number nachgetragen wurde (Token wird beim Buchen vor der Reservierung
 * gewählt). Gibt einen menschenlesbaren Namen oder '' zurück.
 */
function zhl_handover_borrower_name(?string $reference, ?string $token): string
{
    $pdo = zhl_handover_db();

    $fmt = static function ($row): string {
        if (!$row) {
            return '';
        }
        $name = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));
        if ($name === '') {
            $name = (string)($row['username'] ?? $row['email'] ?? '');
        }
        return $name;
    };

    if ($reference !== null && $reference !== '') {
        $stmt = $pdo->prepare(
            'SELECT u.fname, u.lname, u.username, u.email
             FROM reservation_instances ri
             JOIN reservation_series rs ON rs.series_id = ri.series_id
             JOIN users u ON u.user_id = rs.owner_id
             WHERE ri.reference_number = ?
             LIMIT 1'
        );
        $stmt->execute([$reference]);
        $name = $fmt($stmt->fetch());
        if ($name !== '') {
            return $name;
        }
    }

    if ($token !== null && zhl_handover_valid_token($token)) {
        $stmt = $pdo->prepare(
            'SELECT u.fname, u.lname, u.username, u.email
             FROM zhl_handover_token t
             JOIN users u ON u.user_id = t.user_id
             WHERE t.handover_token = ?
             LIMIT 1'
        );
        $stmt->execute([$token]);
        return $fmt($stmt->fetch());
    }

    return '';
}

/** Konfigurierte Übergabe-Typ-Labels (terminplaner-Kategorienamen) — wie im Buchungsflow (ZhlBookPresenter::handoverTypeLabels). */
function zhl_handover_type_labels(): array
{
    $c = zhl_handover_config();
    if (!empty($c['handover_type_labels']) && is_array($c['handover_type_labels'])) {
        $labels = array_values(array_filter(array_map('strval', $c['handover_type_labels']), fn($l) => $l !== ''));
        if ($labels) {
            return $labels;
        }
    }
    $defaults = ['Übergabe Medien', 'Medienübergabe', 'Abholung/Abgabe'];
    $legacy = !empty($c['handover_type_label']) ? (string)$c['handover_type_label'] : null;
    if ($legacy !== null && !in_array($legacy, $defaults, true)) {
        $defaults[] = $legacy;
    }
    return $defaults;
}

/**
 * terminplaner member_id -> ['name' => ?string, 'role' => 'primary'|'backup'] für alle
 * Übergabe-Typ-Labels (Spalte „Zuständig", Ausleihen-Übersicht). Best-effort: bei
 * Konfig-/Netzwerkfehler leere Map — der Aufrufer fällt dann auf staff_role zurück.
 *
 * @return array<int,array{name:?string,role:string}>
 */
function zhl_handover_staff_names(array $typeLabels): array
{
    require_once ROOT_DIR . 'Presenters/ZhlTerminplaner.php';
    $map = [];
    foreach ($typeLabels as $label) {
        $resp = ZhlTerminplaner::Request('GET', '/api/lesson_slots.php', ['type_label' => $label]);
        if (!$resp || !is_array($resp['members'] ?? null)) {
            continue;
        }
        foreach ($resp['members'] as $mem) {
            $id = isset($mem['member_id']) ? (int)$mem['member_id'] : 0;
            if ($id <= 0 || isset($map[$id])) {
                continue;
            }
            $map[$id] = [
                'name' => trim((string)($mem['member_name'] ?? '')) ?: null,
                'role' => ($mem['handover_role'] ?? 'backup') === 'primary' ? 'primary' : 'backup',
            ];
        }
    }
    // lesson_slots.php liefert nur Personen, die GERADE freie Termine haben und aktiv sind. Ohne
    // Gedächtnis stand dann „Hilfskraft" statt des Namens (Ashqi Ahmed, 2026-10-21). Deshalb jeden
    // gesehenen Namen merken (zhl_tp_member, Migration 039) und fehlende aus dem Gedächtnis ergänzen.
    zhl_tp_member_remember($map);
    foreach (zhl_tp_member_all() as $id => $known) {
        if (!isset($map[$id])) {
            $map[$id] = $known;
        } elseif ($map[$id]['name'] === null) {
            $map[$id]['name'] = $known['name'];
        }
    }
    return $map;
}

/** Gesehene Terminplaner-Namen festhalten. Best effort: ohne Tabelle (vor Migration 039) still nichts. */
function zhl_tp_member_remember(array $map): void
{
    try {
        $st = zhl_handover_db()->prepare(
            'INSERT INTO zhl_tp_member (member_id, name, role, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE name = VALUES(name), role = VALUES(role), updated_at = VALUES(updated_at)'
        );
        foreach ($map as $id => $m) {
            if ((int)$id > 0 && ($m['name'] ?? null) !== null) {
                $st->execute([(int)$id, mb_substr((string)$m['name'], 0, 190), (string)$m['role']]);
            }
        }
    } catch (Throwable $e) {
        Log::Debug('ZHL: zhl_tp_member nicht beschreibbar: %s', $e->getMessage());
    }
}

/** @return array<int,array{name:?string,role:string}> alle gemerkten Namen (leer, wenn die Tabelle fehlt). */
function zhl_tp_member_all(): array
{
    $out = [];
    try {
        foreach (zhl_handover_db()->query('SELECT member_id, name, role FROM zhl_tp_member') as $r) {
            $out[(int)$r['member_id']] = [
                'name' => trim((string)$r['name']) ?: null,
                'role' => ($r['role'] ?? '') === 'primary' ? 'primary' : 'backup',
            ];
        }
    } catch (Throwable $e) {
        Log::Debug('ZHL: zhl_tp_member nicht lesbar: %s', $e->getMessage());
    }
    return $out;
}

/**
 * SQL-Fragment: korrelierte Subqueries, die Name + E-Mail des Ausleihenden zu einer
 * zhl_booking_handover-Zeile (Alias `h`) auflösen — ohne Join-Fan-out und ohne GROUP BY
 * (MySQL-8-ONLY_FULL_GROUP_BY-sicher). Bevorzugt die LB-Reservierung über reference_number,
 * Fallback auf den Token-Eigentümer (zhl_handover_token). Liefert die Spalten
 * `borrower_name` (kann NULL/'' sein → in PHP auf username/email zurückfallen) und
 * `borrower_email`.
 */
function zhl_handover_borrower_sql(): string
{
    $nameFromRef =
        "SELECT NULLIF(TRIM(CONCAT(COALESCE(u.fname,''),' ',COALESCE(u.lname,''))),'')
         FROM reservation_instances ri
         JOIN reservation_series rs ON rs.series_id = ri.series_id
         JOIN users u ON u.user_id = rs.owner_id
         WHERE ri.reference_number = h.reference_number LIMIT 1";
    $nameFromTok =
        "SELECT NULLIF(TRIM(CONCAT(COALESCE(u.fname,''),' ',COALESCE(u.lname,''))),'')
         FROM zhl_handover_token t JOIN users u ON u.user_id = t.user_id
         WHERE t.handover_token = h.handover_token LIMIT 1";
    $mailFromRef =
        "SELECT u.email FROM reservation_instances ri
         JOIN reservation_series rs ON rs.series_id = ri.series_id
         JOIN users u ON u.user_id = rs.owner_id
         WHERE ri.reference_number = h.reference_number LIMIT 1";
    $mailFromTok =
        "SELECT u.email FROM zhl_handover_token t JOIN users u ON u.user_id = t.user_id
         WHERE t.handover_token = h.handover_token LIMIT 1";
    return "COALESCE(($nameFromRef), ($nameFromTok)) AS borrower_name,
            COALESCE(($mailFromRef), ($mailFromTok)) AS borrower_email";
}

/**
 * Geplante Übergaben/Rückgaben/Einführungen in einem UTC-Zeitfenster (Admin-Übersicht).
 *
 * Liefert alle nicht-stornierten zhl_booking_handover-Zeilen mit scheduled_start_utc in
 * [$startUtc, $endUtc), inkl. Gerätename, Default-Rückgabeort und Name+E-Mail des
 * Ausleihenden (zhl_handover_borrower_sql). $type optional auf 'pickup'|'return'|'einf'
 * filtern. Chronologisch sortiert.
 *
 * @return array<int,array<string,mixed>>
 */
function zhl_handover_planned(string $startUtc, string $endUtc, ?string $type = null): array
{
    $borrower = zhl_handover_borrower_sql();
    $devices = zhl_handover_devices_sql();
    $orte = zhl_handover_rueckgabeorte_sql();
    $sql =
        "SELECT h.id, h.handover_token, h.reference_number, h.resource_id, h.type, h.status,
                h.scheduled_start_utc, h.scheduled_end_utc, h.staff_role, h.terminplaner_booking_id,
                COALESCE(r.name, $devices) AS resource_name,
                COALESCE(ue.rueckgabeort, $orte) AS rueckgabeort,
                $borrower
         FROM zhl_booking_handover h
         LEFT JOIN resources r ON r.resource_id = h.resource_id
         LEFT JOIN zhl_uebergabe ue ON ue.resource_id = h.resource_id
         WHERE h.status <> 'cancelled'
           AND h.scheduled_start_utc IS NOT NULL
           AND h.scheduled_start_utc >= ? AND h.scheduled_start_utc < ?";
    $params = [$startUtc, $endUtc];
    if (in_array($type, ['pickup', 'return', 'einf'], true)) {
        $sql .= ' AND h.type = ?';
        $params[] = $type;
    }
    $sql .= ' ORDER BY h.scheduled_start_utc, h.type, h.id';
    $stmt = zhl_handover_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Resource-IDs der Studios für den Kalender-Feed: Videostudio (Name enthält „Videostudio", wie bisher) + genau „ZHL Podcaststudio". */
function zhl_videostudio_resource_ids(): array
{
    $stmt = zhl_handover_db()->query(
        "SELECT resource_id FROM resources WHERE name LIKE '%Videostudio%' OR name = 'ZHL Podcaststudio' ORDER BY resource_id"
    );
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Videostudio-Reservierungen in einem UTC-Zeitfenster (für den Kalender-Feed).
 *
 * Echte Buchungen des Studios selbst (nicht nur Übergaben), damit das ZHL-Team im
 * abonnierten Outlook-Kalender die Studio-Belegung sieht. status_id IN (Created, Pending).
 *
 * @return array<int,array<string,mixed>>
 */
function zhl_studio_reservations(string $startUtc, string $endUtc): array
{
    $ids = zhl_videostudio_resource_ids();
    if (empty($ids)) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sql =
        "SELECT ri.reservation_instance_id, ri.reference_number, ri.start_date, ri.end_date,
                rs.title, rs.description, rs.status_id,
                r.name AS resource_name,
                TRIM(CONCAT(COALESCE(u.fname,''),' ',COALESCE(u.lname,''))) AS owner_name,
                u.email AS owner_email
         FROM reservation_instances ri
         JOIN reservation_series rs ON rs.series_id = ri.series_id
         JOIN reservation_resources rr ON rr.series_id = rs.series_id AND rr.resource_id IN ($in)
         JOIN resources r ON r.resource_id = rr.resource_id
         LEFT JOIN users u ON u.user_id = rs.owner_id
         -- ReservationStatus: Created=1, Pending=3 (siehe Domain/Values/ReservationStatus.php);
         -- Literale, damit diese ZHL-Lib ohne vollen Framework-Bootstrap nutzbar bleibt.
         WHERE rs.status_id IN (1, 3)
           -- Overlap statt nur Start im Fenster: auch Buchungen, die vor dem Fenster
           -- starten und hineinlaufen (z. B. mehrtägige Studio-Belegung), erfassen.
           AND ri.start_date < ? AND ri.end_date > ?
         ORDER BY ri.start_date, ri.reservation_instance_id";
    $params = array_merge($ids, [$endUtc, $startUtc]);
    $stmt = zhl_handover_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Aktuell offene Rückgabe eines Geräts (Block D3, Material-QR-Scan-Ziel).
 * = type='return', status IN ('requested','confirmed'), älteste Soll-Rückgabe zuerst.
 * Gibt die Zeile (inkl. resource_name + rueckgabeort) oder null zurück.
 *
 * @return array<string,mixed>|null
 */
function zhl_handover_open_return_for_resource(int $resourceId): ?array
{
    if ($resourceId <= 0) {
        return null;
    }
    // Bei Mehrgeräte-Buchungen trägt die EINE Rückgabe-Zeile nur ein Repräsentativgerät. Wer den
    // QR-Code auf einer der anderen fünf Brillen scannte, fand deshalb „keine offene Rückgabe".
    // Deshalb zusätzlich über die Reservierung suchen — die exakte Treffer-Zeile bleibt bevorzugt.
    $stmt = zhl_handover_db()->prepare(
        "SELECT h.id, h.handover_token, h.reference_number, h.resource_id, h.status,
                h.scheduled_start_utc, h.scheduled_end_utc,
                -- Der Nutzer hält das GESCANNTE Gerät in der Hand — dessen Name und Ablageort
                -- gehören auf den Bildschirm, nicht die des Repräsentativgeräts der Zeile.
                COALESCE(rq.name, r.name) AS resource_name,
                COALESCE(uq.rueckgabeort, u.rueckgabeort) AS rueckgabeort,
                (h.resource_id = ?) AS exact_match
         FROM zhl_booking_handover h
         LEFT JOIN resources r ON r.resource_id = h.resource_id
         LEFT JOIN zhl_uebergabe u ON u.resource_id = h.resource_id
         LEFT JOIN resources rq ON rq.resource_id = ?
         LEFT JOIN zhl_uebergabe uq ON uq.resource_id = ?
         WHERE h.type = 'return'
           AND h.status IN ('requested','confirmed')
           AND (
                 h.resource_id = ?
                 OR EXISTS (
                      SELECT 1 FROM reservation_instances ri
                        JOIN reservation_resources rr ON rr.series_id = ri.series_id
                       WHERE ri.reference_number = h.reference_number
                         AND rr.resource_id = ?
                    )
               )
         ORDER BY exact_match DESC, h.scheduled_end_utc IS NULL, h.scheduled_end_utc, h.id
         LIMIT 1"
    );
    $stmt->execute([$resourceId, $resourceId, $resourceId, $resourceId, $resourceId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Aktueller Bestätigungsstatus eines Tokens aus der DB (ohne terminplaner-Aufruf). */
function zhl_handover_status(string $token): array
{
    $status = ['pickup' => false, 'return' => false];
    if (!zhl_handover_valid_token($token)) {
        return $status;
    }
    $pdo = zhl_handover_db();
    $stmt = $pdo->prepare(
        "SELECT type FROM zhl_booking_handover
         WHERE handover_token = ? AND status IN ('confirmed','done')"
    );
    $stmt->execute([$token]);
    foreach ($stmt->fetchAll() as $row) {
        if (isset($status[$row['type']])) {
            $status[$row['type']] = true;
        }
    }
    return $status;
}

/**
 * Wenn Rückgabe für eine reference_number bestätigt wird (status='done'),
 * die Reservierung auf das tatsächliche Rückgabedatum verkürzen.
 * Verhindert, dass das Medium gesperrt bleibt, obwohl es physisch zurück ist.
 * Best-effort: Fehler werden geloggt, nicht geworfen (kein Abbruch der Rückgabe-Bestätigung).
 */
function zhl_handover_shorten_reservation_on_return(string $reference, ?string $effectiveUtc = null): void
{
    if (!$reference || $reference === '') {
        return;
    }
    try {
        $pdo = zhl_handover_db();
        // Nur handeln, wenn es überhaupt eine ERLEDIGTE Rückgabe für diese Buchung gibt.
        $stmt = $pdo->prepare(
            "SELECT 1 FROM zhl_booking_handover
             WHERE reference_number = ? AND type = 'return' AND status = 'done' LIMIT 1"
        );
        $stmt->execute([$reference]);
        if ($stmt->fetch() === false) {
            return;
        }
        // Die Reservierung endet zum TATSÄCHLICHEN Rückgabe-Zeitpunkt (= Bestätigung, i.d.R. jetzt),
        // NICHT zum geplanten Termin (scheduled_end_utc). Sonst bliebe ein VORZEITIG zurückgegebenes
        // Gerät bis zum ursprünglich vereinbarten Rückgabetermin gesperrt (der eigentliche Bug).
        // LEAST verhindert versehentliche Verlängerung; der start_date-Guard verhindert ein
        // invertiertes Intervall (end_date < start_date).
        $eff = $effectiveUtc ?: gmdate('Y-m-d H:i:s');
        $resStmt = $pdo->prepare(
            "UPDATE reservation_instances
             SET end_date = LEAST(end_date, ?)
             WHERE reference_number = ? AND end_date > ? AND ? > start_date"
        );
        $resStmt->execute([$eff, $reference, $eff, $eff]);
    } catch (Throwable $e) {
        error_log('zhl_handover_shorten_reservation_on_return: ' . $e->getMessage());
    }
}

/**
 * Beendet eine Ausleihe SOFORT (Admin-Aktion aus der „Derzeit ausgeliehen"-Ansicht):
 * markiert offene Rückgabe(n) dieser Buchung als erledigt UND verkürzt die native Reservierung
 * auf JETZT — das Gerät ist damit ab sofort wieder buchbar. Anders als
 * zhl_handover_shorten_reservation_on_return() ist die Verkürzung NICHT an eine bereits erledigte
 * Rückgabe gebunden (der Admin bestätigt hier aktiv „Gerät ist zurück"). Eine Transaktion,
 * idempotent (Re-Lauf ändert nichts mehr). Wirft bei DB-Fehler (Aufrufer zeigt Fehler an).
 *
 * @return array{handovers_done:int, reservations_shortened:int}
 */
function zhl_handover_end_loan_now(string $reference, ?string $nowUtc = null): array
{
    $out = ['handovers_done' => 0, 'reservations_shortened' => 0];
    if ($reference === '') {
        return $out;
    }
    $pdo = zhl_handover_db();
    $now = $nowUtc ?: gmdate('Y-m-d H:i:s');
    $inTxn = false;
    try {
        $pdo->beginTransaction();
        $inTxn = true;

        // (1) Offene Rückgabe(n) dieser Buchung als erledigt markieren (Status/Anzeige-Konsistenz).
        $h = $pdo->prepare(
            "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
             WHERE reference_number = ? AND type = 'return' AND status <> 'done'"
        );
        $h->execute([$now, $reference]);
        $out['handovers_done'] = $h->rowCount();

        // (2) Native Reservierung auf JETZT verkürzen (= echte Verfügbarkeit). LEAST verhindert
        //     Verlängerung; der start_date-Guard verhindert ein invertiertes Intervall.
        $r = $pdo->prepare(
            "UPDATE reservation_instances SET end_date = LEAST(end_date, ?)
             WHERE reference_number = ? AND end_date > ? AND ? > start_date"
        );
        $r->execute([$now, $reference, $now, $now]);
        $out['reservations_shortened'] = $r->rowCount();

        $pdo->commit();
    } catch (Throwable $e) {
        if ($inTxn) {
            try {
                $pdo->rollBack();
            } catch (Throwable $e2) {
                // ignore
            }
        }
        error_log('zhl_handover_end_loan_now: ' . $e->getMessage());
        throw $e;
    }
    return $out;
}
