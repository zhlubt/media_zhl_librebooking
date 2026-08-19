<?php

require_once(ROOT_DIR . 'lib/Config/namespace.php');
require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'lib/Database/namespace.php');
require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Reservation/namespace.php');
require_once(ROOT_DIR . 'Presenters/ZhlTerminplaner.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlCertTypeInfo.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlBookingCancellation.php');

/**
 * Presenter Ausleih-Detail. Lädt eine einzelne Buchung des angemeldeten Nutzers
 * über dieselbe permissionsichere Quelle wie „Meine Buchungen"
 * (ReservationViewRepository::GetReservations, OWNER), gefiltert auf die
 * gewünschte reference_number. Geräteliste = konsolidierte Ressourcennamen;
 * Abholung/Rückgabe (falls vorhanden) aus zhl_booking_handover. Read-only.
 */
class ZhlBookingDetailPresenter
{
    private const WINDOW_PAST_DAYS = 730;
    private const WINDOW_FUTURE_DAYS = 730;

    /** @var IZhlBookingDetailPage */
    private $page;

    /** @var IReservationViewRepository */
    private $repository;

    public function __construct(IZhlBookingDetailPage $page, ?IReservationViewRepository $repository = null)
    {
        $this->page = $page;
        $this->repository = $repository ?? new ReservationViewRepository();
    }

    public function PageLoad(UserSession $user)
    {
        $ref = isset($_GET['id']) ? trim((string)$_GET['id']) : '';
        $this->render($user, $ref, '');
    }

    /**
     * Detailseite rendern (GET sowie Re-Render nach fehlgeschlagenem Storno mit Fehlerhinweis).
     * @param string $flashError optionaler Fehlertext oben auf der Seite
     */
    private function render(UserSession $user, string $ref, string $flashError)
    {
        if ($ref === '') {
            $this->page->RedirectToBookings();
            return;
        }

        $tz = $user->Timezone;
        $now = Date::Now();
        $match = $this->findOwnReservation($user, $ref, $now);
        if ($match === null) {
            // Nicht gefunden oder nicht eigene Buchung → zurück zur Übersicht.
            $this->page->RedirectToBookings();
            return;
        }

        // Storno nur, solange die Reservierung (inkl. evtl. Abholtag) noch nicht begonnen hat UND die
        // Abholung noch nicht ansteht/lief — identische Bedingung wie im POST-Handler HandleCancel.
        $canCancel = $match->StartDate->GreaterThan($now)
            && ($this->pickupStarted(ServiceLocator::GetDatabase(), $ref, $now) === false);

        $startLocal = $match->StartDate->ToTimezone($tz);
        $endLocal = $match->EndDate->ToTimezone($tz);

        if ($match->EndDate->LessThan($now)) {
            $state = 'muted';
            $statusLabel = 'Abgeschlossen';
        } elseif ($match->StartDate->GreaterThan($now)) {
            $state = 'ok';
            $statusLabel = 'Bestätigt';
        } else {
            $state = 'warn';
            $statusLabel = 'Läuft';
        }

        $resourceNames = [];
        if (is_array($match->ResourceNames) && count($match->ResourceNames) > 0) {
            $resourceNames = $match->ResourceNames;
        } elseif (!empty($match->ResourceName)) {
            $resourceNames = [$match->ResourceName];
        }
        $deviceCount = count($resourceNames);

        $title = trim((string)$match->Title);
        if ($title === '') {
            $title = $deviceCount > 0 ? $resourceNames[0] : 'Buchung';
        }

        // Geräte mit resource_id + Einführungsstatus laden (für die Verknüpfung „welche
        // Einführung gehört zu welchem Gerät"). Fällt die DB-Quelle aus, bleiben die
        // konsolidierten Namen ohne Status erhalten.
        $devices = $this->loadDevicesWithEinf($ref, (int)$user->UserId, $tz);
        if (empty($devices)) {
            foreach ($resourceNames as $name) {
                $devices[] = ['name' => (string)$name, 'einfLabel' => '', 'einfState' => ''];
            }
        } else {
            $deviceCount = count($devices);
        }

        $createdLabel = '';
        if ($match->CreatedDate instanceof Date && !($match->CreatedDate instanceof NullDate)) {
            $createdLabel = $match->CreatedDate->ToTimezone($tz)->Format('d.m.Y');
        }

        $handover = $this->loadHandover($ref, $tz);

        // D3b: Zugangsdaten (Code/Anleitung) je gebuchtem Gerät, das der Nutzer SELBST per gültigem
        // Zertifikat freigeschaltet hat. Gleiches Gate wie „Mein Konto" (ForUserByResource).
        $accessItems = [];
        $resourceIds = [];
        foreach ($devices as $d) {
            if (isset($d['resourceId']) && (int)$d['resourceId'] > 0) {
                $resourceIds[] = (int)$d['resourceId'];
            }
        }
        if (!empty($resourceIds)) {
            $access = ZhlCertTypeInfo::ForUserByResource(ServiceLocator::GetDatabase(), (int)$user->UserId, $resourceIds);
            foreach ($devices as $d) {
                $rid = isset($d['resourceId']) ? (int)$d['resourceId'] : 0;
                if ($rid > 0 && isset($access[$rid])) {
                    $accessItems[] = [
                        'device' => (string)$d['name'],
                        'code' => $access[$rid]['transponder_code'],
                        'news' => $access[$rid]['news_text'],
                        'docUrl' => (preg_match('#^https?://#i', $access[$rid]['doc_url']) ? $access[$rid]['doc_url'] : ''),
                    ];
                }
            }
        }

        // Die interne Übergabe-/Einführungs-Notiz („[ZHL] …") ist Betriebs-Metadaten, nicht für den
        // Nutzer — nicht anzeigen. Echte, nutzer-eingegebene Beschreibungen bleiben sichtbar.
        $description = trim((string)$match->Description);
        if (stripos($description, '[ZHL]') === 0) {
            $description = '';
        }

        $this->page->BindDetail([
            'ref' => $ref,
            'title' => $title,
            'description' => $description,
            'accessItems' => $accessItems,
            'state' => $state,
            'statusLabel' => $statusLabel,
            'deviceCount' => $deviceCount,
            'isBundle' => $deviceCount > 1,
            'periodLabel' => $startLocal->Format('d.m.Y, H:i') . ' – ' . $endLocal->Format('d.m.Y, H:i') . ' Uhr',
            'createdLabel' => $createdLabel,
            'devices' => $devices,
            'einfApptLabel' => $handover['einf'],
            'pickupLabel' => $handover['pickup'],
            'returnLabel' => $handover['return'],
            'hasHandover' => ($handover['pickup'] !== '' || $handover['return'] !== '' || $handover['einf'] !== ''),
            'canCancel' => $canCancel,
            'flashError' => $flashError,
        ]);
    }

    /** Eigene Reservierung (OWNER-Sicht) zur reference_number finden, sonst null. */
    private function findOwnReservation(UserSession $user, string $ref, Date $now)
    {
        $start = $now->AddDays(-self::WINDOW_PAST_DAYS);
        $end = $now->AddDays(self::WINDOW_FUTURE_DAYS);
        $reservations = $this->repository->GetReservations(
            $start,
            $end,
            $user->UserId,
            ReservationUserLevel::OWNER,
            ReservationViewRepository::ALL_SCHEDULES,
            ReservationViewRepository::ALL_RESOURCES,
            true
        );
        foreach ($reservations as $r) {
            if ((string)$r->ReferenceNumber === $ref) {
                return $r;
            }
        }
        return null;
    }

    /**
     * POST: Ausleihe stornieren. Reihenfolge bewusst:
     * 1) Terminplaner-booking_ids + Geräte-IDs AUSLESEN (vor dem Löschen),
     * 2) native Reservierung löschen (Kern-Aktion — schlägt das fehl, bleibt alles andere unberührt),
     * 3) Terminplaner-Slots (Einführung/Abholung) stornieren (best effort → Warnungen),
     * 4) lokale Übergabe-Zeilen löschen + offene Zertifikats-Bestätigung verwerfen.
     */
    public function HandleCancel(UserSession $user)
    {
        $ref = isset($_POST['id']) ? trim((string)$_POST['id']) : '';
        if ($ref === '') {
            $this->page->RedirectToBookings();
            return;
        }

        $now = Date::Now();
        $match = $this->findOwnReservation($user, $ref, $now);
        if ($match === null) {
            $this->page->RedirectToBookings();
            return;
        }

        // Policy (fail-closed): nur stornierbar, solange die Reservierung noch nicht begonnen hat UND die
        // Abholung noch nicht ansteht/lief. Die Abhol-Zeit kann am selben Tag VOR dem Reservierungsbeginn
        // liegen → separater Pickup-Check (Codex-Fund). Lässt sich der Pickup-Status nicht ermitteln
        // (null), wird NICHT storniert (kein Fail-open).
        $db = ServiceLocator::GetDatabase();
        $pickupStarted = $this->pickupStarted($db, $ref, $now);
        if (!$match->StartDate->GreaterThan($now) || $pickupStarted !== false) {
            $msg = ($pickupStarted === null)
                ? 'Die Stornierung konnte gerade nicht geprüft werden. Bitte versuche es in einem Moment erneut.'
                : 'Diese Ausleihe hat bereits begonnen (oder die Abholung steht unmittelbar an) und kann nicht mehr selbst storniert werden. Bitte wende dich an das ZHL-Team.';
            $this->render($user, $ref, $msg);
            return;
        }

        // Eckdaten der Buchung JETZT festhalten (aus der OWNER-Sicht $match), solange die Reservierung noch
        // existiert. Gespeichert wird der Schnappschuss erst NACH erfolgreichem Löschen → Tab „Storniert".
        $snapshot = $this->buildCancelSnapshot($match);

        // Ab hier die geteilte Storno-Pipeline (identische Reihenfolge/Fail-closed-Semantik wie bisher;
        // dieselbe Kette nutzt die Admin-Buchungsakte für „Stornieren"/„Ablehnen").
        $result = ZhlBookingCancellation::Execute(
            $ref,
            $user,
            (int)$user->UserId,
            $snapshot,
            'Ausleihe vom Nutzer storniert',
            '— das ZHL-Team wird informiert.'
        );
        if (!$result['ok']) {
            $this->render($user, $ref, (string)$result['error']);
            return;
        }

        $this->page->RedirectAfterCancel(implode(' ', $result['warnings']));
    }

    /**
     * Eckdaten der (noch existierenden) Buchung für die Storno-Historie festhalten — gleiche Felder
     * wie „Meine Buchungen" rendert: Titel, Gerätenamen, Zeitraum (UTC). Keine DB-Zugriffe.
     * @param ReservationItemView $match
     * @return array{title:string,names:string[],deviceCount:int,startUtc:string,endUtc:string}
     */
    private function buildCancelSnapshot($match): array
    {
        $names = [];
        if (is_array($match->ResourceNames) && count($match->ResourceNames) > 0) {
            $names = $match->ResourceNames;
        } elseif (!empty($match->ResourceName)) {
            $names = [$match->ResourceName];
        }
        $title = trim((string)$match->Title);
        if ($title === '') {
            $title = count($names) > 0 ? $names[0] : 'Buchung';
        }
        return [
            'title' => $title,
            'names' => array_values($names),
            'deviceCount' => count($names),
            'startUtc' => $match->StartDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'),
            'endUtc' => $match->EndDate->ToTimezone('UTC')->Format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Steht eine Abholung dieser Buchung bereits an / hat begonnen (scheduled_start_utc <= jetzt)?
     * @return bool|null true=ja, false=nein, null=unbekannt (DB-Fehler) → Aufrufer behandelt fail-closed.
     */
    private function pickupStarted($db, string $ref, Date $now): ?bool
    {
        return ZhlBookingCancellation::PickupStarted($db, $ref, $now);
    }

    /**
     * Geräte dieser Buchung (resource_id + Name) inkl. Einführungsstatus je Gerät:
     *   - certified: Nutzer hält das Zertifikat (zhl_certificate, nicht abgelaufen) → Einführung absolviert
     *   - pending:   offene Bestätigung (zhl_cert_confirmation) → Einführungstermin gebucht
     *   - sonst nach Pflicht (zhl_uebergabe.einfuehrung): notwendig/moeglich/keine
     * Best effort — fällt etwas aus, gibt die Methode [] zurück (Aufrufer nutzt Namens-Fallback).
     *
     * @return array[] [{resourceId, name, einf, certified, pending, einfDate, einfLabel, einfState}]
     */
    private function loadDevicesWithEinf(string $ref, int $userId, $tz): array
    {
        $devices = [];
        try {
            $db = ServiceLocator::GetDatabase();

            $cmd = new AdHocCommand(
                // Kein DISTINCT: die Dedup passiert über $devices[$rid] in PHP; mit DISTINCT
                // würde MySQL 8 das ORDER BY auf die nicht-selektierte resource_level_id ablehnen.
                'SELECT rr.resource_id, r.name FROM reservation_instances ri ' .
                'JOIN reservation_resources rr ON rr.series_id = ri.series_id ' .
                'JOIN resources r ON r.resource_id = rr.resource_id ' .
                'WHERE ri.reference_number = @ref ORDER BY rr.resource_level_id, r.name'
            );
            $cmd->AddParameter(new Parameter('@ref', $ref));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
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
            $reader->Free();

            if (empty($devices)) {
                return [];
            }
            $in = implode(',', array_map('intval', array_keys($devices)));

            // Einführungspflicht je Gerät.
            $reader = $db->Query(new AdHocCommand('SELECT resource_id, einfuehrung FROM zhl_uebergabe WHERE resource_id IN (' . $in . ')'));
            while ($row = $reader->GetRow()) {
                $rid = (int)$row['resource_id'];
                if (isset($devices[$rid])) {
                    $devices[$rid]['einf'] = (string)$row['einfuehrung'];
                }
            }
            $reader->Free();

            // Bereits zertifiziert (Einführung absolviert, nicht abgelaufen).
            $cmd = new AdHocCommand('SELECT resource_id FROM zhl_certificate WHERE user_id = @u AND resource_id IN (' . $in . ') AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())');
            $cmd->AddParameter(new Parameter('@u', $userId));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $rid = (int)$row['resource_id'];
                if (isset($devices[$rid])) {
                    $devices[$rid]['certified'] = true;
                }
            }
            $reader->Free();

            // Offene Einführungs-Bestätigung (Termin gebucht, Einweiser-Bestätigung ausstehend).
            $cmd = new AdHocCommand("SELECT resource_id FROM zhl_cert_confirmation WHERE user_id = @u AND status = 'pending' AND resource_id IN (" . $in . ')');
            $cmd->AddParameter(new Parameter('@u', $userId));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $rid = (int)$row['resource_id'];
                if (isset($devices[$rid])) {
                    $devices[$rid]['pending'] = true;
                }
            }
            $reader->Free();

            // Lokal gespeicherter Einführungstermin (mit Datum) je Gerät für diese Buchung.
            $cmd = new AdHocCommand("SELECT resource_id, scheduled_start_utc FROM zhl_booking_handover WHERE reference_number = @ref AND type = 'einf' AND resource_id IN (" . $in . ') ORDER BY id ASC');
            $cmd->AddParameter(new Parameter('@ref', $ref));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $rid = (int)$row['resource_id'];
                // ORDER BY id ASC + nur setzen, wenn noch leer → früheste Zeile je Gerät gewinnt.
                if (isset($devices[$rid]) && $devices[$rid]['einfDate'] === '' && !empty($row['scheduled_start_utc'])) {
                    $devices[$rid]['einfDate'] = Date::Parse((string)$row['scheduled_start_utc'], 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i');
                }
            }
            $reader->Free();
        } catch (Exception $e) {
            Log::Debug('ZHL-Detail: Geräte/Einführungsstatus nicht ladbar: %s', $e->getMessage());
            return [];
        }

        $out = [];
        foreach ($devices as $d) {
            if ($d['certified']) {
                $d['einfLabel'] = 'Einführung absolviert';
                $d['einfState'] = 'ok';
            } elseif ($d['einfDate'] !== '') {
                $d['einfLabel'] = 'Einführungstermin: ' . $d['einfDate'] . ' Uhr';
                $d['einfState'] = 'info';
            } elseif ($d['pending']) {
                $d['einfLabel'] = 'Einführungstermin gebucht – Bestätigung ausstehend';
                $d['einfState'] = 'warn';
            } elseif ($d['einf'] === 'notwendig') {
                $d['einfLabel'] = 'Einführung erforderlich';
                $d['einfState'] = 'warn';
            } elseif ($d['einf'] === 'moeglich') {
                $d['einfLabel'] = 'Kurze Besprechung empfohlen';
                $d['einfState'] = 'info';
            } else {
                $d['einfLabel'] = 'Keine Einführung nötig';
                $d['einfState'] = 'muted';
            }
            $out[] = $d;
        }
        return $out;
    }

    /**
     * Abhol-/Rückgabezeiten aus zhl_booking_handover (falls vorhanden). Best effort.
     * @return array{pickup:string, return:string}
     */
    private function loadHandover(string $ref, $tz): array
    {
        $out = ['einf' => '', 'pickup' => '', 'return' => ''];
        try {
            $db = ServiceLocator::GetDatabase();
            $cmd = new AdHocCommand(
                'SELECT type, scheduled_start_utc FROM zhl_booking_handover ' .
                'WHERE reference_number = @ref ORDER BY id ASC'
            );
            $cmd->AddParameter(new Parameter('@ref', $ref));
            $reader = $db->Query($cmd);
            $einfTimes = []; // mehrere Einführungstermine möglich (Bundle) → eindeutig sammeln
            while ($row = $reader->GetRow()) {
                if (empty($row['scheduled_start_utc'])) {
                    continue;
                }
                $when = Date::Parse((string)$row['scheduled_start_utc'], 'UTC')->ToTimezone($tz)->Format('d.m.Y, H:i') . ' Uhr';
                if ((string)$row['type'] === 'pickup') {
                    $out['pickup'] = $when;
                } elseif ((string)$row['type'] === 'return') {
                    $out['return'] = $when;
                } elseif ((string)$row['type'] === 'einf') {
                    $einfTimes[$when] = true;
                }
            }
            $reader->Free();
            $out['einf'] = implode(' · ', array_keys($einfTimes));
        } catch (Exception $e) {
            // Übergabe-Modul optional.
            return $out;
        }
        return $out;
    }
}
