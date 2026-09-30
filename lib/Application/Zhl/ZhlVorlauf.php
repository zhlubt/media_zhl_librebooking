<?php

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlSettings.php');

/**
 * ZHL — Toleranz auf die native Vorlauffrist (`resources.min_notice_time_add`).
 *
 * Fachlicher Hintergrund (Nutzer-Entscheidung 2026-09-30): Der Ausleihende trägt seine
 * NUTZUNGSZEIT ein, nicht „Nutzungszeit plus Puffer für die Abholung". Weil die Reservierung
 * beim Buchen auf den ABHOLTAG vorgezogen wird (ZhlBookPresenter, „Reservierungsbeginn =
 * ABHOLTAG"), prüft die native ResourceMinimumNoticeRuleAdd die Frist gegen diesen vorgezogenen
 * Start — und zwar auf die Minute genau. Eine 7-Tage-Frist schlug damit schon zu, wenn die
 * Abholung am siebten Tag morgens lag, obwohl der Termin fachlich völlig in Ordnung ist.
 *
 * Regel: Das ZHL kann nicht innerhalb von 24 Stunden reagieren, sehr wohl aber in sechs Tagen.
 * Deshalb wird die Frist um eine Toleranz (Default 24 h) entspannt:
 *
 *     effektiver Vorlauf = min_notice_time_add − Toleranz
 *
 * Quelle der Toleranz, in dieser Reihenfolge:
 *  1. `zhl_uebergabe.vorlauf_toleranz_h` des Geräts, wenn > 0 (die Spalte existierte seit
 *     Migration 009, wurde aber nie ausgewertet — hier wird sie scharf geschaltet),
 *  2. sonst der globale Default `zhl_settings['vorlauf_toleranz_h']` (Migration 037 setzt 24).
 *
 * `0` am Gerät heißt also „globalen Default nehmen", nicht „keine Toleranz". Wer ein Gerät
 * hart auf die Minute binden will, setzt den globalen Default auf 0 oder gibt dem Gerät eine
 * größere Frist.
 */
class ZhlVorlauf
{
    /** Schlüssel des globalen Defaults in zhl_settings. */
    public const SETTING_KEY = 'vorlauf_toleranz_h';

    /** Fallback, falls weder Gerät noch zhl_settings etwas hergeben. */
    public const DEFAULT_TOLERANZ_H = 24;

    /** @var array<int,int> resource_id => Toleranz in Stunden (Request-Cache) */
    private static $geraetCache = [];

    /** @var int|null globaler Default in Stunden (Request-Cache) */
    private static $globalCache = null;

    /** Globale Toleranz in Stunden (zhl_settings, Default 24). */
    public static function GlobaleToleranzStunden(): int
    {
        if (self::$globalCache === null) {
            self::$globalCache = max(0, ZhlSettings::GetInt(self::SETTING_KEY, self::DEFAULT_TOLERANZ_H));
        }
        return self::$globalCache;
    }

    /** Effektive Toleranz des Geräts in Sekunden (Geräte-Override vor globalem Default). */
    public static function ToleranzSekunden(int $resourceId): int
    {
        if (!array_key_exists($resourceId, self::$geraetCache)) {
            self::$geraetCache[$resourceId] = self::LadeGeraetToleranz($resourceId);
        }
        $h = self::$geraetCache[$resourceId] > 0 ? self::$geraetCache[$resourceId] : self::GlobaleToleranzStunden();
        return $h * 3600;
    }

    /**
     * Effektive Vorlauffrist in Sekunden: rohe Frist minus Toleranz, nie negativ.
     * $rawNoticeSec = resources.min_notice_time_add.
     */
    public static function EffektiverVorlauf(int $resourceId, int $rawNoticeSec): int
    {
        if ($rawNoticeSec <= 0) {
            return 0;
        }
        return max(0, $rawNoticeSec - self::ToleranzSekunden($resourceId));
    }

    /** Cache leeren (Tests, Admin-Speichern im selben Request). */
    public static function CacheLeeren(): void
    {
        self::$geraetCache = [];
        self::$globalCache = null;
    }

    private static function LadeGeraetToleranz(int $resourceId): int
    {
        try {
            $cmd = new AdHocCommand('SELECT vorlauf_toleranz_h FROM zhl_uebergabe WHERE resource_id = @r LIMIT 1');
            $cmd->AddParameter(new Parameter('@r', $resourceId));
            $reader = ServiceLocator::GetDatabase()->Query($cmd);
            $row = $reader->GetRow();
            $reader->Free();
            return $row !== false && $row !== null ? max(0, (int)$row['vorlauf_toleranz_h']) : 0;
        } catch (Exception $e) {
            // Kein Grund, eine Buchung an einer fehlenden Zeile scheitern zu lassen — globaler Default greift.
            return 0;
        }
    }
}
