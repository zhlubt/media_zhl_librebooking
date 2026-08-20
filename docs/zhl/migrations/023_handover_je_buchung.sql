-- 023: Übergabe/Rückgabe = EINE Zeile je Buchung, mit Geräteliste (2026-08-20, Paul-Entscheid).
--
-- Ausgangslage war uneinheitlich:
--   * Der Buchungs-Flow schrieb EINE Zeile je Buchung — aber mit einem willkürlichen
--     REPRÄSENTATIVGERÄT in resource_id (Anjas Buchung über 6 Brillen: 1 Zeile, 1 Gerät sichtbar).
--   * Der Legacy-Backfill schrieb EINE Zeile JE GERÄT (Buchung 6a312c8d… : 10 Rückgabe-Zeilen).
-- Folge: Mahnungen nannten ein Gerät statt aller, der Geräte-QR fand nur das Repräsentativgerät,
-- und dieselbe Rückgabe erschien je nach Herkunft ein- oder zehnmal.
--
-- Ziel: `resource_id IS NULL` = „gilt für die ganze Reservierung" (so war die Spalte in
-- Migration 002 ohnehin gemeint). Die Geräteliste kommt kanonisch aus `reservation_resources`.
--
-- `einf` bleibt ABSICHTLICH gerätebezogen: eine Einführung gilt einem konkreten Gerät bzw. dessen
-- Zertifikatstyp, nicht der Buchung.
--
-- Idempotent: der zweite Lauf findet keine Duplikate mehr und setzt bereits NULLe Werte erneut NULL.

-- 1+2) Überzählige Zeilen ermitteln und ihre Abhängigkeiten umhängen ------------------------
-- Überlebende je (Buchung, Typ): bevorzugt die Zeile mit Terminplaner-Buchung (die hängt an einem
-- echten Termin), sonst die kleinste id. Die Zwischentabelle hält NUR Integer — eine VARCHAR-Spalte
-- hier hätte die Standard-Kollation der Datenbank und kollidierte beim Join mit
-- `reference_number` (utf8mb4_uca1400_ai_ci auf media.zhl-ubt.de).
DROP TEMPORARY TABLE IF EXISTS zhl_tmp_remap;
CREATE TEMPORARY TABLE zhl_tmp_remap (
  old_id INT UNSIGNED NOT NULL PRIMARY KEY,
  new_id INT UNSIGNED NOT NULL
);

INSERT INTO zhl_tmp_remap (old_id, new_id)
SELECT x.id, x.keep_id FROM (
  SELECT h.id,
         COALESCE(
           (SELECT MIN(h2.id) FROM zhl_booking_handover h2
             WHERE h2.reference_number = h.reference_number AND h2.type = h.type
               AND h2.terminplaner_booking_id IS NOT NULL),
           (SELECT MIN(h3.id) FROM zhl_booking_handover h3
             WHERE h3.reference_number = h.reference_number AND h3.type = h.type)
         ) AS keep_id
    FROM zhl_booking_handover h
   WHERE h.type IN ('pickup','return')
     AND h.reference_number IS NOT NULL AND h.reference_number <> ''
) AS x
 WHERE x.keep_id IS NOT NULL AND x.keep_id <> x.id;

UPDATE zhl_self_return sr
  JOIN zhl_tmp_remap m ON m.old_id = sr.handover_id
   SET sr.handover_id = m.new_id;

UPDATE zhl_rueckgabe_mahnung ma
  JOIN zhl_tmp_remap m ON m.old_id = ma.handover_id
   SET ma.handover_id = m.new_id;

-- 3) Überzählige Zeilen entfernen ------------------------------------------------------------
DELETE h FROM zhl_booking_handover h
  JOIN zhl_tmp_remap m ON m.old_id = h.id;

-- 4) Verbleibende pickup/return-Zeilen auf „ganze Buchung" stellen ---------------------------
UPDATE zhl_booking_handover
   SET resource_id = NULL, updated_at = UTC_TIMESTAMP()
 WHERE type IN ('pickup','return') AND resource_id IS NOT NULL;

DROP TEMPORARY TABLE IF EXISTS zhl_tmp_remap;
