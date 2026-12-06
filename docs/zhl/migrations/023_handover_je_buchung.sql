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

-- SICHERHEITS-VORPRÜFUNG: nur zusammenführen, was auch wirklich gleich ist. Unterscheiden sich
-- Status, Zeiten, Terminplaner-Buchung oder Zuständige, ginge beim DELETE Information verloren —
-- dann bricht die Migration mit einer Fehlermeldung ab, statt still zu löschen.
-- (Auf media.zhl-ubt.de am 20.08.2026 geprüft: alle 27 Dubletten waren identisch.)
SELECT IF(COUNT(*) = 0, 'ok',
          (SELECT CONCAT('ABBRUCH: ', COUNT(*), ' Dubletten unterscheiden sich vom Ueberlebenden')
             FROM zhl_tmp_remap)) INTO @guard
  FROM zhl_tmp_remap m
  JOIN zhl_booking_handover alt ON alt.id = m.old_id
  JOIN zhl_booking_handover neu ON neu.id = m.new_id
 WHERE NOT (alt.status <=> neu.status
        AND alt.scheduled_start_utc <=> neu.scheduled_start_utc
        AND alt.scheduled_end_utc <=> neu.scheduled_end_utc
        AND alt.terminplaner_booking_id <=> neu.terminplaner_booking_id
        AND alt.staff_member_id <=> neu.staff_member_id);

-- Erzwingt den Abbruch: bei 'ok' wertet IF() den zweiten Zweig gar nicht aus. Andernfalls liefert
-- die skalare Subquery zwei Zeilen → MariaDB-Fehler 1242, das Statement schlägt hart fehl und der
-- Batch-Client bricht ab (ohne --force). Ein Runner, der SQL-Fehler verschluckt, würde weiterlaufen —
-- deshalb prüft der beiliegende Anwender apply023.php ohnehin in EINER Transaktion mit Rollback.
SELECT IF(@guard = 'ok', 1, (SELECT 1 UNION ALL SELECT 2)) INTO @guard_check;

UPDATE zhl_self_return sr
  JOIN zhl_tmp_remap m ON m.old_id = sr.handover_id
   SET sr.handover_id = m.new_id;

-- Historische Mahn-Notizen mitziehen (Tabelle ist auf Prod leer, gehört aber dazu).
UPDATE zhl_overdue_notice n
  JOIN zhl_tmp_remap m ON m.old_id = n.handover_id
   SET n.handover_id = m.new_id;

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
