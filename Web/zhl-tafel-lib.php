<?php
/**
 * ZHL iPad-Übersicht („Tafel"): Daten für zhl-tafel.php (Paul, 2026-12-06).
 *
 * Ein iPad neben den Medien zeigt ohne Login, was gerade verliehen ist und bei wem, was an den
 * Ablageorten (Cateringwagen, Videostudio) liegt oder angekündigt ist und was in den nächsten
 * Tagen ausgegeben wird. Zugang nur über einen langen Zufallstoken im Link
 * (zhl_settings.tafel_token), den ein Admin in der Ablageort-Verwaltung erzeugt, erneuert oder
 * abschaltet. Nur lesend.
 *
 * Datenlage, an der sich die Anzeige orientiert (Dump 2026-12-06):
 *   - Grundmenge sind die nativen Reservierungen (status Created oder Pending, Räume ausgenommen).
 *     Pending zählt mit: neun laufende Ausleihen waren noch nicht genehmigt, aber schon draußen.
 *   - Die tatsächliche Ausgabe wird fast nie protokolliert (1 Ausgabe-Check bis heute). „Ausgabe"
 *     zeigt deshalb vorrangig das Protokoll, sonst den gebuchten Termin (Person + Zeit) mit dem
 *     Vermerk „laut Termin".
 *   - Rückgaben per Termin werden fast nie als erledigt markiert. Abgelaufene Buchungen ohne
 *     erfasste Rückgabe stehen deshalb in einer eigenen, kurzen Liste (7 Tage).
 *
 * Raw PDO via zhl_handover_db(); keine Session, keine Mails, keine Schreibzugriffe außer dem Token.
 */

declare(strict_types=1);

require_once(__DIR__ . '/zhl-return-lib.php');

/** Schlüssel in zhl_settings. Leer = Übersicht abgeschaltet. */
const ZHL_TAFEL_TOKEN_KEY = 'tafel_token';
/** 24 Zufallsbytes = 48 Hex-Zeichen. */
const ZHL_TAFEL_TOKEN_BYTES = 24;
/** Vorschau: Ausgaben und Ablage-Ankündigungen der nächsten Tage. */
const ZHL_TAFEL_AHEAD_DAYS = 7;
/** Rückblick: abgelaufene Buchungen ohne erfasste Rückgabe. */
const ZHL_TAFEL_OVERDUE_DAYS = 7;
const ZHL_TAFEL_SECONDS_PER_DAY = 86400;

// --------------------------------------------------------------------------------------------------
// Token
// --------------------------------------------------------------------------------------------------

/** Aktueller Token oder '' (abgeschaltet). */
function zhl_tafel_token(): string
{
    $t = trim(zhl_return_setting(ZHL_TAFEL_TOKEN_KEY));
    return preg_match('/^[a-f0-9]{' . (ZHL_TAFEL_TOKEN_BYTES * 2) . '}$/', $t) === 1 ? $t : '';
}

/** Prüft einen Token aus dem Link in konstanter Zeit. */
function zhl_tafel_token_ok(string $given): bool
{
    $stored = zhl_tafel_token();
    return $stored !== '' && $given !== '' && hash_equals($stored, $given);
}

/** Neuen Token erzeugen; der alte Link ist damit sofort ungültig. */
function zhl_tafel_token_new(): string
{
    $t = bin2hex(random_bytes(ZHL_TAFEL_TOKEN_BYTES));
    zhl_return_setting_set(ZHL_TAFEL_TOKEN_KEY, $t);
    return $t;
}

/** Übersicht abschalten (Link ungültig, bis ein neuer erzeugt wird). */
function zhl_tafel_token_off(): void
{
    zhl_return_setting_set(ZHL_TAFEL_TOKEN_KEY, '');
}

/**
 * Mailadressen in angezeigtem Text auf den lokalen Teil kürzen. Zentral in der Ausgabe, weil
 * Namen aus mehreren Quellen kommen (Termin-Angebote, Freitext der Abgabe), die bei fehlendem
 * Namen die volle Adresse tragen.
 */
function zhl_tafel_no_mail(string $s): string
{
    return (string)preg_replace('/([A-Za-z0-9._%+\-]+)@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u', '$1', $s);
}

// --------------------------------------------------------------------------------------------------
// Zeit
// --------------------------------------------------------------------------------------------------

function zhl_tafel_tz(): DateTimeZone
{
    static $tz = null;
    if ($tz === null) {
        $name = 'Europe/Berlin';
        try {
            $name = (string)Configuration::Instance()->GetDefaultTimezone() ?: $name;
        } catch (Throwable $e) {
            // Fallback
        }
        try {
            $tz = new DateTimeZone($name);
        } catch (Throwable $e) {
            $tz = new DateTimeZone('Europe/Berlin');
        }
    }
    return $tz;
}

/** UTC-String → lokale DateTimeImmutable oder null. */
function zhl_tafel_local(?string $utc): ?DateTimeImmutable
{
    if ($utc === null || trim($utc) === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(zhl_tafel_tz());
    } catch (Throwable $e) {
        return null;
    }
}

/** „Mo 08.12. 14:00", heute als „heute 14:00", morgen als „morgen 14:00". */
function zhl_tafel_when(?DateTimeImmutable $d, ?DateTimeImmutable $now = null): string
{
    if ($d === null) {
        return '';
    }
    $now ??= new DateTimeImmutable('now', zhl_tafel_tz());
    $days = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    $time = $d->format('H:i');
    $dayKey = $d->format('Y-m-d');
    if ($dayKey === $now->format('Y-m-d')) {
        return 'heute ' . $time;
    }
    if ($dayKey === $now->modify('+1 day')->format('Y-m-d')) {
        return 'morgen ' . $time;
    }
    if ($dayKey === $now->modify('-1 day')->format('Y-m-d')) {
        return 'gestern ' . $time;
    }
    $label = $days[(int)$d->format('w')] . ' ' . $d->format('d.m.');
    if ($d->format('Y') !== $now->format('Y')) {
        $label .= $d->format('Y');
    }
    return $label . ' ' . $time;
}

/** Nur Datum: „Mo 08.12." (Jahr, wenn anders als heute). */
function zhl_tafel_day(?DateTimeImmutable $d, ?DateTimeImmutable $now = null): string
{
    if ($d === null) {
        return '';
    }
    $now ??= new DateTimeImmutable('now', zhl_tafel_tz());
    $days = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
    $label = $days[(int)$d->format('w')] . ' ' . $d->format('d.m.');
    return $d->format('Y') !== $now->format('Y') ? $label . $d->format('Y') : $label;
}

/** Buchungsdauer in angefangenen Kalendertagen, „1 Tag" / „8 Tage". */
function zhl_tafel_duration(DateTimeImmutable $start, DateTimeImmutable $end): string
{
    $days = (int)$start->setTime(0, 0)->diff($end->setTime(0, 0))->days + 1;
    if ($end->format('H:i:s') === '00:00:00' && $days > 1) {
        $days--; // endet um Mitternacht: der Folgetag zählt nicht
    }
    return $days === 1 ? '1 Tag' : $days . ' Tage';
}

// --------------------------------------------------------------------------------------------------
// Daten
// --------------------------------------------------------------------------------------------------

/**
 * Alles für die Tafel in einem Aufruf.
 *
 * @return array{
 *   now: DateTimeImmutable,
 *   active: array<int,array<string,mixed>>,
 *   overdue: array<int,array<string,mixed>>,
 *   upcoming: array<int,array<string,mixed>>,
 *   locations: array<int,array<string,mixed>>
 * }
 */
function zhl_tafel_data(?DateTimeImmutable $nowUtc = null): array
{
    $pdo = zhl_handover_db();
    $nowUtc ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowLocal = $nowUtc->setTimezone(zhl_tafel_tz());
    $nowStr = $nowUtc->format('Y-m-d H:i:s');
    $fromStr = $nowUtc->modify('-' . ZHL_TAFEL_OVERDUE_DAYS . ' days')->format('Y-m-d H:i:s');
    $untilStr = $nowUtc->modify('+' . ZHL_TAFEL_AHEAD_DAYS . ' days')->format('Y-m-d H:i:s');

    // Grundmenge: Buchungen, die gerade laufen, in den nächsten Tagen beginnen oder in den letzten
    // Tagen abgelaufen sind. Endet eine Buchung nach erfasster Rückgabe, kürzt das Return-Shortening
    // sie auf den Rückgabezeitpunkt; sie fällt dann über das 'done' unten aus der Überfällig-Liste.
    $stmt = $pdo->prepare(
        'SELECT ri.reservation_instance_id, ri.reference_number, ri.start_date, ri.end_date,
                rs.series_id, rs.status_id, u.fname, u.lname, u.email
           FROM reservation_instances ri
           JOIN reservation_series rs ON rs.series_id = ri.series_id
           LEFT JOIN users u ON u.user_id = rs.owner_id
          WHERE rs.status_id IN (?, ?)
            AND ri.end_date > ? AND ri.start_date < ?
          ORDER BY ri.end_date, ri.reservation_instance_id'
    );
    $stmt->execute([ReservationStatus::Created, ReservationStatus::Pending, $fromStr, $untilStr]);
    $instances = $stmt->fetchAll();

    $seriesIds = [];
    $refs = [];
    foreach ($instances as $i) {
        $seriesIds[(int)$i['series_id']] = true;
        $refs[(string)$i['reference_number']] = true;
    }
    $seriesIds = array_keys($seriesIds);
    $refs = array_values(array_filter(array_map('strval', array_keys($refs)), static fn(string $r): bool => $r !== ''));

    $devices = zhl_tafel_devices($pdo, $seriesIds);
    $handovers = zhl_tafel_handovers($pdo, $refs);
    $checks = zhl_tafel_pickup_checks($pdo, $refs);
    $requests = zhl_tafel_termin_requests($pdo, $refs);
    $transport = zhl_tafel_transport($pdo, $refs);
    $dropped = zhl_return_open_by_refs($refs);
    $staff = zhl_tp_member_all();
    $locLabels = [];
    foreach (zhl_return_locations_all() as $l) {
        $locLabels[(int)$l['id']] = (string)$l['label'];
    }

    $active = [];
    $overdue = [];
    $upcoming = [];
    $announced = []; // location_id => Zeilen
    foreach ($instances as $i) {
        $sid = (int)$i['series_id'];
        $ref = (string)$i['reference_number'];
        $devs = $devices[$sid] ?? [];
        if (!$devs) {
            continue; // nur Räume (Video-/Podcaststudio)
        }
        $start = zhl_tafel_local((string)$i['start_date']);
        $end = zhl_tafel_local((string)$i['end_date']);
        if ($start === null || $end === null) {
            continue;
        }
        $h = $handovers[$ref] ?? [];
        $returnRow = $h['return'] ?? null;
        $returnDone = $returnRow !== null && ($returnRow['status'] ?? '') === 'done';

        $row = [
            'ref' => $ref,
            'devices' => array_column($devs, 'name'),
            'borrower' => zhl_tafel_borrower($i),
            'pending' => (int)$i['status_id'] === ReservationStatus::Pending,
            'start' => $start,
            'end' => $end,
            'startLabel' => zhl_tafel_when($start, $nowLocal),
            'endLabel' => zhl_tafel_when($end, $nowLocal),
            'startDay' => zhl_tafel_day($start, $nowLocal),
            'endDay' => zhl_tafel_day($end, $nowLocal),
            'duration' => zhl_tafel_duration($start, $end),
            'endsToday' => $end->format('Y-m-d') === $nowLocal->format('Y-m-d'),
            'einf' => isset($h['einf']),
            'pickup' => zhl_tafel_pickup_info($h['pickup'] ?? null, $checks[$ref] ?? null, $requests[$ref]['pickup'] ?? null, $transport[$ref] ?? null, $staff, $nowLocal),
            'return' => zhl_tafel_return_info($returnRow, $requests[$ref]['return'] ?? null, $transport[$ref] ?? null, $staff, $locLabels, $dropped[$ref] ?? null, $nowLocal),
            'droppedAt' => $dropped[$ref]['location_label'] ?? null,
        ];

        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();
        $nowTs = $nowUtc->getTimestamp();
        if ($endTs <= $nowTs) {
            // Abgelaufen: nur, wenn keine Rückgabe erfasst und nichts am Ablageort gemeldet ist.
            if (!$returnDone && $row['droppedAt'] === null) {
                $overdue[] = $row;
            }
        } elseif ($startTs <= $nowTs) {
            $active[] = $row;
        } else {
            $upcoming[] = $row;
        }

        // Ablage angekündigt, aber noch nicht gemeldet: gehört auf die Kachel des Ortes.
        if ($returnRow !== null && ($returnRow['return_mode'] ?? '') === 'ablage' && !$returnDone
            && $row['droppedAt'] === null && $startTs <= $nowTs) {
            $locId = (int)($returnRow['return_location_id'] ?? 0);
            $planned = zhl_tafel_local($returnRow['scheduled_start_utc'] ?? null);
            if ($locId > 0 && ($planned === null || $planned->getTimestamp() <= $nowUtc->modify('+' . ZHL_TAFEL_AHEAD_DAYS . ' days')->getTimestamp())) {
                $announced[$locId][] = [
                    'devices' => $row['devices'],
                    'borrower' => $row['borrower'],
                    'plannedLabel' => $planned !== null ? zhl_tafel_when($planned, $nowLocal) : '',
                    'late' => $planned !== null && $planned->getTimestamp() < $nowTs,
                    'sortKey' => $planned !== null ? $planned->format('YmdHi') : '999999999999',
                ];
            }
        }
    }

    usort($active, static fn(array $a, array $b): int => [$a['end'], $a['ref']] <=> [$b['end'], $b['ref']]);
    usort($overdue, static fn(array $a, array $b): int => [$a['end'], $a['ref']] <=> [$b['end'], $b['ref']]);
    usort($upcoming, static fn(array $a, array $b): int => [zhl_tafel_pickup_sort($a), $a['ref']] <=> [zhl_tafel_pickup_sort($b), $b['ref']]);

    return [
        'now' => $nowLocal,
        'active' => $active,
        'overdue' => $overdue,
        'upcoming' => $upcoming,
        'locations' => zhl_tafel_locations($announced, $nowLocal),
    ];
}

/** Sortierung der nächsten Ausgaben: vereinbarter Termin, sonst Buchungsbeginn. */
function zhl_tafel_pickup_sort(array $row): DateTimeImmutable
{
    return $row['pickup']['at'] ?? $row['start'];
}

/** Ablageorte mit gemeldeten Abgaben und Ankündigungen. */
function zhl_tafel_locations(array $announced, DateTimeImmutable $nowLocal): array
{
    $rooms = zhl_tafel_room_ids();
    $batches = [];
    foreach (zhl_return_open_batches() as $b) {
        // Geräte und Namen aus den Einzelzeilen neu bilden: ohne Räume (die liegen nie im Schrank)
        // und ohne volle Mailadresse, die der Ablage-Helfer bei Konten ohne Namen einsetzt.
        $names = [];
        $borrowers = [];
        foreach ($b['rows'] as $r) {
            if (($r['status'] ?? '') === 'cancelled' || isset($rooms[(int)($r['resource_id'] ?? 0)])) {
                continue;
            }
            $names[] = (string)$r['resource_name'];
            $who = zhl_tafel_borrower(['fname' => $r['owner_fname'] ?? '', 'lname' => $r['owner_lname'] ?? '', 'email' => $r['owner_email'] ?? '']);
            if (($r['owner_id'] ?? null) !== null && $who !== 'unbekannt') {
                $borrowers[$who] = true;
            }
        }
        $missing = array_values(array_filter(array_map(
            static fn(array $r): string => ($r['status'] ?? '') === 'missing' && !isset($rooms[(int)($r['resource_id'] ?? 0)]) ? (string)$r['resource_name'] : '',
            $b['rows']
        )));
        if (!$names && trim((string)($b['device_text'] ?? '')) === '') {
            continue; // nur Räume gemeldet: liegt nichts im Schrank
        }
        $batches[(int)$b['location_id']][] = [
            'devices' => implode(', ', $names),
            'deviceText' => trim((string)($b['device_text'] ?? '')),
            'borrowers' => implode(', ', array_keys($borrowers)),
            'reportedLabel' => zhl_tafel_when(zhl_tafel_local((string)$b['reported_at']), $nowLocal),
            'ageLabel' => (string)$b['ageLabel'],
            'old' => (int)$b['ageHours'] >= 24,
            'partial' => ($b['status'] ?? '') === 'partial',
            'missing' => implode(', ', $missing),
        ];
    }
    $out = [];
    foreach (zhl_return_locations_all(true) as $l) {
        $id = (int)$l['id'];
        $ann = $announced[$id] ?? [];
        usort($ann, static fn(array $a, array $b): int => strcmp($a['sortKey'], $b['sortKey']));
        $out[] = [
            'id' => $id,
            'label' => (string)$l['label'],
            'batches' => $batches[$id] ?? [],
            'announced' => $ann,
        ];
    }
    return $out;
}

/** Geräte-IDs der Räume (Video-/Podcaststudio). @return array<int,true> */
function zhl_tafel_room_ids(): array
{
    // Bewusst ohne try: scheitert die Abfrage, zeigt die Seite einen Fehler statt Räume.
    $out = [];
    $stmt = zhl_handover_db()->prepare('SELECT resource_id FROM zhl_uebergabe WHERE abholung = ?');
    $stmt->execute([ZHL_RETURN_ROOM_PICKUP_MODE]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $out[(int)$id] = true;
    }
    return $out;
}

/** Name der ausleihenden Person; nie die Mailadresse auf dem Bildschirm, höchstens ihr lokaler Teil. */
function zhl_tafel_borrower(array $i): string
{
    $name = trim((string)($i['fname'] ?? '') . ' ' . (string)($i['lname'] ?? ''));
    if ($name !== '') {
        return $name;
    }
    $mail = (string)($i['email'] ?? '');
    return $mail !== '' ? (string)strstr($mail, '@', true) : 'unbekannt';
}

/** Geräte je Serie ohne Räume. @return array<int,array<int,array{id:int,name:string}>> */
function zhl_tafel_devices(PDO $pdo, array $seriesIds): array
{
    if (!$seriesIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($seriesIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT rr.series_id, r.resource_id, r.name
           FROM reservation_resources rr
           JOIN resources r ON r.resource_id = rr.resource_id
           LEFT JOIN zhl_uebergabe ug ON ug.resource_id = r.resource_id
          WHERE rr.series_id IN ($in)
            AND (ug.abholung IS NULL OR ug.abholung <> ?)
          ORDER BY r.name"
    );
    $stmt->execute(array_merge($seriesIds, [ZHL_RETURN_ROOM_PICKUP_MODE]));
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int)$r['series_id']][] = ['id' => (int)$r['resource_id'], 'name' => (string)$r['name']];
    }
    return $out;
}

/**
 * Übergabe-Zeilen je Buchung und Typ: eine erledigte gewinnt, sonst die jüngste nicht stornierte.
 * @return array<string,array<string,array<string,mixed>>> ref => type => Zeile
 */
function zhl_tafel_handovers(PDO $pdo, array $refs): array
{
    if (!$refs) {
        return [];
    }
    $in = implode(',', array_fill(0, count($refs), '?'));
    $stmt = $pdo->prepare(
        "SELECT * FROM zhl_booking_handover
          WHERE reference_number IN ($in) AND status <> 'cancelled'
          ORDER BY id"
    );
    $stmt->execute($refs);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $ref = (string)$r['reference_number'];
        $type = (string)$r['type'];
        $prev = $out[$ref][$type] ?? null;
        if ($prev !== null && ($prev['status'] ?? '') === 'done' && ($r['status'] ?? '') !== 'done') {
            continue;
        }
        $out[$ref][$type] = $r;
    }
    return $out;
}

/** Jüngstes Ausgabe-Protokoll je Buchung, mit Name der prüfenden Person. */
function zhl_tafel_pickup_checks(PDO $pdo, array $refs): array
{
    if (!$refs) {
        return [];
    }
    $in = implode(',', array_fill(0, count($refs), '?'));
    $stmt = $pdo->prepare(
        "SELECT c.reference_number, c.created_at, TRIM(CONCAT(IFNULL(u.fname,''), ' ', IFNULL(u.lname,''))) AS checker
           FROM zhl_handover_check c
           LEFT JOIN users u ON u.user_id = c.checked_by_user_id
          WHERE c.type = 'pickup' AND c.reference_number IN ($in)
          ORDER BY c.id"
    );
    $stmt->execute($refs);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(string)$r['reference_number']] = $r;
    }
    return $out;
}

/** Termin-Anfragen (Abholung/Rückgabe) je Buchung; bestätigte mit gewähltem Angebot. */
function zhl_tafel_termin_requests(PDO $pdo, array $refs): array
{
    if (!$refs) {
        return [];
    }
    $in = implode(',', array_fill(0, count($refs), '?'));
    try {
        $stmt = $pdo->prepare(
            "SELECT t.reference_number, t.purpose, t.status, o.start_utc, o.instructor_name
               FROM zhl_termin_request t
               LEFT JOIN zhl_termin_offer o ON o.id = t.chosen_offer_id
              WHERE t.purpose IN ('pickup','return') AND t.status IN ('open','offered','confirmed')
                AND t.reference_number IN ($in)
              ORDER BY t.id"
        );
        $stmt->execute($refs);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(string)$r['reference_number']][(string)$r['purpose']] = $r;
    }
    return $out;
}

/** Hauspost-/Hausdienst-Antrag je Buchung (der jüngste gültige). */
function zhl_tafel_transport(PDO $pdo, array $refs): array
{
    if (!$refs) {
        return [];
    }
    $in = implode(',', array_fill(0, count($refs), '?'));
    try {
        $stmt = $pdo->prepare("SELECT * FROM zhl_hauspost_request WHERE reference_number IN ($in) ORDER BY id");
        $stmt->execute($refs);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        if (in_array((string)($r['status'] ?? ''), ['declined', 'rejected', 'cancelled'], true)) {
            continue;
        }
        $out[(string)$r['reference_number']] = [
            'way' => ($r['kind'] ?? 'hauspost') === 'hausdienst' ? 'Hausdienst' : 'Hauspost',
            'to' => trim((string)($r['anlieferort'] ?? '')),
            'from' => trim((string)($r['abholort_hauspost'] ?? '')),
        ];
    }
    return $out;
}

/** Name aus dem Terminplaner-Gedächtnis, sonst „Team". */
function zhl_tafel_staff_name(?int $memberId, array $staff): string
{
    if ($memberId !== null && $memberId > 0 && !empty($staff[$memberId]['name'])) {
        return (string)$staff[$memberId]['name'];
    }
    return 'Team';
}

/**
 * Wer gibt aus bzw. hat ausgegeben, und wann.
 * @return array{who:string,whenLabel:string,note:string,kind:string,at:?DateTimeImmutable}
 *   kind: done (protokolliert) | planned (laut Termin) | requested | transport | none
 */
function zhl_tafel_pickup_info(?array $handover, ?array $check, ?array $request, ?array $transport, array $staff, DateTimeImmutable $now): array
{
    if ($check !== null) {
        $at = zhl_tafel_local((string)$check['created_at']);
        $who = trim((string)$check['checker']);
        return ['who' => $who !== '' ? $who : 'Team', 'whenLabel' => zhl_tafel_when($at, $now), 'note' => 'protokolliert', 'kind' => 'done', 'at' => $at];
    }
    if ($handover !== null) {
        $at = zhl_tafel_local($handover['scheduled_start_utc'] ?? null);
        $who = zhl_tafel_staff_name(isset($handover['staff_member_id']) ? (int)$handover['staff_member_id'] : null, $staff);
        if (($handover['status'] ?? '') === 'done') {
            $doneAt = zhl_tafel_local($handover['updated_at'] ?? null) ?? $at;
            return ['who' => $who, 'whenLabel' => zhl_tafel_when($doneAt, $now), 'note' => 'als ausgegeben markiert', 'kind' => 'done', 'at' => $doneAt];
        }
        return ['who' => $who, 'whenLabel' => zhl_tafel_when($at, $now), 'note' => 'laut Termin', 'kind' => 'planned', 'at' => $at];
    }
    if ($request !== null) {
        if (($request['status'] ?? '') === 'confirmed' && !empty($request['start_utc'])) {
            $at = zhl_tafel_local((string)$request['start_utc']);
            $who = trim((string)($request['instructor_name'] ?? ''));
            return ['who' => $who !== '' ? $who : 'Team', 'whenLabel' => zhl_tafel_when($at, $now), 'note' => 'vereinbart', 'kind' => 'planned', 'at' => $at];
        }
        return ['who' => '', 'whenLabel' => '', 'note' => 'Abholtermin angefragt', 'kind' => 'requested', 'at' => null];
    }
    if ($transport !== null) {
        $to = $transport['to'] !== '' ? ' nach ' . $transport['to'] : '';
        return ['who' => '', 'whenLabel' => '', 'note' => $transport['way'] . $to, 'kind' => 'transport', 'at' => null];
    }
    return ['who' => '', 'whenLabel' => '', 'note' => 'kein Termin erfasst', 'kind' => 'none', 'at' => null];
}

/**
 * Wer nimmt zurück bzw. wo wird abgelegt, und wann.
 * @return array{who:string,whenLabel:string,note:string,kind:string}
 *   kind: dropped (liegt am Ablageort) | done | ablage | termin | requested | transport | none
 */
function zhl_tafel_return_info(?array $handover, ?array $request, ?array $transport, array $staff, array $locLabels, ?array $dropped, DateTimeImmutable $now): array
{
    if ($dropped !== null) {
        return ['who' => (string)$dropped['location_label'], 'whenLabel' => '', 'note' => 'liegt dort, noch nicht geprüft', 'kind' => 'dropped'];
    }
    if ($handover !== null) {
        $at = zhl_tafel_local($handover['scheduled_start_utc'] ?? null);
        if (($handover['status'] ?? '') === 'done') {
            return ['who' => '', 'whenLabel' => zhl_tafel_when(zhl_tafel_local($handover['updated_at'] ?? null), $now), 'note' => 'zurückgegeben', 'kind' => 'done'];
        }
        if (($handover['return_mode'] ?? '') === 'ablage') {
            $loc = $locLabels[(int)($handover['return_location_id'] ?? 0)] ?? 'Ablageort';
            return ['who' => 'Ablage ' . $loc, 'whenLabel' => zhl_tafel_when($at, $now), 'note' => 'angekündigt', 'kind' => 'ablage'];
        }
        $who = zhl_tafel_staff_name(isset($handover['staff_member_id']) ? (int)$handover['staff_member_id'] : null, $staff);
        return ['who' => $who, 'whenLabel' => zhl_tafel_when($at, $now), 'note' => 'laut Termin', 'kind' => 'termin'];
    }
    if ($request !== null) {
        if (($request['status'] ?? '') === 'confirmed' && !empty($request['start_utc'])) {
            $who = trim((string)($request['instructor_name'] ?? ''));
            return ['who' => $who !== '' ? $who : 'Team', 'whenLabel' => zhl_tafel_when(zhl_tafel_local((string)$request['start_utc']), $now), 'note' => 'vereinbart', 'kind' => 'termin'];
        }
        return ['who' => '', 'whenLabel' => '', 'note' => 'Rückgabetermin angefragt', 'kind' => 'requested'];
    }
    if ($transport !== null) {
        $from = $transport['from'] !== '' ? ' von ' . $transport['from'] : '';
        return ['who' => '', 'whenLabel' => '', 'note' => 'Rückholung per ' . $transport['way'] . $from, 'kind' => 'transport'];
    }
    return ['who' => '', 'whenLabel' => '', 'note' => 'kein Termin erfasst', 'kind' => 'none'];
}
