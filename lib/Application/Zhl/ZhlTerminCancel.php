<?php

require_once(ROOT_DIR . 'lib/Email/namespace.php');
require_once(ROOT_DIR . 'Domain/Values/ReservationStatus.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTerminRequest.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlIcs.php');
require_once(ROOT_DIR . 'Presenters/ZhlTerminRequestEmail.php');

/**
 * ZHL: Termin-Anfragen absagen, deren Ausleihe es nicht mehr gibt.
 *
 * Abhol- und Rückgabe-Anfragen (purpose pickup/return) hängen über reference_number an einer
 * Buchung. Wird die Buchung storniert (vom Nutzer über zhl-booking-detail.php oder von einem Admin
 * nativ gelöscht), müssen auch ihre Anfragen weg: offene/angebotene werden zurückgezogen, bestätigte
 * abgesagt (CANCEL-ICS an Nutzer und übergebende Person). Einführungs-Anfragen bleiben bewusst
 * unberührt, die Einführung gilt unabhängig von der einzelnen Buchung.
 */
class ZhlTerminCancel
{
    /** Zwecke, die an genau einer Buchung hängen. */
    private const BOOKING_PURPOSES = ['pickup', 'return'];

    /**
     * Alle noch laufenden Abhol-/Rückgabe-Anfragen einer Buchung absagen.
     * @return int Anzahl abgesagter Anfragen
     */
    public static function CancelForReservation($db, string $ref): int
    {
        $ref = trim($ref);
        if ($ref === '') {
            return 0;
        }
        $count = 0;
        foreach (self::LoadRunning($db, $ref) as $req) {
            $rid = (int)$req['id'];
            if ((string)$req['status'] === 'confirmed') {
                $offerId = (int)($req['chosen_offer_id'] ?? 0);
                $offer = $offerId > 0 ? ZhlTerminRequest::GetOffer($db, $offerId) : null;
                // Nur wer den Status selbst umgelegt hat, schickt die Absage (parallele Aufrufe der
                // Anfragenliste oder ein gleichzeitiges Nutzer-Storno senden sonst doppelt).
                if (!ZhlTerminRequest::CancelConfirmed($db, $rid)) {
                    continue;
                }
                // Absage-Mail nur für Termine, die noch bevorstehen; vergangene (Altfälle aus
                // CloseOrphaned) werden still geschlossen.
                if ($offer !== null && (string)$offer['start_utc'] > gmdate('Y-m-d H:i:s')) {
                    $tz = ((string)($req['timezone'] ?? '')) !== '' ? (string)$req['timezone'] : 'Europe/Berlin';
                    self::SendCancelMail($db, $req, $offer, $tz, 'Grund: Die Ausleihe wurde storniert.');
                }
            } elseif (!ZhlTerminRequest::WithdrawRequest($db, $rid)) {
                continue;
            }
            $count++;
        }
        return $count;
    }

    /**
     * Selbstheilung: Anfragen absagen, deren Buchung storniert ist oder fehlt (z. B. nativ von einem
     * Admin gelöscht, oder storniert vor diesem Fix). Idempotent.
     * @return string[] betroffene Buchungsnummern
     */
    public static function CloseOrphaned($db): array
    {
        $refs = [];
        try {
            $reader = $db->Query(new AdHocCommand(
                'SELECT DISTINCT t.reference_number FROM zhl_termin_request t ' .
                "WHERE t.status IN ('open','offered','confirmed') AND t.purpose IN ('pickup','return') " .
                "AND COALESCE(t.reference_number, '') <> '' " .
                'AND NOT EXISTS (SELECT 1 FROM reservation_instances ri ' .
                'JOIN reservation_series rs ON rs.series_id = ri.series_id ' .
                'WHERE ri.reference_number = t.reference_number AND rs.status_id <> ' . ReservationStatus::Deleted . ')'
            ));
            while ($row = $reader->GetRow()) {
                $refs[] = (string)$row['reference_number'];
            }
            $reader->Free();
        } catch (Throwable $e) {
            Log::Error('ZHL-TerminCancel: CloseOrphaned fehlgeschlagen: %s', $e);
            return [];
        }
        foreach ($refs as $ref) {
            self::CancelForReservation($db, $ref);
        }
        return $refs;
    }

    /**
     * CANCEL-ICS an Nutzer + Einweiser/übergebende Person. Best effort.
     * Vorher lokal in zhl-termin-storno.php; dort und beim Buchungs-Storno genutzt.
     */
    public static function SendCancelMail($db, array $req, array $offer, string $tz, string $reasonLine = ''): void
    {
        try {
            $label = (string)($req['label'] ?? 'Gerät');
            $instructorName = (string)($offer['instructor_name'] ?? '');
            $instructorEmail = trim((string)($offer['instructor_email'] ?? ''));
            $userName = trim(((string)($req['fname'] ?? '')) . ' ' . ((string)($req['lname'] ?? '')));
            $userEmail = trim((string)($req['email'] ?? ''));
            $words = ZhlTerminRequest::Words($req['purpose'] ?? 'einf');
            $terminWort = $words['termin'];
            $wannWort = $words['wann'];
            $icsFile = $words['icsFile'];
            $when = self::Fmt((string)$offer['start_utc'], $tz, 'd.m.Y H:i') . '–' . self::Fmt((string)$offer['end_utc'], $tz, 'H:i') . ' Uhr';

            $ics = ZhlIcs::Build([
                'uid' => (string)$offer['ics_uid'],
                'sequence' => 1,
                'method' => 'CANCEL',
                'start_utc' => (string)$offer['start_utc'],
                'end_utc' => (string)$offer['end_utc'],
                'summary' => 'ZHL ' . $wannWort . ': ' . $label,
                'description' => 'Dieser ' . $terminWort . ' wurde abgesagt.',
                'location' => ($offer['note'] ?? '') !== '' ? (string)$offer['note'] : 'ZHL Medien, Universität Bayreuth',
                'organizer_name' => $instructorName,
                'organizer_email' => $instructorEmail,
                'attendees' => array_values(array_filter([
                    $userEmail !== '' ? [$userName !== '' ? $userName : $userEmail, $userEmail] : null,
                    $instructorEmail !== '' ? [$instructorName !== '' ? $instructorName : $instructorEmail, $instructorEmail] : null,
                ])),
            ]);

            $lines = [
                'Der ' . $terminWort . ' für „' . $label . '" wurde abgesagt.',
                'Termin (abgesagt): ' . $when,
                $wannWort . ': ' . $instructorName,
            ];
            if ($reasonLine !== '') {
                $lines[] = $reasonLine;
            }
            array_push(
                $lines,
                '',
                'Die Absage für Ihren Kalender ist als Datei (' . $icsFile . ') angehängt.',
                'Bei Bedarf stellen Sie bitte eine neue Terminanfrage in der Medienausleihe.',
                '',
                'Viele Grüße',
                'ZHL Medienausleihe'
            );
            $to = [];
            if ($userEmail !== '') {
                $to[] = new EmailAddress($userEmail, $userName !== '' ? $userName : $userEmail);
            }
            if ($instructorEmail !== '') {
                $to[] = new EmailAddress($instructorEmail, $instructorName !== '' ? $instructorName : $instructorEmail);
            }
            if (empty($to)) {
                return;
            }
            $lang = !empty($req['language']) ? (string)$req['language'] : null;
            $mail = new ZhlTerminRequestEmail($to, [], 'ZHL Medienausleihe — ' . $terminWort . ' abgesagt: ' . $label, implode("\n", $lines), $lang);
            $mail->AddStringAttachment($ics, $icsFile);
            ServiceLocator::GetEmailService()->Send($mail);
        } catch (Throwable $e) {
            Log::Error('ZHL-TerminCancel: CANCEL-Mail fehlgeschlagen: %s', $e);
        }
    }

    /** Laufende Abhol-/Rückgabe-Anfragen einer Buchung, mit Nutzerdaten wie GetByToken. */
    private static function LoadRunning($db, string $ref): array
    {
        $out = [];
        try {
            $cmd = new AdHocCommand(
                'SELECT t.*, u.fname, u.lname, u.email, u.language, u.timezone FROM zhl_termin_request t ' .
                'LEFT JOIN users u ON u.user_id = t.user_id ' .
                "WHERE t.reference_number = @resref AND t.status IN ('open','offered','confirmed') AND t.purpose IN (@purposes)"
            );
            $cmd->AddParameter(new Parameter('@resref', $ref));
            $cmd->AddParameter(new Parameter('@purposes', self::BOOKING_PURPOSES));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $out[] = $row;
            }
            $reader->Free();
        } catch (Throwable $e) {
            Log::Error('ZHL-TerminCancel: Anfragen zu %s nicht lesbar: %s', $ref, $e);
        }
        return $out;
    }

    private static function Fmt(string $utc, string $tz, string $fmt): string
    {
        try {
            return Date::Parse($utc, 'UTC')->ToTimezone($tz)->Format($fmt);
        } catch (Throwable $e) {
            return '—';
        }
    }
}
