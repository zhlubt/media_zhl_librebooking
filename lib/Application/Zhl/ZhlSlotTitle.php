<?php

/**
 * ZHL — Kalendertitel und Aktenlink für Terminplaner-Buchungen (meet.zhl-ubt.de).
 *
 * Hintergrund (Paul, 2026-11-24): Der Terminplaner benannte jeden Termin nach dem
 * Termintyp, also „Name – Übergabe Medien". Abholung und Rückgabe hießen gleich, das Gerät
 * stand nur in der Notiz im Termintext, den Kalender-Übersichten und Handys nicht zeigen.
 * Darum schickt media beim Buchen einen eigenen Titel („Rückgabe Insta360 X4") und den Link
 * zur Buchungsakte mit; der Terminplaner setzt den Titel in Betreff und iCal-SUMMARY und
 * zeigt den Link nur in der Mail an die zuständige Person.
 */
class ZhlSlotTitle
{
    /** Höchstlänge, die der Terminplaner annimmt (bookings.calendar_title). */
    public const MAX_LENGTH = 150;

    /**
     * „Rückgabe Insta360 X4", „Abholung Insta360 X4, Rode Wireless GO II",
     * „Abholung Insta360 X4 und 3 weitere".
     *
     * @param string   $vorgang     Abholung | Rückgabe | Einführung
     * @param string[] $deviceNames tatsächlich reservierte Geräte (nach Pool-Ersatz)
     */
    public static function Build(string $vorgang, array $deviceNames): string
    {
        $names = array_values(array_filter(array_map(
            static fn($n) => trim(preg_replace('/\s+/u', ' ', (string)$n) ?? ''),
            $deviceNames
        ), static fn($n) => $n !== ''));

        if (count($names) === 0) {
            $geraete = '';
        } elseif (count($names) <= 2) {
            $geraete = implode(', ', $names);
        } else {
            $geraete = $names[0] . ' und ' . (count($names) - 1) . ' weitere';
        }

        $title = trim($vorgang . ' ' . $geraete);
        if (mb_strlen($title) > self::MAX_LENGTH) {
            $title = rtrim(mb_substr($title, 0, self::MAX_LENGTH - 1)) . '…';
        }
        return $title;
    }

    /**
     * Link zur Buchungsakte (Admin-Sicht). Leer, wenn script.url fehlt — der Terminplaner
     * nimmt nur absolute https-Links an.
     */
    public static function OwnerLink(string $scriptUrl, string $referenceNumber): string
    {
        $base = rtrim($scriptUrl, '/');
        if ($referenceNumber === '' || !preg_match('#^https://#i', $base)) {
            return '';
        }
        return $base . '/zhl-buchung-admin.php?ref=' . rawurlencode($referenceNumber);
    }
}
