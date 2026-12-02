<?php

/**
 * Zertifikat = buchbar.
 *
 * Das Einführungs-Gate (zhl_certificate) und das native Buchungsrecht (user_resource_permissions) sind
 * zwei getrennte Prüfungen. Ein Zertifikat allein reichte deshalb nicht: Fehlte die Rechtezeile oder stand
 * sie auf „nur ansehen", zeigte die Buchungsseite „Keine Einführung nötig" und die native Prüfung lehnte
 * beim Absenden trotzdem ab („keine Berechtigung für eine oder mehrere der angefragten Ressourcen",
 * Fall 02.12.2026).
 *
 * Regel: Überall, wo die Projektion zhl_certificate neu geschrieben wird, wird im selben Umfang
 * (alle Nutzer oder ein Nutzer) das Buchungsrecht nachgezogen. Wer ein gültiges Zertifikat für ein Gerät
 * hält, bekommt dort das volle Buchungsrecht; eine vorhandene Zeile „nur ansehen" wird angehoben.
 * Ein Entzug des Zertifikats nimmt das Buchungsrecht NICHT zurück (dann greift wieder das Einführungs-Gate).
 *
 * Bewusst ohne Framework-Abhängigkeit auf Dateiebene: Web/zhl-cert-confirm.php ist eine eigenständige
 * PDO-Seite und bindet diese Datei direkt ein.
 */
class ZhlCertPermission
{
    /** Entspricht ResourcePermissionType::Full (hier als Zahl, weil die PDO-Seite das Framework nicht lädt). */
    private const PERMISSION_FULL = 0;

    /**
     * Für Seiten mit LibreBooking-Datenbankschicht (ServiceLocator::GetDatabase()).
     *
     * @param int|null $userId null = alle Inhaber gültiger Zertifikate, sonst nur dieser Nutzer
     */
    public static function EnsureBookable($db, ?int $userId = null): void
    {
        $cmd = new AdHocCommand(self::sql($userId !== null ? '@certuid' : null));
        if ($userId !== null) {
            $cmd->AddParameter(new Parameter('@certuid', $userId));
        }
        $db->Execute($cmd);
    }

    /**
     * Für eigenständige PDO-Seiten ohne Framework.
     *
     * @param int|null $userId null = alle Inhaber gültiger Zertifikate, sonst nur dieser Nutzer
     */
    public static function EnsureBookablePdo(PDO $pdo, ?int $userId = null): void
    {
        $st = $pdo->prepare(self::sql($userId !== null ? '?' : null));
        $st->execute($userId !== null ? [$userId] : []);
    }

    /**
     * @param string|null $userPlaceholder Platzhalter für die Nutzer-ID oder null für alle Nutzer
     */
    private static function sql(?string $userPlaceholder): string
    {
        // permission_id bleibt beim Spalten-Default. JOIN auf users/resources: zhl_certificate hat keine
        // Fremdschlüssel, eine verwaiste Zeile würde sonst den ganzen INSERT an den FKs von
        // user_resource_permissions scheitern lassen.
        return 'INSERT INTO user_resource_permissions (user_id, resource_id, permission_type) '
            . 'SELECT c.user_id, c.resource_id, ' . self::PERMISSION_FULL . ' '
            . 'FROM zhl_certificate c '
            . 'JOIN users u ON u.user_id = c.user_id '
            . 'JOIN resources r ON r.resource_id = c.resource_id '
            . 'WHERE (c.expires_at IS NULL OR c.expires_at > UTC_TIMESTAMP())'
            . ($userPlaceholder !== null ? ' AND c.user_id = ' . $userPlaceholder : '')
            . ' ON DUPLICATE KEY UPDATE permission_type = ' . self::PERMISSION_FULL;
    }
}
