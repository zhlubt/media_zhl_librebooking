<?php

require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'Presenters/ZhlTerminplaner.php');

/**
 * Storno-Pipeline einer ZHL-Ausleihe (SPEC-CANCEL) — geteilt zwischen der Owner-Sicht
 * (zhl-booking-detail.php: „Ausleihe stornieren") und der Admin-Buchungsakte
 * (zhl-buchung-admin.php: „Stornieren" / „Genehmigung ablehnen").
 *
 * Die Reihenfolge ist kritisch und bewusst fail-closed:
 *   1. Übergabe-Zeilen (mit Terminplaner-booking_ids) AUSLESEN — vor dem Löschen.
 *      Nicht lesbar ⇒ Abbruch, sonst verwaisen die Terminplaner-Termine.
 *   2. Native Reservierung löschen (Kern-Aktion; Gerät wird frei). Schlägt sie fehl ⇒ Abbruch,
 *      sonst wurde nichts verändert.
 *   3. Schnappschuss nach zhl_cancelled_booking (best effort; ohne ihn wäre die Buchung für
 *      den Ausleihenden spurlos weg).
 *   4. Terminplaner-Slots stornieren (best effort). Fehlgeschlagene Zeilen werden NICHT lokal
 *      gelöscht — ihre booking_id bleibt für die manuelle Nacharbeit erhalten.
 *   5. Restliche zhl_booking_handover-Zeilen löschen. zhl_cert_confirmation wird bewusst NICHT
 *      angefasst (kein Buchungsbezug — ein Match über user+resource träfe evtl. eine andere Buchung).
 *
 * Die POLICY (wer darf wann stornieren?) liegt NICHT hier, sondern beim Aufrufer:
 * Owner nur vor Beginn und vor der Abholung, Admin ohne diese Schranke.
 */
class ZhlBookingCancellation
{
    /**
     * @param string $ref reference_number
     * @param UserSession $actor wer storniert (für ExistingReservationSeries::Delete)
     * @param int $ownerUserId Eigentümer der Buchung (für den Storno-Schnappschuss)
     * @param array{title:string,names:string[],deviceCount:int,startUtc:string,endUtc:string} $snapshot
     * @param string $reason Grund für den Terminplaner-Storno (Mail-Text dort)
     * @param string $warnSuffix Nachsatz der Warnung, wenn ein Terminplaner-Storno scheitert
     *                           (zielgruppenabhängig: Owner vs. Team)
     * @return array{ok:bool, error:?string, warnings:string[], snapshotSaved:bool}
     */
    public static function Execute(string $ref, UserSession $actor, int $ownerUserId, array $snapshot, string $reason, string $warnSuffix = '— bitte im Terminplaner prüfen.'): array
    {
        $db = ServiceLocator::GetDatabase();
        $now = Date::Now();

        // (1) Übergabe-Zeilen lesen — fail-closed.
        $handover = self::LoadHandoverRows($db, $ref);
        if ($handover === null) {
            return ['ok' => false, 'error' => 'Die Stornierung konnte gerade nicht vorbereitet werden. Bitte versuche es in einem Moment erneut.', 'warnings' => [], 'snapshotSaved' => false];
        }

        // (2) Native Reservierung löschen.
        try {
            $resRepo = new ReservationRepository();
            $existing = $resRepo->LoadByReferenceNumber($ref);
            if ($existing === null) {
                return ['ok' => false, 'error' => 'Die Reservierung konnte nicht geladen werden. Bitte erneut versuchen oder das ZHL-Team kontaktieren.', 'warnings' => [], 'snapshotSaved' => false];
            }
            $existing->ApplyChangesTo(SeriesUpdateScope::FullSeries);
            $existing->Delete($actor);
            $resRepo->Delete($existing);
        } catch (Exception $ex) {
            Log::Error('ZHL-Storno: Reservierung löschen fehlgeschlagen (ref=%s): %s', $ref, $ex);
            return ['ok' => false, 'error' => 'Die Ausleihe konnte nicht storniert werden. Bitte erneut versuchen oder das ZHL-Team kontaktieren.', 'warnings' => [], 'snapshotSaved' => false];
        }

        // (3) Schnappschuss (best effort). Ob er gelang, entscheidet beim Aufrufer nur darüber, WOHIN
        //     weitergeleitet wird — ohne Schnappschuss gäbe es die Buchungsakte nicht mehr (404).
        $snapshotSaved = self::SaveSnapshot($db, $ref, $ownerUserId, $snapshot, $now);

        // (4) Terminplaner-Slots stornieren (best effort).
        $warnings = [];
        $failedRowIds = [];
        foreach ($handover as $h) {
            if ($h['booking_id'] === '') {
                continue; // Zeile ohne Terminplaner-Slot (z. B. Rückgabe = Ausleihende ohne persönlichen Termin)
            }
            $resp = ZhlTerminplaner::Request('POST', '/api/cancel_slot.php', [], [
                'booking_id' => $h['booking_id'],
                'reason' => $reason,
            ]);
            if (!$resp || (($resp['status'] ?? '') !== 'ok')) {
                $failedRowIds[] = $h['id'];
                $label = $h['type'] === 'einf' ? 'Einführungstermin' : ($h['type'] === 'return' ? 'Rückgabetermin' : 'Abholtermin');
                $warnings[] = $label . ' konnte nicht automatisch abgesagt werden ' . $warnSuffix;
                Log::Error('ZHL-Storno: Terminplaner-cancel fehlgeschlagen (ref=%s, booking=%s, type=%s)', $ref, $h['booking_id'], $h['type']);
            }
        }

        // (5) Lokale Zeilen aufräumen.
        self::CleanupLocal($db, $ref, $failedRowIds);

        return ['ok' => true, 'error' => null, 'warnings' => $warnings, 'snapshotSaved' => $snapshotSaved];
    }

    /**
     * Übergabe-Zeilen dieser Reservierung als Schnappschuss (vor dem Löschen).
     * @return array[]|null [{id:int, type:string, booking_id:string, resource_id:int}] — null bei DB-Fehler
     */
    public static function LoadHandoverRows($db, string $ref): ?array
    {
        try {
            $out = [];
            $cmd = new AdHocCommand('SELECT id, type, terminplaner_booking_id, resource_id FROM zhl_booking_handover WHERE reference_number = @ref');
            $cmd->AddParameter(new Parameter('@ref', $ref));
            $reader = $db->Query($cmd);
            while ($row = $reader->GetRow()) {
                $out[] = [
                    'id' => (int)$row['id'],
                    'type' => (string)$row['type'],
                    'booking_id' => ($row['terminplaner_booking_id'] !== null && $row['terminplaner_booking_id'] !== '') ? (string)$row['terminplaner_booking_id'] : '',
                    'resource_id' => $row['resource_id'] !== null ? (int)$row['resource_id'] : 0,
                ];
            }
            $reader->Free();
            return $out;
        } catch (Exception $e) {
            Log::Error('ZHL-Storno: Übergabe-Zeilen nicht lesbar (ref=%s): %s', $ref, $e->getMessage());
            return null;
        }
    }

    /**
     * Steht eine Abholung dieser Buchung bereits an / hat begonnen (scheduled_start_utc <= jetzt)?
     * @return bool|null true=ja, false=nein, null=unbekannt (DB-Fehler) → Aufrufer behandelt fail-closed.
     */
    public static function PickupStarted($db, string $ref, Date $now): ?bool
    {
        try {
            $nowUtc = $now->ToTimezone('UTC')->Format('Y-m-d H:i:s');
            $cmd = new AdHocCommand("SELECT COUNT(*) AS n FROM zhl_booking_handover WHERE reference_number = @ref AND type = 'pickup' AND scheduled_start_utc IS NOT NULL AND scheduled_start_utc <= @now");
            $cmd->AddParameter(new Parameter('@ref', $ref));
            $cmd->AddParameter(new Parameter('@now', $nowUtc));
            $reader = $db->Query($cmd);
            $row = $reader->GetRow();
            $reader->Free();
            return $row && (int)$row['n'] > 0;
        } catch (Exception $e) {
            Log::Error('ZHL-Storno: Pickup-Status nicht prüfbar (ref=%s): %s', $ref, $e->getMessage());
            return null;
        }
    }

    /**
     * Schnappschuss einer stornierten Buchung speichern (Tab „Storniert" in „Meine Buchungen").
     * Best effort: schlägt der Insert fehl, ist das Storno trotzdem gültig — nur loggen.
     * @param array{title:string,names:string[],deviceCount:int,startUtc:string,endUtc:string} $snapshot
     * @return bool ob der Schnappschuss geschrieben wurde
     */
    public static function SaveSnapshot($db, string $ref, int $userId, array $snapshot, Date $now): bool
    {
        try {
            $cmd = new AdHocCommand(
                'INSERT INTO zhl_cancelled_booking ' .
                '(reference_number, user_id, title, resource_names, device_count, start_utc, end_utc, cancelled_at) ' .
                'VALUES (@ref, @uid, @title, @names, @count, @startUtc, @endUtc, @cancelledAt)'
            );
            $cmd->AddParameter(new Parameter('@ref', $ref));
            $cmd->AddParameter(new Parameter('@uid', $userId));
            $cmd->AddParameter(new Parameter('@title', $snapshot['title']));
            $cmd->AddParameter(new Parameter('@names', implode("\n", $snapshot['names'])));
            $cmd->AddParameter(new Parameter('@count', $snapshot['deviceCount']));
            $cmd->AddParameter(new Parameter('@startUtc', $snapshot['startUtc']));
            $cmd->AddParameter(new Parameter('@endUtc', $snapshot['endUtc']));
            $cmd->AddParameter(new Parameter('@cancelledAt', $now->ToTimezone('UTC')->Format('Y-m-d H:i:s')));
            $db->Execute($cmd);
            return true;
        } catch (Exception $e) {
            Log::Error('ZHL-Storno: Storno-Schnappschuss nicht gespeichert (ref=%s): %s', $ref, $e->getMessage());
            return false;
        }
    }

    /**
     * Übergabe-Zeilen der Buchung löschen — außer fehlgeschlagenen (deren terminplaner_booking_id für die
     * manuelle Nacharbeit erhalten bleibt). Best effort.
     * @param int[] $failedRowIds Übergabe-Zeilen, deren Terminplaner-Storno fehlschlug → BEHALTEN
     */
    public static function CleanupLocal($db, string $ref, array $failedRowIds): void
    {
        try {
            if (empty($failedRowIds)) {
                $del = new AdHocCommand('DELETE FROM zhl_booking_handover WHERE reference_number = @ref');
            } else {
                $keep = implode(',', array_map('intval', $failedRowIds));
                $del = new AdHocCommand('DELETE FROM zhl_booking_handover WHERE reference_number = @ref AND id NOT IN (' . $keep . ')');
            }
            $del->AddParameter(new Parameter('@ref', $ref));
            $db->Execute($del);
        } catch (Exception $e) {
            Log::Error('ZHL-Storno: Übergabe-Zeilen löschen fehlgeschlagen (ref=%s): %s', $ref, $e->getMessage());
        }
    }
}
