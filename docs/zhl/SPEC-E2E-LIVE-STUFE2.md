# SPEC-E2E-LIVE Stufe 2 — alle Medien, alle Sets, mit und ohne Zertifikat

Status: Stufe 2A umgesetzt (2026-09-18) nach Codex-Review (§5); Stufe 2B wartet auf Pauls Entscheidung + Vorbereitung (§3). Auftrag Paul: „Testroute erweitern: mehrere und unterschiedliche
Medien, mehrere (alle) Bundles, welche mit nötigem Zertifikat, welche ohne." Basis: `SPEC-E2E-LIVE.md` (Stufe 1,
17/17 grün). Gleiche harten Regeln (§3/§9 dort): Nicht-Admin, keine DB/SSH, Schreibzugriff nur Allowlist.

## 1. Zwei Stufen, weil Prod
Jede Buchung eines Geräts mit Abholpflicht/Einführung/Rückgabetermin erzeugt echte Termine auf meet.zhl-ubt.de
(Kalender von Paul/Hanna/Linnea) und Mails ans Team; ein Storno verschickt CANCEL-ICS. Das ist auf Prod nicht
„mal eben" testbar. Deshalb:

- **Stufe 2A (keine fachlichen Writes, sofort baubar):** Tiefen-Tour über ALLE buchbaren Geräte und ALLE aktiven Sets bis
  unmittelbar vor den Submit. Ergebnis ist eine **Matrix** (Datei + Report-Anhang), die je Gerät/Set belegt,
  welche Gates greifen, ob der Terminplaner Slots liefert und ob das Formular abschickbar wäre.
- **Stufe 2B (schreibend, braucht Vorbereitung):** Buchen + Stornieren je Geräteklasse auf eigens angelegten
  Testgeräten, die nur der Testnutzer sieht und deren Termine bei einem E2E-Mitglied im Terminplaner landen.

## 2. Stufe 2A — Tiefen-Tour (Spec `tests/live/40-deep-tour.spec.js`)
### 2.1 Geräte
- Quelle (nach Codex-Befund geändert): **jede rid 1..`E2E_MAX_RID` (Default 120)** wird über
  `zhl-book.php?rid=` geprüft — das ist die einzige vollständige Nutzersicht. Dashboard verlinkt nur Geräte
  mit freiem 14-Tage-Fenster, der Katalog zeigt einen Repräsentanten je Modell ohne Rechteprüfung. Redirect aufs
  Dashboard = nicht existent/nicht sichtbar (nur gezählt), jeder andere Redirect = harter Befund. Zusätzlich wird
  markiert, ob das Gerät im Dashboard verlinkt war. `E2E_MAX_DEVICES` begrenzt optional.
- Je Gerät `zhl-book.php?rid=<rid>` öffnen. Erwartet: HTTP < 400, kein Fehlwort, entweder Formular
  (`form.zhl-book-card`) ODER ein erklärter Redirect (Dashboard = Gerät nicht buchbar → als Befund
  „nicht buchbar" notieren, kein Fail).
- Matrix-Zeile erfassen (alles aus dem DOM, ohne Interaktion):
  Name (`h2.zhl-h2`), Kategorie, Modus `slot` (`table.zhl-weekgrid`) oder `tag` (`.zhl-monthgrid`),
  Abholung (`#zhl-pickup-wrap` vorhanden, `data-mandatory`), Einführung (`#zhl-einf-wrap`: `data-required`,
  `data-active`; `active=0` = Nutzer ist zertifiziert), Rückgabe (`#zhl-return-wrap`, `data-mandatory`),
  Hauspost (`.zhl-ff-radio` vorhanden), Pflicht-Angaben (`.zhl-attrs [required]`), Dauerlimit
  (`form[data-maxnutzung]`, `data-maxpuffer`).
- Dann **Zeitraum wählen, ohne zu buchen**: `tag`-Modus → erste `td.zhl-mg-cell.s-free[data-day]` mit
  `data-day ≥ heute+7` einmal klicken (ein Klick = ein Tag; setzt `#dayStart/#dayEnd` und löst `ajax=slots`
  aus); `slot`-Modus → wie Stufe 1 die 07:00-Zelle. Keine freie Zelle im sichtbaren Monat → „kein freier Tag"
  notieren, Rest der Zeile bleibt leer.
- Nach dem AJAX: Abhol-Tage (`#zhl-pickup-wrap .zhl-pickup-day`) und Slots (`input[name=pickup_slot]`) zählen,
  ebenso Einführung (`input[name=einf_slot]`) und Rückgabe (`input[name=return_slot]`). Zahl > 0 bei
  Abholpflicht = Terminplaner-Kopplung funktioniert live. 0 bei Pflicht = **Befund** (Warnung, kein Fail:
  kann fachlich „keine Termine frei" sein).
- **Abschickbarkeit ohne Absenden**: Titel `E2E-DEEP (nicht abgeschickt)` eintragen, Pflicht-Angaben füllen,
  je Pflicht-Slot das erste Radio wählen (rein clientseitig), dann `form.checkValidity()` per `page.evaluate`
  auswerten und `#zhl-submit` auf `disabled`/Dauer-Warnbox (`#zhl-limit-warn` sichtbar) prüfen. **Es wird nie
  auf `#zhl-submit` geklickt und nie `form.submit()` gerufen.** `checkValidity()` löst keinen Submit aus.
- Screenshot je Gerät (Formular nach Auswahl).

### 2.2 Sets
- Quelle: `zhl-assistant.php`, alle `a[href*="zhl-assistant.php?bundle="]`. Je Set:
  1. `zhl-assistant.php?bundle=<id>`: Name, Einweisungs-Level (`.zhl-einw.zwingend|empf|berat`), Positionen
     (`.zhl-bundle-items li`, davon `.miss`), Verfügbarkeitsbadge (`.zhl-badge`), Link `zhl-bundle-book.php?bid=`.
  2. `zhl-bundle-book.php?bid=<id>`: erwartete Sonderfälle als Befund, nicht Fail: Redirect auf `zhl-book.php`
     (Set enthält Slot-Gerät, z. B. Videostudio) oder auf `zhl-mehrfach-book.php` (Ein-Positions-Set Menge ≥ 2).
     Sonst: Positionen (`input[name="keep_item[]"]`), Alternativgruppen, Monatsraster-Klick auf ersten freien
     Tag ≥ heute+7 → `#zhl-slots` per AJAX → Wraps zählen wie bei Geräten → `checkValidity()`; nie Submit.
- Screenshot je Set (Assistent + Buchungsformular).

### 2.3 Zertifikate
- `zhl-account.php`: eigene Zertifikate und „erwerbbare Einführungen" auslesen (Textliste).
- Klassifikation je Gerät aus 2.1: `einf=nein` / `einf=nötig, zertifiziert` (`data-active=0`) /
  `einf=nötig, NICHT zertifiziert` (`data-active=1`, Buchung nur mit Einführungs-Slot) / `einf=empfohlen`.
  Sets analog über das Einweisungs-Level. Die Matrix zeigt damit genau, welche Medien „mit nötigem Zertifikat"
  und welche „ohne" sind — aus Sicht des Testnutzers.
- Kreuzprüfung nur als Hinweis (Codex): das Gate liest die Projektion `zhl_certificate`, das Konto liest
  `zhl_cert_grant × zhl_cert_type`; `data-active=0` heißt „zertifiziert ODER Admin-ausgenommen" → deshalb
  `assertNotAdmin()` im `beforeAll`. Konto-Liste wird getrennt nach gültig / abgelaufen / erwerbbar erfasst.

### 2.4 Ausgabe
- `tests-e2e/results/deep-tour-<datum>.md` (Markdown-Tabellen Geräte/Sets, gitignored) + `.json`, zusätzlich
  als Report-Anhang. Summenzeile: n Geräte, davon slot/tag, mit Abholung, mit Einführung (zert./nicht zert.),
  mit Rückgabetermin, Hauspost; n Sets je Level; Anzahl Warnungen (0 Slots bei Pflicht, checkValidity=false,
  nicht buchbar, kein freier Tag).
- Harte Fails nur bei: Serverfehler, unerklärtem Redirect, `checkValidity()=false` obwohl alle Pflichtfelder
  gefüllt wurden (= Formular hat eine unerfüllbare Pflicht), Zertifikats-Kreuzprüfung.

### 2.5 Laufzeit/Schonung
~60 Geräte × (Seite + 1 AJAX) + ~10 Sets × 2 Seiten ≈ 3–4 min, `workers: 1`. Jeder AJAX-Slot-Abruf ist ein
Live-Read gegen meet (`lesson_slots.php`) — wie bei jedem echten Nutzer, kein Schreibzugriff.
Aufruf: `./run-live.sh --deep` (nur 40-deep-tour), Standardlauf bleibt ohne Tiefen-Tour.

## 3. Stufe 2B — schreibend je Geräteklasse (Vorbereitung nötig, Pauls Entscheidung)
Ziel: Buchen + Stornieren für (a) Gerät mit Abholung ohne Einführung, (b) Gerät mit Einführung, Nutzer NICHT
zertifiziert, (c) Gerät mit Einführung, Nutzer zertifiziert, (d) Gerät mit Rückgabetermin, (e) Set ohne
Slot-Gerät, (f) Set mit Einweisung „zwingend".
Voraussetzungen (Konfiguration, kein Code; Runbook folgt nach Freigabe):
1. **meet:** Test-Mitglied „E2E" mit eigenen Termintypen „Übergabe Medien"/„Einführung in Medien" (Namen exakt wie
   `handoverTypeLabels()`), FREI-Blöcke Mo–Fr 07–08. Mails dieses Mitglieds gehen an ein Postfach, das Paul
   kontrolliert. Cross-Booking-Peers (TX/TO) dürfen dieses Mitglied nicht spiegeln.
2. **media:** 3–4 Testgeräte (Kopien passender Typen, Name-Präfix „E2E "), `status=1`, Rechte NUR für user 304,
   `zhl_uebergabe` je Testgerät mit `tp_member_id` = E2E-Mitglied und den gewünschten Modi; ein
   `zhl_cert_grant` für (c). Nicht im öffentlichen Katalog (kein Recht für andere → unsichtbar).
3. **Code:** Allowlist `LIVE_WRITE_RIDS` um die Testgeräte-IDs erweitern; Sweep und `afterAll` um
   Terminplaner-Termine erweitern (Storno über die UI räumt sie mit; Verifikation über `zhl-booking-detail`).
Ohne diese Vorbereitung bleibt 2B aus — ein Lauf gegen echte Geräte würde Termine ins Team-Kalender schreiben.

## 4. Offene Punkte
- Sichtbarkeit der Testgeräte in Admin-Ansichten und im Wochenreport (Übergabe-Zählung) prüfen.
- Ob Stufe 2A regelmäßig laufen soll (Matrix als Drift-Detektor für Übergabe-Matrix-Änderungen).

## 5. Codex-Review Stufe 2 (docs/zhl/codex-findings-e2e-live-stufe2.md) — eingearbeitet
| Befund | Umsetzung |
|---|---|
| Dashboard ∪ Katalog liefert nicht alle Geräte (anyFree-Filter; Katalog = 1 rid je Modell, ohne Rechte) | rid-Durchlauf 1..`E2E_MAX_RID` über `zhl-book.php?rid=` (`probeRid`), Dashboard nur als Markierung |
| `data-active=0` = zertifiziert ODER Admin; Konto und Gate haben verschiedene Quellen; `.zc-title` mischt gültig/abgelaufen/erwerbbar | `assertNotAdmin()` in `beforeAll`; Zertifikate nach Liste getrennt; Kreuzprüfung nur Hinweis |
| 2A ist nicht „alles lesend": Bundle-GET/Mehrfach-Redirect schreiben Session-Nonce; jeder Geräte-GET ruft meet `lesson_slots.php` (GET); Read-only-Vertrag von meet aus diesem Repo nicht beweisbar | Wortlaut „keine fachlichen Writes"; meet-Seite: `lesson_slots.php` ist GET, Schreibfunktionen liegen in anderen Endpunkten ([[zhl-terminplaner-handover-integration]]) |
| Monatszellen `s-alt/s-altx` wurden ignoriert | Ersatzfall zugelassen und in der Matrix als „Pool-Ersatz" markiert |
| Slot-Modus wartete 400 ms statt auf `ajax=slots` | `waitForResponse` auf `ajax=slots` in beiden Modi |
| `submitDisabled` nicht ausgegeben | Hinweis „Submit fachlich gesperrt" in der Matrix |
| Bundle: `keep_item[]` zählt nur abwählbare Positionen; Flags liegen an `#zhl-slots` | Spalte „Flags" aus `#zhl-slots`-Dataset; `keepOptional` statt Positionszahl; Positionen aus dem Assistenten |
| Bundle-Redirects exakt | Klassen: `zhl-book.php?rid=` (Slot-Gerät), `zhl-mehrfach-book.php?typ=` (Ein-Positions-Set ≥2), `zhl-assistant.php` (inaktiv) → Hinweis; alles andere hart |
| Stufe 2B: Isolation reicht nicht | §3 ergänzt: `tp_member_id` auf JEDEM Testgerät, E2E-Mitglied muss Anbieter ALLER `handoverTypeLabels` + Einführungstypen sein, Test-Sets nur mit `specific_resource_id`/eigenem Testtyp, `zhl_cert_type.confirm_email` auf Testpostfach, `hauspost_allowed=0`, TX/TO-Peers, Wochenreport + Mahncron für E2E ausschließen, Zertifikat für (c) über Admin-UI (Projektion), Cleanup gegen LibreBooking UND meet verifizieren |

## 6. Befunde der ersten Matrix (18./19.09.) und Auflösung
| Befund | Ergebnis der Diagnose | Status |
|---|---|---|
| „6 gültige Zertifikate, aber kein Gerät zertifiziert" | **Falscher Alarm des Tests**: bt150952 hat KEINE Zertifikate; der Parser las die Liste „noch erwerbbar" als „gültig" (Listen-Reihenfolge nicht verlässlich). Gate und Konto sind konsistent. | Parser korrigiert (Klassifikation je Karte) |
| Set 9 (Insta360): `einfActive=1`, aber 0 Einführungs- und 0 Abhol-Slots, Submit aktiv | **Echter Bug**: Lade-Flag gilt für den Typ (rid 15/51 „notwendig"), aufgelöst wird rid 12 („empfehlenswert") → AJAX `einf=null`; im Modus „zusammen" leert das JS den Abhol-Picker und rendert keine Einführung → kein Picker, Submit aktiv, Server lehnt erst nach dem Absenden ab. | Fix in `tpl/zhl-bundle-book.tpl` (`combinedActive()` prüft die AJAX-Antwort), Deploy offen |
| Set 10 (Sony ZV1): 0/0/0, Submit aktiv | **Echter Bug**: Alternativgruppe „ton" nicht gewählt → Server liefert keine Geräte/Termine (`devices.ok=false`), das JS versteckte die Notiz und ließ den Submit aktiv. | Fix in `tpl/zhl-bundle-book.tpl` (Notiz sichtbar, Submit gesperrt), Deploy offen |
| rid 21 Videostudio: Einführung nötig, 0 Slots | **Daten/Fenster**: Einführungs-Slots existieren (22.09., 09.10. …), werden aber gegen die Studio-Belegung gefiltert; für Start 09.10. kommen 6 Slots. Hinweistext „Frühester Termin: 22.09." ist für den Slot-Modus irreführend (Studio zu dieser Zeit belegt). | Wortlaut für Slot-Modus umgesetzt + deployt 20.09. (Server-Render + JS; Tagesmodus unverändert). Nebenbeobachtung: der initiale Server-Render filtert Einführungs-Slots NICHT gegen die Studio-Belegung, erst der AJAX-Pfad, Slots können nach der Zeitwahl verschwinden. |
| rid 22 Profi-Kamera: Dauer-Warnbox trotz 1 Tag | **Kalenderlücke**: frühester Rückgabe-Slot „Übergabe Medien" ist 07.10. 14:00; für Ausleihen bis 06.10. sind es >5 Puffertage → Submit gesperrt, nur Sonderfreigabe. Abholslots existieren nur am 22./24.09. | meet liefert im 120-Tage-Fenster nur 22.09., 24.09., 07.–09.10. (je 10–12 Slots), danach nichts; Paul meldet „ausreichend vorhanden", Widerspruch offen, Kalender nur von Paul prüfbar |
| Beratungslink Set 10 → Tutorial | Datenfeld `einweisung_url` im Bundles-Admin; Ziel für „Beratungsangebot" fehlt | 20.09. via Bundles-Admin auf https://meet.zhl-ubt.de gesetzt (vorerst; Set 9 hat keine URL) |
| Gimbal rid 68 „notwendig" vs. rid 69 „moeglich" (gleicher Typ) | Uneinheitliche Übergabe-Matrix; je nach Rotation mal Gate, mal keins | 20.09. rid 68 via Übergabe-Matrix-Admin auf „moeglich" gesetzt (Snapshot `docs/zhl/backups/uebergabe-matrix-form-20260920.json`) |
