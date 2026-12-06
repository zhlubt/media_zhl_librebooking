-- 024: Bundle 5 auflösen, Bundle 6 den Yeti-Rückfall geben (2026-08-20, Paul-Entscheid).
--
-- (A) Bundle 5 „VR-Lehrveranstaltung" bestand aus EINER Position (VR-Brille, quantity 5 FEST) und
--     war damit fachlich nichts anderes als „n Geräte desselben Typs" — nur ohne wählbare Menge und
--     ohne Modellwahl. Genau daraus entstanden Anjas zwei modellgemischte Sätze. Der neue Weg
--     `zhl-mehrfach-book.php` kann beides, deshalb wird das Bundle abgeschaltet. Bestehende Links
--     laufen nicht ins Leere: ZhlBundleBookPresenter leitet Ein-Positions-Bundles dorthin um.
--     Nur `active = 0` — die Positionen bleiben stehen, damit die Umleitung Typ und Menge kennt
--     und die Entscheidung reversibel ist.
--
-- (B) Bundle 6 „Podcast aufnehmen" sollte laut Migration 021 eine Auto-Alternativgruppe bekommen
--     (Shure bevorzugt, sonst Yeti). Migration 021 hatte die Attribut-ID 15 fest verdrahtet und lief
--     auf Prod als No-op; die Gruppe fehlt bis heute. Folge: ist das Shure belegt, ist das ganze
--     Bundle unbuchbar, obwohl das Yeti frei wäre.
--
-- Idempotent: UPDATEs sind wertsetzend, das INSERT prüft per NOT EXISTS.

-- (A) ---------------------------------------------------------------------------------------
UPDATE zhl_bundle SET active = 0 WHERE id = 5 AND name = 'VR-Lehrveranstaltung';

-- (B) ---------------------------------------------------------------------------------------
-- Bestehende Shure-Position zur ersten Option der Auto-Gruppe machen (sort_order 0 = Vorrang).
UPDATE zhl_bundle_item
   SET alt_group  = 'podcastmic',
       alt_mode   = 'auto',
       required   = 1,
       quantity   = 1,
       sort_order = 0
 WHERE bundle_id = 6
   AND type_label = 'Podcast-Mikrofon (Shure)'
   AND phase = 'main';

-- Yeti als nachrangige Option ergänzen.
INSERT INTO zhl_bundle_item
  (bundle_id, type_label, quantity, required, alt_group, alt_mode, phase, sort_order, note)
SELECT 6, 'Podcast-Mikrofon (Yeti)', 1, 1, 'podcastmic', 'auto', 'main', 1,
       'Nachrangige Alternative — wird genommen, wenn das Shure-Set belegt ist.'
 WHERE NOT EXISTS (
   SELECT 1 FROM (SELECT * FROM zhl_bundle_item) AS t
    WHERE t.bundle_id = 6 AND t.alt_group = 'podcastmic' AND t.type_label = 'Podcast-Mikrofon (Yeti)'
 );
