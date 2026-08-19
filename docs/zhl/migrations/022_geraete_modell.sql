-- 022: Ressourcen-Attribut „Modell" — trennt die MODELLFAMILIE vom Pool-Schlüssel (2026-08-19).
--
-- Warum: „Geräte-Typ" trägt bis heute zwei Bedeutungen gleichzeitig — er ist Pool-Schlüssel
-- (worüber Ersatzgeräte und Bundle-Positionen aufgelöst werden) UND Anzeige-Kategorie. „VR-Brille"
-- umfasst deshalb 12 Geräte aus vier Modellfamilien; wer drei GLEICHE Brillen braucht, kann das
-- nirgends ausdrücken, und der Ersatz-Fallback tauscht eine Meta Quest 3 stillschweigend gegen eine
-- Pico 4. Ein Split von „Geräte-Typ" verbietet sich: die Pools hätten dann nur noch 3 Einheiten,
-- und das Bundle „VR-Lehrveranstaltung" (quantity 5) wäre nie mehr erfüllbar.
--
-- Deshalb ADDITIV: ein zweites Attribut. „Geräte-Typ" bleibt unverändert, alles Bestehende läuft
-- weiter. Geräte ohne Modellwert verhalten sich exakt wie bisher.
--
-- Idempotent: Attribut per NOT EXISTS, Werte per „erst löschen, dann setzen" je Ressource.
-- Die numerische Attribut-ID wird NICHT angenommen — sie ist je Installation verschieden.

-- 1) Attribut anlegen (Kategorie 4 = RESOURCE, display_type 1 = Textfeld) --------------------
INSERT INTO custom_attributes
  (display_label, display_type, attribute_category, validation_regex, is_required,
   possible_values, sort_order, admin_only, secondary_category, secondary_entity_ids, is_private)
SELECT 'Modell', 1, 4, NULL, 0, NULL, 2, NULL, NULL, NULL, NULL
 WHERE NOT EXISTS (
   SELECT 1 FROM custom_attributes WHERE display_label = 'Modell' AND attribute_category = 4
 );

SET @modell := (SELECT custom_attribute_id FROM custom_attributes
                 WHERE display_label = 'Modell' AND attribute_category = 4
                 ORDER BY custom_attribute_id LIMIT 1);

-- 2) Werte setzen ---------------------------------------------------------------------------
-- Modellbezeichnung = Herstellerangabe OHNE die Einheiten-Nummer aus dem Ressourcennamen
-- („Meta Quest 3_1" → „Meta Quest 3"). Bei Einzelstücken ist Modell = Produktname.
-- Schreibweise bewusst so, wie sie im System bereits verwendet wird — keine stille Normalisierung.

DELETE FROM custom_attribute_values
 WHERE custom_attribute_id = @modell AND attribute_category = 4;

INSERT INTO custom_attribute_values (custom_attribute_id, attribute_value, entity_id, attribute_category)
SELECT @modell, m.modell, m.rid, 4
  FROM (
    -- VR-Brillen (der eigentliche Anlass) ---------------------------------------------------
    SELECT  5 AS rid, 'Meta Quest 2'                                   AS modell UNION ALL
    SELECT  6, 'Meta Quest 2'            UNION ALL
    SELECT  7, 'Meta Quest 2'            UNION ALL
    SELECT 38, 'Meta Quest 3'            UNION ALL
    SELECT 39, 'Meta Quest 3'            UNION ALL
    SELECT 40, 'Meta Quest 3'            UNION ALL
    SELECT  8, 'Meta Quest Pro'          UNION ALL
    SELECT  9, 'Meta Quest Pro'          UNION ALL
    SELECT 10, 'Meta Quest Pro'          UNION ALL
    SELECT 41, 'Pico 4'                  UNION ALL
    SELECT 42, 'Pico 4'                  UNION ALL
    SELECT 43, 'Pico 4'                  UNION ALL
    -- AR-Brillen ---------------------------------------------------------------------------
    SELECT 16, 'Microsoft HoloLens 2'    UNION ALL
    SELECT 17, 'Microsoft HoloLens 2'    UNION ALL
    SELECT 18, 'Microsoft HoloLens 2'    UNION ALL
    SELECT 19, 'Microsoft HoloLens 2'    UNION ALL
    SELECT 20, 'Microsoft HoloLens 2'    UNION ALL
    -- Funkmikrofone ------------------------------------------------------------------------
    SELECT 45, 'DJI Mic'                 UNION ALL
    SELECT 46, 'DJI Mic'                 UNION ALL
    SELECT 47, 'DJI Mic'                 UNION ALL
    SELECT 57, 'DJI Mic'                 UNION ALL
    SELECT 58, 'DJI Mic'                 UNION ALL
    SELECT 59, 'DJI Mic'                 UNION ALL
    SELECT 60, 'DJI Mic'                 UNION ALL
    SELECT 61, 'DJI Mic (Version 3)'     UNION ALL
    SELECT 52, 'Rode Wireless GO II'     UNION ALL
    SELECT 71, 'Rode Go Mic 2'           UNION ALL
    -- Richtmikrofone / Mikrofon-Zubehör ----------------------------------------------------
    SELECT 65, 'Rode VideoMic'           UNION ALL
    SELECT 66, 'Rode VideoMic Stereo'    UNION ALL
    SELECT 67, 'Mikrofon-Haltearm'       UNION ALL
    -- Podcast ------------------------------------------------------------------------------
    SELECT 28, 'Shure SM7B (2x) + Zoom H8' UNION ALL
    SELECT 29, 'Blue Yeti'               UNION ALL
    -- Kameras ------------------------------------------------------------------------------
    SELECT 22, 'Blackmagic Pocket Cinema Camera 6K Pro' UNION ALL
    SELECT 27, 'Sony ZV1'                UNION ALL
    SELECT 37, 'DJI Mini 4 Pro'          UNION ALL
    SELECT 12, 'Insta360 Pro 2'          UNION ALL
    SELECT 15, 'Insta360 X3'             UNION ALL
    SELECT 51, 'Insta360 X4'             UNION ALL
    -- Objektive / Halterungen --------------------------------------------------------------
    SELECT 62, 'Sigma 24-105mm'          UNION ALL
    SELECT 63, 'Tokina ATX-1 11-20mm'    UNION ALL
    SELECT 64, 'Sigma 18-35mm'           UNION ALL
    SELECT 68, 'DJI RS 3 Pro'            UNION ALL
    SELECT 69, 'DJI Ronin-SC'            UNION ALL
    SELECT 70, 'Manfrotto Alu-Stativ'    UNION ALL
    -- Smartphone-Kits / Schnittplätze ------------------------------------------------------
    SELECT 48, 'All-in-One Video Kit for Smartphone Creators' UNION ALL
    SELECT 49, 'All-in-One Video Kit for Smartphone Creators' UNION ALL
    SELECT 50, 'All-in-One Video Kit for Smartphone Creators' UNION ALL
    SELECT 53, 'Lenovo Legion 7'         UNION ALL
    SELECT 54, 'Lenovo Legion 7'         UNION ALL
    SELECT 55, 'Lenovo Legion 7'         UNION ALL
    SELECT 56, 'Lenovo Legion 7'         UNION ALL
    -- Moderation / Studio ------------------------------------------------------------------
    SELECT 30, 'Flipchart'               UNION ALL
    SELECT 31, 'Flipchart'               UNION ALL
    SELECT 32, 'Metaplanwand'            UNION ALL
    SELECT 33, 'Metaplanwand'            UNION ALL
    SELECT 34, 'Metaplanwand'            UNION ALL
    SELECT 35, 'Moderationskoffer'       UNION ALL
    SELECT 36, 'Moderationstasche'       UNION ALL
    SELECT 21, 'ZHL Videostudio'
  ) AS m
  -- Nur für Ressourcen, die es wirklich gibt (schützt vor Karteileichen nach Umbauten).
  JOIN resources r ON r.resource_id = m.rid;
