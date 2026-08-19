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
-- IDEMPOTENT: Attribut per NOT EXISTS; Werte nur für die hier gepflegten Ressourcen zurückgesetzt
-- (kein pauschales DELETE — sonst verlöre ein zweiter Lauf später ergänzte Geräte und manuelle
-- Korrekturen). Die numerische Attribut-ID wird NICHT angenommen, sie ist je Installation anders.
--
-- ACHTUNG: Die Ressourcen-IDs unten gelten für media.zhl-ubt.de. Der Guard auf „Geräte-Typ"
-- verhindert, dass in einer fremden Installation wahllos Geräte beschriftet werden.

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
SET @typ := (SELECT custom_attribute_id FROM custom_attributes
              WHERE display_label = 'Geräte-Typ' AND attribute_category = 4
              ORDER BY custom_attribute_id LIMIT 1);

-- 2) Zuordnung Ressource → Modell in einer temporären Tabelle ------------------------------
-- Modellbezeichnung = Herstellerangabe OHNE die Einheiten-Nummer aus dem Ressourcennamen
-- („Meta Quest 3_1" → „Meta Quest 3"). Bei Einzelstücken ist Modell = Produktname.
-- Schreibweise bewusst so, wie sie im System bereits verwendet wird — keine stille Normalisierung.
DROP TEMPORARY TABLE IF EXISTS zhl_tmp_modell;
CREATE TEMPORARY TABLE zhl_tmp_modell (rid SMALLINT UNSIGNED PRIMARY KEY, modell VARCHAR(120) NOT NULL);
INSERT INTO zhl_tmp_modell (rid, modell) VALUES
  ( 5, 'Meta Quest 2'),
  ( 6, 'Meta Quest 2'),
  ( 7, 'Meta Quest 2'),
  ( 8, 'Meta Quest Pro'),
  ( 9, 'Meta Quest Pro'),
  (10, 'Meta Quest Pro'),
  (12, 'Insta360 Pro 2'),
  (15, 'Insta360 X3'),
  (16, 'Microsoft HoloLens 2'),
  (17, 'Microsoft HoloLens 2'),
  (18, 'Microsoft HoloLens 2'),
  (19, 'Microsoft HoloLens 2'),
  (20, 'Microsoft HoloLens 2'),
  (21, 'ZHL Videostudio'),
  (22, 'Blackmagic Pocket Cinema Camera 6K Pro'),
  (27, 'Sony ZV1'),
  (28, 'Shure SM7B (2x) + Zoom H8'),
  (29, 'Blue Yeti'),
  (30, 'Flipchart'),
  (31, 'Flipchart'),
  (32, 'Metaplanwand'),
  (33, 'Metaplanwand'),
  (34, 'Metaplanwand'),
  (35, 'Moderationskoffer'),
  (36, 'Moderationstasche'),
  (37, 'DJI Mini 4 Pro'),
  (38, 'Meta Quest 3'),
  (39, 'Meta Quest 3'),
  (40, 'Meta Quest 3'),
  (41, 'Pico 4'),
  (42, 'Pico 4'),
  (43, 'Pico 4'),
  (45, 'DJI Mic'),
  (46, 'DJI Mic'),
  (47, 'DJI Mic'),
  (48, 'All-in-One Video Kit for Smartphone Creators'),
  (49, 'All-in-One Video Kit for Smartphone Creators'),
  (50, 'All-in-One Video Kit for Smartphone Creators'),
  (51, 'Insta360 X4'),
  (52, 'Rode Wireless GO II'),
  (53, 'Lenovo Legion 7'),
  (54, 'Lenovo Legion 7'),
  (55, 'Lenovo Legion 7'),
  (56, 'Lenovo Legion 7'),
  (57, 'DJI Mic'),
  (58, 'DJI Mic'),
  (59, 'DJI Mic'),
  (60, 'DJI Mic'),
  (61, 'DJI Mic (Version 3)'),
  (62, 'Sigma 24-105mm'),
  (63, 'Tokina ATX-1 11-20mm'),
  (64, 'Sigma 18-35mm'),
  (65, 'Rode VideoMic'),
  (66, 'Rode VideoMic Stereo'),
  (67, 'Mikrofon-Haltearm'),
  (68, 'DJI RS 3 Pro'),
  (69, 'DJI Ronin-SC'),
  (70, 'Manfrotto Alu-Stativ'),
  (71, 'Rode Go Mic 2');

-- 3) Alte Werte NUR dieser Ressourcen entfernen --------------------------------------------
DELETE cav FROM custom_attribute_values cav
  JOIN zhl_tmp_modell t ON t.rid = cav.entity_id
 WHERE cav.custom_attribute_id = @modell AND cav.attribute_category = 4;

-- 4) Setzen — nur für existierende Ressourcen MIT Geräte-Typ (Fremdinstallations-Guard) -----
INSERT INTO custom_attribute_values (custom_attribute_id, attribute_value, entity_id, attribute_category)
SELECT @modell, t.modell, t.rid, 4
  FROM zhl_tmp_modell t
  JOIN resources r ON r.resource_id = t.rid
  JOIN custom_attribute_values ct ON ct.entity_id = t.rid
       AND ct.custom_attribute_id = @typ AND ct.attribute_category = 4;

DROP TEMPORARY TABLE IF EXISTS zhl_tmp_modell;
