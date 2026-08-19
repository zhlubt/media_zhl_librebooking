<?php

require_once(ROOT_DIR . 'lib/Config/namespace.php');
require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'lib/Database/namespace.php');
require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Reservation/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlBookingCancellation.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlBookingAuthorization.php');
require_once(ROOT_DIR . 'Presenters/Reservation/ReservationPresenterFactory.php');
require_once(ROOT_DIR . 'Presenters/ZhlReservationUpdateFacade.php');
require_once(ROOT_DIR . 'Presenters/ZhlBuchungAenderungEmail.php');
require_once(ROOT_DIR . 'Web/zhl-handover-lib.php');
require_once(ROOT_DIR . 'Web/zhl-audit-lib.php');

/**
 * Presenter „Buchungsakte" — Admin-Sicht auf eine (auch fremde) Buchung:
 * Eckdaten + Ausleihende:r, Geräte mit Einführungs-/Zertifikatsstatus (Logik gespiegelt
 * aus ZhlBookingDetailPresenter::loadDevicesWithEinf, dort Owner-only), Übergabetermine
 * aus zhl_booking_handover. Für bereits stornierte Buchungen wird der Schnappschuss aus
 * zhl_cancelled_booking gezeigt (native Reservierung ist dann hart gelöscht).
 *
 * Aktionen des Teams (alle CSRF-geschützt, alle im Audit-Log):
 *   - Genehmigen   → nativer Approve-Pfad (ReservationPresenterFactory::Approve)
 *   - Verlängern   → nativer Update-Pfad (ZhlReservationUpdateFacade); die native Konfliktprüfung
 *                    bleibt die letzte Instanz, ein Admin kann damit KEINE Doppelbelegung anlegen
 *   - Stornieren / Genehmigung ablehnen → geteilte Storno-Pipeline (ZhlBookingCancellation)
 *   - Ausleihe beenden → zhl_handover_end_loan_now (verkürzt auf jetzt)
 */
class ZhlBuchungAdminPresenter
{
    /** Verteiler des Medien-Teams (wie Jobs/zhl_overdue.php, Web/zhl-return-lib.php). */
    private const TEAM_EMAIL = 'zhlmedien@uni-bayreuth.de';

    /** @var IZhlBuchungAdminPage */
    private $page;

    public function __construct(IZhlBuchungAdminPage $page)
    {
        $this->page = $page;
    }

    /** @return bool false, wenn die Referenz weder als Buchung noch als Storno existiert (404). */
    public function PageLoad(UserSession $user, string $ref): bool
    {
        $tz = $user->Timezone;
        $pdo = zhl_handover_db();

        $st = $pdo->prepare(
            'SELECT ri.reference_number, ri.start_date, ri.end_date, ri.series_id,
                    rs.title, rs.description, rs.date_created, rs.status_id AS series_status,
                    u.user_id, u.fname, u.lname, u.email, u.phone, u.organization
             FROM reservation_instances ri
             JOIN reservation_series rs ON rs.series_id = ri.series_id
             JOIN users u ON u.user_id = rs.owner_id
             WHERE ri.reference_number = ?'
        );
        $st->execute([$ref]);
        $booking = $st->fetch();

        if (!is_array($booking)) {
            return $this->loadCancelledSnapshot($pdo, $ref, $tz);
        }

        $ownerId = (int)$booking['user_id'];
        $borrower = trim((string)$booking['fname'] . ' ' . (string)$booking['lname']);
        if ($borrower === '') {
            $borrower = (string)$booking['email'];
        }

        // Rückgabe-Status (done) + Ausleih-Zustand wie in der Geräteakte.
        $st = $pdo->prepare(
            "SELECT MAX(updated_at) FROM zhl_booking_handover
             WHERE type = 'return' AND status = 'done' AND reference_number = ?"
        );
        $st->execute([$ref]);
        $doneAt = $st->fetchColumn() ?: null;

        $nowUtc = gmdate('Y-m-d H:i:s');
        $startUtc = (string)$booking['start_date'];
        $endUtc = (string)$booking['end_date'];
        if ($startUtc > $nowUtc) {
            $stateLabel = 'geplant';
            $badge = 'badge-info';
        } elseif ($endUtc > $nowUtc) {
            $stateLabel = 'aktiv';
            $badge = 'badge-warn';
        } else {
            $stateLabel = $doneAt !== null ? 'zurückgegeben' : 'beendet';
            $badge = 'badge-ok';
        }

        // Genehmigungslage: status_id 3 = Pending (Gerät ist genehmigungspflichtig und die Buchung
        // wurde noch nicht bestätigt). Im ZHL-UI war das bisher nirgends sichtbar.
        $isPending = ((int)$booking['series_status'] === ReservationStatus::Pending);

        // Verlängern ist sinnvoll, solange die Buchung nicht schon als zurückgegeben abgeschlossen ist.
        $canExtend = ($doneAt === null);
        $endLocal = $this->toLocal($endUtc, $tz);

        $this->page->BindBuchung([
            'mode' => 'booking',
            'ref' => $ref,
            'title' => trim((string)$booking['title']),
            'beschreibung' => trim((string)($booking['description'] ?? '')),
            'startLabel' => $this->fmtLocal($startUtc, $tz),
            'endLabel' => $this->fmtLocal($endUtc, $tz),
            'createdLabel' => $this->fmtLocal((string)$booking['date_created'], $tz),
            'stateLabel' => $stateLabel,
            'badgeClass' => $badge,
            'returnedLabel' => $doneAt !== null ? $this->fmtLocal((string)$doneAt, $tz) : '',
            'borrower' => $borrower,
            'email' => (string)$booking['email'],
            'phone' => trim((string)($booking['phone'] ?? '')),
            'organization' => trim((string)($booking['organization'] ?? '')),
            'devices' => $this->loadDevices($pdo, $ref, $ownerId, $tz),
            'termine' => $this->loadTermine($pdo, $ref, $tz),
            // --- Aktionsfläche ---
            'isPending' => $isPending,
            'canApprove' => $isPending,
            'canExtend' => $canExtend,
            'canCancel' => true,
            'canEndLoan' => ($stateLabel === 'aktiv'),
            'endDateInput' => $endLocal !== null ? $endLocal->format('Y-m-d') : '',
            'endTimeInput' => $endLocal !== null ? $endLocal->format('H:i') : '',
            'nativeEditUrl' => 'reservation.php?rn=' . rawurlencode($ref) . '&update=1',
        ]);
        return true;
    }

    /** UTC-String → DateTime in der Anzeigezeitzone (oder null). */
    private function toLocal(string $utc, string $tz): ?DateTime
    {
        if ($utc === '') {
            return null;
        }
        try {
            $d = new DateTime($utc, new DateTimeZone('UTC'));
            $d->setTimezone(new DateTimeZone($tz));
            return $d;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Storno-Schnappschuss aus zhl_cancelled_booking (Reservierung selbst ist hart gelöscht). */
    private function loadCancelledSnapshot(PDO $pdo, string $ref, string $tz): bool
    {
        try {
            $st = $pdo->prepare(
                'SELECT cb.title, cb.resource_names, cb.device_count, cb.start_utc, cb.end_utc,
                        cb.cancelled_at, u.fname, u.lname, u.email
                 FROM zhl_cancelled_booking cb
                 LEFT JOIN users u ON u.user_id = cb.user_id
                 WHERE cb.reference_number = ?
                 ORDER BY cb.cancelled_at DESC LIMIT 1'
            );
            $st->execute([$ref]);
            $row = $st->fetch();
        } catch (Throwable $e) {
            return false;
        }
        if (!is_array($row)) {
            return false;
        }

        $borrower = trim((string)($row['fname'] ?? '') . ' ' . (string)($row['lname'] ?? ''));
        if ($borrower === '') {
            $borrower = (string)($row['email'] ?? '');
        }
        $names = array_filter(array_map('trim', preg_split('/\r?\n/', (string)$row['resource_names']) ?: []));

        $this->page->BindBuchung([
            'mode' => 'cancelled',
            'ref' => $ref,
            'title' => trim((string)$row['title']),
            'startLabel' => $this->fmtLocal((string)($row['start_utc'] ?? ''), $tz),
            'endLabel' => $this->fmtLocal((string)($row['end_utc'] ?? ''), $tz),
            'cancelledLabel' => $this->fmtLocal((string)$row['cancelled_at'], $tz),
            'borrower' => $borrower,
            'email' => (string)($row['email'] ?? ''),
            'deviceNames' => implode(', ', $names),
        ]);
        return true;
    }

    /**
     * Geräte der Buchung mit Einführungs-/Zertifikatsstatus des AUSLEIHENDEN (nicht des
     * Admins!). Status-Priorität wie auf der Owner-Detailseite: zertifiziert → lokaler
     * Einführungstermin → pending-Bestätigung → Pflicht laut zhl_uebergabe.
     */
    private function loadDevices(PDO $pdo, string $ref, int $ownerId, string $tz): array
    {
        $st = $pdo->prepare(
            'SELECT rr.resource_id, r.name FROM reservation_instances ri
             JOIN reservation_resources rr ON rr.series_id = ri.series_id
             JOIN resources r ON r.resource_id = rr.resource_id
             WHERE ri.reference_number = ? ORDER BY rr.resource_level_id, r.name'
        );
        $st->execute([$ref]);

        $devices = [];
        foreach ($st->fetchAll() as $row) {
            $rid = (int)$row['resource_id'];
            $devices[$rid] = [
                'resourceId' => $rid,
                'name' => (string)$row['name'],
                'einf' => 'keine',
                'certified' => false,
                'pending' => false,
                'einfDate' => '',
            ];
        }
        if (!$devices) {
            return [];
        }
        $in = implode(',', array_map('intval', array_keys($devices)));

        $q = $pdo->query("SELECT resource_id, einfuehrung FROM zhl_uebergabe WHERE resource_id IN ($in)");
        foreach ($q->fetchAll() as $row) {
            $rid = (int)$row['resource_id'];
            if (isset($devices[$rid])) {
                $devices[$rid]['einf'] = (string)$row['einfuehrung'];
            }
        }

        $st = $pdo->prepare(
            "SELECT resource_id FROM zhl_certificate
             WHERE user_id = ? AND resource_id IN ($in)
               AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())"
        );
        $st->execute([$ownerId]);
        foreach ($st->fetchAll() as $row) {
            $rid = (int)$row['resource_id'];
            if (isset($devices[$rid])) {
                $devices[$rid]['certified'] = true;
            }
        }

        $st = $pdo->prepare(
            "SELECT resource_id FROM zhl_cert_confirmation
             WHERE user_id = ? AND status = 'pending' AND resource_id IN ($in)"
        );
        $st->execute([$ownerId]);
        foreach ($st->fetchAll() as $row) {
            $rid = (int)$row['resource_id'];
            if (isset($devices[$rid])) {
                $devices[$rid]['pending'] = true;
            }
        }

        $st = $pdo->prepare(
            "SELECT resource_id, scheduled_start_utc FROM zhl_booking_handover
             WHERE reference_number = ? AND type = 'einf' AND resource_id IN ($in) ORDER BY id ASC"
        );
        $st->execute([$ref]);
        foreach ($st->fetchAll() as $row) {
            $rid = (int)$row['resource_id'];
            if (isset($devices[$rid]) && $devices[$rid]['einfDate'] === '' && !empty($row['scheduled_start_utc'])) {
                $devices[$rid]['einfDate'] = $this->fmtLocal((string)$row['scheduled_start_utc'], $tz);
            }
        }

        foreach ($devices as &$d) {
            if ($d['certified']) {
                $d['einfLabel'] = 'Einführung absolviert';
                $d['einfBadge'] = 'badge-ok';
            } elseif ($d['einfDate'] !== '') {
                $d['einfLabel'] = 'Einführungstermin: ' . $d['einfDate'] . ' Uhr';
                $d['einfBadge'] = 'badge-info';
            } elseif ($d['pending']) {
                $d['einfLabel'] = 'Termin gebucht – Bestätigung ausstehend';
                $d['einfBadge'] = 'badge-info';
            } else {
                [$d['einfLabel'], $d['einfBadge']] = match ($d['einf']) {
                    'notwendig' => ['Einführung erforderlich', 'badge-warn'],
                    'moeglich' => ['Einführung möglich', 'badge-info'],
                    default => ['keine Einführung nötig', 'badge-ok'],
                };
            }
        }
        unset($d);

        return array_values($devices);
    }

    /** Alle Übergabetermine (einf/pickup/return) der Buchung, inkl. Zuständigen-Namen. */
    private function loadTermine(PDO $pdo, string $ref, string $tz): array
    {
        $st = $pdo->prepare(
            "SELECT h.type, h.resource_id, r.name AS resource_name, h.scheduled_start_utc,
                    h.status, h.staff_member_id, h.staff_role
             FROM zhl_booking_handover h
             LEFT JOIN resources r ON r.resource_id = h.resource_id
             WHERE h.reference_number = ?
             ORDER BY FIELD(h.type, 'einf', 'pickup', 'return'), h.id"
        );
        $st->execute([$ref]);
        $rows = $st->fetchAll();

        $staffNames = [];
        foreach ($rows as $r) {
            if (!empty($r['staff_member_id'])) {
                $staffNames = zhl_handover_staff_names(zhl_handover_type_labels());
                break;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $sid = (int)($r['staff_member_id'] ?? 0);
            if ($sid && isset($staffNames[$sid])) {
                $staff = $staffNames[$sid]['name'];
            } else {
                $staff = $r['staff_role'] === 'primary' ? 'Hilfskraft' : ($r['staff_role'] === 'backup' ? 'Team' : '');
            }
            $out[] = [
                'typeLabel' => match ((string)$r['type']) {
                    'pickup' => 'Abholung',
                    'return' => 'Rückgabe',
                    'einf' => 'Einführung',
                    default => (string)$r['type'],
                },
                'resourceName' => (string)($r['resource_name'] ?? ''),
                'terminLabel' => !empty($r['scheduled_start_utc']) ? $this->fmtLocal((string)$r['scheduled_start_utc'], $tz) : '',
                'statusLabel' => match ((string)$r['status']) {
                    'requested' => 'angefragt',
                    'confirmed' => 'terminiert',
                    'done' => 'erledigt',
                    'cancelled' => 'storniert',
                    default => (string)$r['status'],
                },
                'statusBadge' => match ((string)$r['status']) {
                    'done' => 'badge-ok',
                    'confirmed' => 'badge-info',
                    'cancelled' => 'badge-warn',
                    default => 'badge-warn',
                },
                'staff' => $staff,
            ];
        }
        return $out;
    }

    /**
     * Zentrale Aktions-Weiche der Buchungsakte.
     *
     * @param array $form POST-Werte: end_date, end_time (Verlängern), grund (Storno/Ablehnen)
     * @return string[]|null null = erledigt (Presenter hat weitergeleitet); sonst Fehlertexte,
     *                       die die Seite oben anzeigt (Formular-Eingaben bleiben so erhalten).
     */
    public function HandleAction(UserSession $user, string $ref, string $action, array $form): ?array
    {
        if ($ref === '') {
            return ['Ohne Buchungsnummer ist keine Aktion möglich.'];
        }

        switch ($action) {
            case 'verlaengern':
                return $this->extend($user, $ref, (string)($form['end_date'] ?? ''), (string)($form['end_time'] ?? ''));
            case 'genehmigen':
                return $this->approve($user, $ref);
            case 'ablehnen':
            case 'stornieren':
                return $this->cancel($user, $ref, $action === 'ablehnen', trim((string)($form['grund'] ?? '')));
            case 'beenden':
                $this->HandleEndLoan($user, $ref);
                return null;
            default:
                return ['Unbekannte Aktion.'];
        }
    }

    /**
     * Bestand laden + objektbezogene Berechtigung prüfen — die Regeln stehen zentral in
     * [[ZhlBookingAuthorization]] (dieselbe Prüfung nutzen Ausleihen-Liste und Geräteakte).
     *
     * @param string $need 'modify' (verändern/löschen) oder 'approve' (genehmigen)
     * @return array{0: ?ReservationView, 1: ?string[]} [$view, $errors]
     */
    private function loadAuthorized(UserSession $user, string $ref, string $need = 'modify'): array
    {
        return $need === 'approve'
            ? ZhlBookingAuthorization::LoadApprovable($user, $ref)
            : ZhlBookingAuthorization::LoadModifiable($user, $ref);
    }

    /**
     * Ausleihe verlängern: NUR das Ende wandert nach hinten. Läuft über den nativen Update-Pfad,
     * damit die Konfliktprüfung greift — ist das Gerät im Verlängerungszeitraum von jemand anderem
     * gebucht, lehnt die native Validierung ab und es passiert NICHTS.
     *
     * Nach Erfolg wird die Rückgabe-Zeile in zhl_booking_handover nachgezogen (davon hängt das
     * Mahnwesen ab, Jobs/zhl_overdue.php liest scheduled_end_utc — nicht das Reservierungsende).
     * Hängt an der Rückgabe ein echter Terminplaner-Slot, wird er NICHT stillschweigend verschoben,
     * sondern das Team bekommt einen Hinweis (der Termin muss dort neu vereinbart werden).
     *
     * @return string[]|null
     */
    private function extend(UserSession $user, string $ref, string $endDate, string $endTime): ?array
    {
        $tz = $user->Timezone;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) || !preg_match('/^\d{2}:\d{2}$/', $endTime)) {
            return ['Bitte ein gültiges neues Ende (Datum und Uhrzeit) angeben.'];
        }

        try {
            $newEnd = Date::Parse($endDate . ' ' . $endTime . ':00', $tz);
        } catch (Throwable $e) {
            return ['Das neue Ende konnte nicht gelesen werden.'];
        }

        [$view, $err] = $this->loadAuthorized($user, $ref, 'modify');
        if ($view === null) {
            return $err;
        }

        // Wiederkehrende Serien kann diese Facade nicht verlustfrei ändern (Teilnehmer/Gäste werden
        // nur für die aktuelle Instanz geladen, FullSeries würde sie auf alle Termine schreiben).
        if ($view->IsRecurring()) {
            return ['Das ist eine wiederkehrende Reservierung — bitte über „Erweitert bearbeiten" ändern.'];
        }

        if (!$newEnd->GreaterThan($view->EndDate)) {
            return ['Das neue Ende muss NACH dem bisherigen Ende liegen (' . $this->fmtLocal($view->EndDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'), $tz) . ' Uhr). Zum Verkürzen bitte „Ausleihe beenden" nutzen.'];
        }
        // Tippfehler-Bremse (z. B. Jahreszahl vertippt): mehr als ein Jahr am Stück gibt es nicht.
        if ($newEnd->GreaterThan($view->EndDate->AddDays(365))) {
            return ['Das neue Ende liegt mehr als ein Jahr nach dem bisherigen — bitte prüfen.'];
        }

        $pdo = zhl_handover_db();
        $st = $pdo->prepare("SELECT COUNT(*) FROM zhl_booking_handover WHERE reference_number = ? AND type = 'return' AND status = 'done'");
        $st->execute([$ref]);
        if ((int)$st->fetchColumn() > 0) {
            return ['Diese Ausleihe ist bereits als zurückgegeben abgeschlossen und kann nicht verlängert werden.'];
        }

        // Hängt an der offenen Rückgabe ein ECHTER Terminplaner-Slot, wird nicht verlängert: die
        // Rückgabe-Zeile trägt dann Termin UND Fälligkeit in einem Feldpaar (zhl-calendar.php nutzt
        // scheduled_end_utc als DTEND). Ein Verschieben würde entweder einen falschen Kalendereintrag
        // erzeugen oder das Mahnwesen auf dem alten Datum stehen lassen. Der Termin muss also zuerst im
        // Terminplaner neu vereinbart werden. (Prod 08/2026: 0 von 106 offenen Rückgaben betroffen.)
        $st = $pdo->prepare(
            "SELECT scheduled_start_utc FROM zhl_booking_handover
             WHERE reference_number = ? AND type = 'return' AND status <> 'done'
               AND terminplaner_booking_id IS NOT NULL AND terminplaner_booking_id <> ''
             LIMIT 1"
        );
        $st->execute([$ref]);
        $slotStart = $st->fetchColumn();
        if ($slotStart !== false) {
            return [
                'Für diese Buchung ist ein fester Rückgabetermin gebucht'
                . ($slotStart ? ' (' . $this->fmtLocal((string)$slotStart, $tz) . ' Uhr)' : '')
                . '. Bitte diesen Termin zuerst im Terminplaner absagen bzw. neu vereinbaren — danach lässt '
                . 'sich die Ausleihe verlängern. (Sonst stünden Kalender und Mahnwesen auf unterschiedlichen Daten.)',
            ];
        }

        $oldEndLabel = $this->fmtLocal($view->EndDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'), $tz);
        $newEndLabel = $newEnd->ToTimezone($tz)->Format('d.m.Y, H:i');

        $facade = ZhlReservationUpdateFacade::ForNewEnd($view, $tz, $newEnd);
        try {
            $factory = new ReservationPresenterFactory();
            $presenter = $factory->Update($facade, $user);
            $series = $presenter->BuildReservation();
            $presenter->HandleReservation($series);
        } catch (Exception $ex) {
            Log::Error('ZHL-Buchungsakte: Verlängern fehlgeschlagen (ref=%s): %s', $ref, $ex);
            return ['Unerwarteter Fehler beim Verlängern. Bitte erneut versuchen.'];
        }

        if (!$facade->WasSaved()) {
            $errors = $facade->GetErrors();
            if (empty($errors)) {
                $errors = ['Die Verlängerung konnte nicht gespeichert werden.'];
            }
            array_unshift($errors, 'Die Ausleihe wurde NICHT verlängert:');
            return $errors;
        }

        // Rückgabe-Zeile(n) nachziehen — Grundlage für Erinnerungen/Mahnungen.
        $warnings = $this->moveReturnRows($pdo, $ref, $newEnd, $tz);

        zhl_audit_log(array_merge(zhl_audit_actor($user), [
            'action' => 'buchung.verlaengert',
            'entity_type' => 'reservation',
            'entity_id' => $ref,
            'reference_number' => $ref,
            'detail' => [
                'von' => $oldEndLabel,
                'bis' => $newEndLabel,
                // false ⇒ Reservierungsende und Rückgabe-Fälligkeit laufen auseinander (Mahn-Risiko);
                // dieser Fall ist im Audit greifbar, damit er nachgearbeitet werden kann.
                'nachzug_ok' => empty($warnings),
                'warnungen' => $warnings,
                'via' => 'buchungsakte',
            ],
        ]));

        $this->notify($user, $view, ZhlBuchungAenderungEmail::KIND_EXTENDED, $ref, [
            'Ihre Ausleihe wurde vom ZHL-Medien-Team verlängert.',
            '',
            'Vorhaben: ' . (trim((string)$view->Title) !== '' ? $view->Title : '—'),
            'Bisheriges Ende: ' . $oldEndLabel . ' Uhr',
            'Neues Ende: ' . $newEndLabel . ' Uhr',
            '',
            empty($warnings)
                ? 'Der hinterlegte Rückgabetermin wurde auf das neue Ende gesetzt.'
                : 'Bitte den Rückgabetermin mit dem Team neu abstimmen: ' . implode(' ', $warnings),
            '',
            'Bei Fragen: zhlmedien@uni-bayreuth.de',
        ]);

        $this->page->RedirectAfterAction($ref, empty($warnings) ? 'verlaengert' : 'verlaengert_hinweis');
        return null;
    }

    /** Genehmigungspflichtige Buchung bestätigen (nativer Approve-Pfad inkl. Rechteprüfung). */
    private function approve(UserSession $user, string $ref): ?array
    {
        // Erst Status (präzise Meldung), dann Genehmigungsrecht — CanApprove() liefert für eine
        // bereits genehmigte Buchung sonst nur ein unspezifisches „keine Berechtigung".
        $probe = ZhlBookingAuthorization::Load($ref);
        if ($probe !== null && (int)$probe->StatusId !== ReservationStatus::Pending) {
            return ['Diese Buchung wartet nicht (mehr) auf eine Genehmigung.'];
        }
        [$view, $err] = $this->loadAuthorized($user, $ref, 'approve');
        if ($view === null) {
            return $err;
        }

        $facade = ZhlReservationUpdateFacade::ForNewEnd($view, $user->Timezone, $view->EndDate);
        try {
            $factory = new ReservationPresenterFactory();
            $factory->Approve($facade, $user)->PageLoad();
        } catch (Exception $ex) {
            Log::Error('ZHL-Buchungsakte: Genehmigen fehlgeschlagen (ref=%s): %s', $ref, $ex);
            return ['Unerwarteter Fehler beim Genehmigen. Bitte erneut versuchen.'];
        }

        if (!$facade->WasSaved()) {
            $errors = $facade->GetErrors();
            // Der native Approve-Pfad meldet fehlende Rechte als schlichtes 'error'.
            if (empty($errors) || $errors === ['error']) {
                $errors = ['Die Buchung konnte nicht genehmigt werden — fehlt die Genehmigungsberechtigung für dieses Gerät?'];
            }
            return $errors;
        }

        zhl_audit_log(array_merge(zhl_audit_actor($user), [
            'action' => 'buchung.genehmigt',
            'entity_type' => 'reservation',
            'entity_id' => $ref,
            'reference_number' => $ref,
            'detail' => ['via' => 'buchungsakte'],
        ]));

        $this->notify($user, $view, ZhlBuchungAenderungEmail::KIND_APPROVED, $ref, [
            'Ihre Buchung ist jetzt bestätigt.',
            '',
            'Vorhaben: ' . (trim((string)$view->Title) !== '' ? $view->Title : '—'),
            'Zeitraum: ' . $this->fmtLocal($view->StartDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'), $user->Timezone)
                . ' – ' . $this->fmtLocal($view->EndDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'), $user->Timezone) . ' Uhr',
            '',
            'Bei Fragen: zhlmedien@uni-bayreuth.de',
        ]);

        $this->page->RedirectAfterAction($ref, 'genehmigt');
        return null;
    }

    /**
     * Stornieren bzw. Genehmigung ablehnen — beides ist derselbe fachliche Vorgang (Reservierung
     * löschen, Terminplaner-Termine absagen, Schnappschuss für die Historie sichern).
     */
    private function cancel(UserSession $user, string $ref, bool $isReject, string $grund): ?array
    {
        [$view, $err] = $this->loadAuthorized($user, $ref, 'modify');
        if ($view === null) {
            return $err;
        }
        // „Ablehnen" ist ausschließlich die Antwort auf eine offene Genehmigung — ein manipulierter
        // POST darf keine bestätigte Buchung als „abgelehnt" löschen (falsche Mail + falsches Audit).
        if ($isReject && (int)$view->StatusId !== ReservationStatus::Pending) {
            $isReject = false;
        }

        $names = [];
        foreach ($view->Resources as $r) {
            $names[] = (string)$r->Name();
        }
        if (empty($names) && (string)$view->ResourceName !== '') {
            $names = [(string)$view->ResourceName];
        }
        $title = trim((string)$view->Title);
        if ($title === '') {
            $title = $names ? $names[0] : 'Buchung';
        }
        $snapshot = [
            'title' => $title,
            'names' => $names,
            'deviceCount' => count($names),
            'startUtc' => $view->StartDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'),
            'endUtc' => $view->EndDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'),
        ];

        $reason = $isReject ? 'Buchung vom ZHL-Team abgelehnt' : 'Ausleihe vom ZHL-Team storniert';
        if ($grund !== '') {
            $reason .= ': ' . mb_substr($grund, 0, 200);
        }

        $result = ZhlBookingCancellation::Execute($ref, $user, (int)$view->OwnerId, $snapshot, $reason);
        if (!$result['ok']) {
            return [(string)$result['error']];
        }

        zhl_audit_log(array_merge(zhl_audit_actor($user), [
            'action' => $isReject ? 'buchung.abgelehnt' : 'buchung.storniert',
            'entity_type' => 'reservation',
            'entity_id' => $ref,
            'reference_number' => $ref,
            'detail' => ['grund' => $grund, 'warnungen' => $result['warnings'], 'via' => 'buchungsakte'],
        ]));

        $this->notify($user, $view, ZhlBuchungAenderungEmail::KIND_CANCELLED, $ref, [
            $isReject
                ? 'Ihre Buchungsanfrage wurde vom ZHL-Medien-Team leider nicht genehmigt.'
                : 'Ihre Ausleihe wurde vom ZHL-Medien-Team storniert.',
            '',
            'Vorhaben: ' . $title,
            'Geräte: ' . (empty($names) ? '—' : implode(', ', $names)),
            'Zeitraum: ' . $this->fmtLocal($snapshot['startUtc'], $user->Timezone)
                . ' – ' . $this->fmtLocal($snapshot['endUtc'], $user->Timezone) . ' Uhr',
            $grund !== '' ? "\nBegründung: " . $grund : '',
            '',
            empty($result['warnings'])
                ? 'Gebuchte Abhol-/Rückgabetermine wurden abgesagt. Bei Fragen: zhlmedien@uni-bayreuth.de'
                : 'Das ZHL-Team meldet sich wegen der vereinbarten Termine. Bei Fragen: zhlmedien@uni-bayreuth.de',
        ]);

        $code = $isReject ? 'abgelehnt' : 'storniert';
        if (!empty($result['warnings'])) {
            $code .= '_hinweis';
        }
        // Ohne Storno-Schnappschuss gäbe es die Akte nicht mehr (404 nach erfolgreicher Aktion)
        // → dann in die Ausleihen-Liste zurück.
        if (empty($result['snapshotSaved'])) {
            $this->page->RedirectToList($code);
            return null;
        }
        $this->page->RedirectAfterAction($ref, $code);
        return null;
    }

    /**
     * Rückgabe-Zeile(n) auf das neue Ende setzen. Aufgerufen erst NACH erfolgreicher Verlängerung
     * und nur für Buchungen ohne gebuchten Rückgabe-Slot (siehe Vorbedingung in extend()).
     *
     * `scheduled_end_utc` ist die FÄLLIGKEIT — daran hängen Erinnerung/Mahnungen
     * (Jobs/zhl_overdue.php) und die Rückgabe-Listen; `scheduled_start_utc` der angezeigte Termin.
     * Beide wandern hier gemeinsam, damit Kalender, Listen und Mahnwesen dasselbe Datum zeigen.
     *
     * Noch nicht versandte Mahnungen (status='pending') werden gelöscht: sie tragen die ALTE
     * Fälligkeit und würden wegen UNIQUE(handover_id, stage) eine korrekte Neuerzeugung blockieren.
     * Versandte bleiben als Historie stehen. Alles in EINER Transaktion — sonst könnte nach dem
     * Zeit-Update eine alte Mahnung versendbar bleiben.
     *
     * @return string[] Warnungen für Team/Mail
     */
    private function moveReturnRows(PDO $pdo, string $ref, Date $newEnd, string $tz): array
    {
        $newUtc = $newEnd->ToTimezone('UTC')->Format('Y-m-d H:i:s');
        $inTxn = false;
        try {
            $pdo->beginTransaction();
            $inTxn = true;

            // Auswahl INNERHALB der Transaktion und mit Sperre: zwischen der Vorprüfung in extend()
            // und hier könnte die Terminplaner-Synchronisation einen Slot eingetragen haben.
            // Nur offene Zeilen (requested/confirmed) — 'cancelled' bleibt unangetastet.
            $st = $pdo->prepare(
                "SELECT id, terminplaner_booking_id FROM zhl_booking_handover
                 WHERE reference_number = ? AND type = 'return' AND status IN ('requested','confirmed')
                 FOR UPDATE"
            );
            $st->execute([$ref]);
            $rows = $st->fetchAll();
            if (!$rows) {
                $pdo->commit();
                return []; // keine offene Rückgabe-Zeile → nichts nachzuziehen
            }

            $ids = [];
            foreach ($rows as $row) {
                if ((string)($row['terminplaner_booking_id'] ?? '') !== '') {
                    // Doch ein gebuchter Termin → nichts anfassen (siehe Vorbedingung in extend()).
                    $pdo->rollBack();
                    return ['Achtung: An der Rückgabe hängt inzwischen ein gebuchter Termin — die '
                        . 'Rückgabe-Fälligkeit wurde NICHT nachgezogen. Bitte den Termin im Terminplaner '
                        . 'neu vereinbaren und danach hier prüfen (sonst mahnt das System zum alten Datum).'];
                }
                $ids[] = (int)$row['id'];
            }
            $in = implode(',', $ids);

            $pdo->prepare(
                "UPDATE zhl_booking_handover SET scheduled_start_utc = ?, scheduled_end_utc = ?, updated_at = ?
                 WHERE id IN ($in)"
            )->execute([$newUtc, $newUtc, gmdate('Y-m-d H:i:s')]);
            // Noch nicht versandte Mahnungen tragen die ALTE Fälligkeit und würden wegen
            // UNIQUE(handover_id, stage) eine korrekte Neuerzeugung blockieren. Versandte bleiben Historie.
            $pdo->prepare(
                "DELETE FROM zhl_rueckgabe_mahnung WHERE status = 'pending' AND handover_id IN ($in)"
            )->execute();

            $pdo->commit();
            return [];
        } catch (Throwable $e) {
            if ($inTxn) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $e2) {
                    // ignore
                }
            }
            Log::Error('ZHL-Buchungsakte: Rückgabe-Zeile nicht nachgezogen (ref=%s): %s', $ref, $e->getMessage());
            return ['Achtung: Die Rückgabe-Fälligkeit konnte NICHT nachgezogen werden — es drohen '
                . 'Erinnerungen/Mahnungen zum alten Datum. Bitte manuell prüfen.'];
        }
    }

    /**
     * Beteiligte informieren: Ausleihende:r (To), Medien-Team + handelnde:r Admin (CC).
     * Best effort — eine fehlgeschlagene Mail darf die bereits ausgeführte Aktion nie kippen.
     * @param string[] $lines Klartext-Absätze
     */
    private function notify(UserSession $user, ReservationView $view, string $kind, string $ref, array $lines): void
    {
        try {
            $borrower = trim((string)$view->OwnerFirstName . ' ' . (string)$view->OwnerLastName);
            $to = [];
            if (filter_var((string)$view->OwnerEmailAddress, FILTER_VALIDATE_EMAIL)) {
                $to[] = new EmailAddress((string)$view->OwnerEmailAddress, $borrower);
            }
            if (empty($to)) {
                return; // ohne Empfänger keine Mail
            }
            $cc = [new EmailAddress(self::TEAM_EMAIL, 'ZHL Medien')];
            if (filter_var((string)$user->Email, FILTER_VALIDATE_EMAIL) && strcasecmp((string)$user->Email, self::TEAM_EMAIL) !== 0) {
                $cc[] = new EmailAddress((string)$user->Email, trim((string)$user->FirstName . ' ' . (string)$user->LastName));
            }

            $greeting = $borrower !== '' ? 'Hallo ' . $borrower . ',' : 'Hallo,';
            $body = $greeting . "\n\n" . implode("\n", $lines);

            ServiceLocator::GetEmailService()->Send(
                new ZhlBuchungAenderungEmail($to, $cc, $kind, trim((string)$view->Title), $ref, $body)
            );
        } catch (Throwable $e) {
            Log::Error('ZHL-Buchungsakte: Benachrichtigung fehlgeschlagen (ref=%s, kind=%s): %s', $ref, $kind, $e->getMessage());
        }
    }

    /** Admin-Aktion: laufende Ausleihe dieser Buchung sofort beenden (wie Ausleihen-Liste). */
    public function HandleEndLoan(UserSession $user, string $ref): void
    {
        if ($ref === '') {
            $this->page->RedirectAfterAction($ref, 'fehler');
            return;
        }
        // Beenden verkürzt die Reservierung → dieselbe objektbezogene Berechtigung wie beim Stornieren.
        [$view, $err] = $this->loadAuthorized($user, $ref, 'modify');
        if ($view === null) {
            Log::Error('ZHL-Buchungsakte: Beenden abgelehnt (ref=%s, user=%s): %s', $ref, $user->UserId, implode(' ', (array)$err));
            $this->page->RedirectAfterAction($ref, 'fehler');
            return;
        }
        try {
            $pdo = zhl_handover_db();
            // Nur LAUFENDE Ausleihen sind beendbar (Codex-Finding: sonst markiert ein
            // manipulierter POST bei einer erst künftigen Buchung die Rückgabe als done).
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM reservation_instances
                 WHERE reference_number = ?
                   AND start_date <= UTC_TIMESTAMP() AND end_date > UTC_TIMESTAMP()'
            );
            $st->execute([$ref]);
            if ((int)$st->fetchColumn() === 0) {
                $this->page->RedirectAfterAction($ref, 'fehler');
                return;
            }

            $res = zhl_handover_end_loan_now($ref);
            zhl_audit_log(array_merge(zhl_audit_actor($user), [
                'action' => 'ausleihe.end_loan_now',
                'entity_type' => 'reservation',
                'entity_id' => $ref,
                'reference_number' => $ref,
                'detail' => array_merge(is_array($res) ? $res : [], ['via' => 'buchungsakte']),
            ]));
            $this->page->RedirectAfterAction($ref, 'beendet');
        } catch (Throwable $e) {
            Log::Error('ZHL-Buchungsakte: Ausleihe beenden fehlgeschlagen (ref=%s): %s', $ref, $e->getMessage());
            $this->page->RedirectAfterAction($ref, 'fehler');
        }
    }

    private function fmtLocal(string $utc, string $tz): string
    {
        if ($utc === '') {
            return '';
        }
        try {
            return Date::Parse($utc, 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i');
        } catch (Throwable $e) {
            return $utc;
        }
    }
}

interface IZhlBuchungAdminPage
{
    public function BindBuchung(array $vm);

    public function RedirectAfterAction(string $ref, string $code);

    public function RedirectToList(string $code);
}
