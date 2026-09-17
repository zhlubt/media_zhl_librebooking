-- 034: Zugangshinweis je Geräte-Typ, NUR für die Bestätigungs-Mail (2026-09-17).
--
-- Für Räume mit Selbst-Zugang (Podcaststudio, Videostudio) muss der Code des Transponder-Tresors
-- an den Buchenden gehen — aber nirgends sonst sichtbar sein. info_text taugt dafür nicht: er
-- erscheint als Tooltip am Bundle (jeder eingeloggte Nutzer) und zhl_typeinfo_sync.php überschreibt
-- ihn. mail_hint liest nur ZhlTypeInfo::ForReference(..., withHint: true) aus den Mail-Pfaden;
-- die Erfolgsseite (?booked=<ref>, ohne Besitz-Prüfung) bekommt ihn nicht.
--
-- Zielplattform MariaDB 11.4 (media.zhl-ubt.de). Idempotent über ADD COLUMN IF NOT EXISTS.

ALTER TABLE zhl_type_info ADD COLUMN IF NOT EXISTS mail_hint TEXT NULL AFTER info_text;
