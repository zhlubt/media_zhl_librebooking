-- 025: Bundle-Positionen bekommen Modell-Filter und wählbare Menge (2026-08-20).
--
-- Bisher konnte eine Position nur „n Geräte des Typs X" verlangen. Bei „3× Funkmikrofon" konnte
-- deshalb ein Rode Go Mic 2 zwischen zwei DJI Mics landen — dieselbe Ungenauigkeit wie bei den
-- VR-Brillen, nur eine Ebene tiefer. `specific_resource_id` löst das nur für GENAU EIN Gerät.
--
--   model_label  NULL = jedes Modell des Typs (wie bisher), sonst nur dieses Modell (Attribut aus
--                Migration 022). Der Resolver filtert bereits darauf.
--   qty_min/max  NULL = feste Menge wie bisher. Gesetzt = der Nutzer wählt die Menge im Formular
--                innerhalb der Grenzen; `quantity` bleibt die Vorbelegung.
--
-- Idempotent über IF NOT EXISTS (MariaDB 10.2+).

ALTER TABLE zhl_bundle_item
  ADD COLUMN IF NOT EXISTS model_label VARCHAR(120) NULL AFTER type_label,
  ADD COLUMN IF NOT EXISTS qty_min SMALLINT UNSIGNED NULL AFTER quantity,
  ADD COLUMN IF NOT EXISTS qty_max SMALLINT UNSIGNED NULL AFTER qty_min;
