<?php

require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'Domain/Access/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Reservation/namespace.php');

/**
 * Objektbezogene Berechtigung für die ZHL-Team-Aktionen an einer FREMDEN Buchung
 * (Buchungsakte, Ausleihen-Liste, Geräteakte).
 *
 * Warum eigens: Die ZHL-Admin-Seiten haben nur ein grobes Seiten-Gate
 * (`IsAdmin || IsResourceAdmin || IsScheduleAdmin || IsGroupAdmin`). Für LESEN ist das in Ordnung,
 * für Mutationen (verlängern, stornieren, ablehnen, Ausleihe beenden) nicht: ein Ressourcen-Admin
 * eines ganz anderen Bereichs könnte sonst per präparierter URL fremde Buchungen verändern.
 *
 * Regel für „modify" (bewusst NICHT ReservationAuthorization::CanEdit):
 *   Application-Admin ODER Admin für den Eigentümer ODER Admin für ALLE Geräte der Buchung.
 * CanEdit ließe bei Multi-Geräte-Buchungen schon EIN administriertes Gerät genügen und koppelt an
 * die Startzeit-Policy — eine überfällige Ausleihe wäre für Nicht-Application-Admins gesperrt,
 * obwohl genau die verlängert oder beendet werden muss.
 *
 * Fail-closed: Kann die Buchung oder die Berechtigung nicht ermittelt werden, ist die Antwort „nein".
 */
class ZhlBookingAuthorization
{
    /**
     * Bestand laden und Änderungsrecht prüfen.
     * @return array{0: ?ReservationView, 1: ?string[]} [$view, $errors] — genau eines ist gesetzt
     */
    public static function LoadModifiable(UserSession $user, string $ref): array
    {
        $view = self::Load($ref);
        if ($view === null) {
            return [null, ['Diese Buchung existiert nicht (mehr) — vielleicht wurde sie storniert.']];
        }
        if (!self::MayModifyView($user, $view)) {
            Log::Error('ZHL: Aktion ohne Berechtigung abgelehnt (ref=%s, user=%s)', $ref, $user->UserId);
            return [null, ['Für diese Buchung fehlt dir die Berechtigung — bitte an das ZHL-Medien-Team wenden.']];
        }
        return [$view, null];
    }

    /** Bestand laden und Genehmigungsrecht prüfen (nativer CanApprove). */
    public static function LoadApprovable(UserSession $user, string $ref): array
    {
        $view = self::Load($ref);
        if ($view === null) {
            return [null, ['Diese Buchung existiert nicht (mehr).']];
        }
        $auth = new ReservationAuthorization(PluginManager::Instance()->LoadAuthorization());
        if (!$auth->CanApprove($view, $user)) {
            Log::Error('ZHL: Genehmigung ohne Berechtigung abgelehnt (ref=%s, user=%s)', $ref, $user->UserId);
            return [null, ['Für dieses Gerät fehlt dir das Genehmigungsrecht — bitte an das ZHL-Medien-Team wenden.']];
        }
        return [$view, null];
    }

    /** Kurzform für Aufrufer ohne Bedarf am Bestand. */
    public static function MayModify(UserSession $user, string $ref): bool
    {
        $view = self::Load($ref);
        return $view !== null && self::MayModifyView($user, $view);
    }

    /** @return ReservationView|null null, wenn es die Buchung nicht (mehr) gibt oder die DB streikt. */
    public static function Load(string $ref): ?ReservationView
    {
        if ($ref === '') {
            return null;
        }
        try {
            $view = (new ReservationViewRepository())->GetReservationForEditing($ref);
        } catch (Throwable $e) {
            Log::Error('ZHL: Buchung nicht ladbar (ref=%s): %s', $ref, $e->getMessage());
            return null;
        }
        if (!($view instanceof ReservationView) || (string)$view->ReferenceNumber === '') {
            return null;
        }
        return $view;
    }

    private static function MayModifyView(UserSession $user, ReservationView $view): bool
    {
        try {
            if ($user->IsAdmin) {
                return true;
            }
            $authService = PluginManager::Instance()->LoadAuthorization();
            if ($authService->IsAdminFor($user, $view->OwnerId)) {
                return true;
            }
            if (empty($view->Resources)) {
                return false; // ohne bekannte Geräte kein „für ALLE Geräte zuständig"
            }
            foreach ($view->Resources as $resource) {
                if (!$authService->CanEditForResource($user, $resource)) {
                    return false;
                }
            }
            return true;
        } catch (Throwable $e) {
            Log::Error('ZHL: Berechtigung nicht prüfbar (ref=%s): %s', $view->ReferenceNumber, $e->getMessage());
            return false; // fail-closed
        }
    }
}
