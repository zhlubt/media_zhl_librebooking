# SPEC-E2E-LIVE — Playwright-Ausprobier-System gegen media.zhl-ubt.de

Status: UMGESETZT + verifiziert 2026-09-18 (Codex-Review §9; drei Live-Läufe grün, letzter Volllauf 17/17, Ref 6aad9a8a01d37520176833 gebucht+storniert, Slot 25.09. 07–08). Offen aus §7: Mail-Kontrolle im Postfach des Testnutzers + `reservation.notify.*`-Flags in der Live-config.php. Auftrag Paul: „ein System, das es ermöglicht, die
gesamte Seite auszuprobieren: klicken, anmelden, abmelden, etwas buchen, etwas stornieren."

## 1. Ziel und Abgrenzung
- **Ziel:** Ein Kommando (`tests-e2e/run-live.sh`) fährt headless durch die LIVE-Seite
  media.zhl-ubt.de als **regulärer Nutzer** (bt150952@uni-bayreuth.de, user_id 304, KEIN Admin)
  und belegt mit Screenshots + Report, dass Login, Navigation, Buchen und Stornieren funktionieren.
- **Nur über die Oberfläche.** Keine DB-Zugriffe, kein SSH, keine API-Abkürzungen (Ausnahme:
  keine). Was der Nutzer nicht klicken kann, prüft der Test nicht.
- **Nicht Ziel (Phase 1):** Admin-Seiten, Bundle-/Mehrfach-Buchung mit Abhol-/Einführungs-/
  Rückgabe-Termin (erzeugt echte Terminplaner-Buchungen auf meet.zhl-ubt.de + Mails an das Team),
  Hauspost, Selbst-Rückgabe, Sonderfreigabe. Diese Flows werden nur bis zur Formularansicht
  „angeklickt" (Render-Check), nie abgeschickt.

## 2. Warum Live und nicht lokal
Das alte `tests-e2e` (Juni 2026) lief gegen eine lokale `php -S`-Instanz mit Live-Dump und
Seed-Usern. Die lokale Kette (Dump ziehen = Prod-Read, MariaDB-Docker, config.php) ist seit dem
UI-Takeover nicht mehr gepflegt; die Specs testen noch `reservation.php`/`psiattribute5`, die
ZHL-Nutzer nie sehen. Paul hat explizit einen Live-Nutzer gestellt. Das lokale Projekt bleibt als
`local` erhalten, wird aber nicht angefasst.

## 3. Sicherheitsregeln für Prod (harte Regeln im Code)
| Regel | Umsetzung |
|---|---|
| Nie als Admin | Helper bricht ab, wenn nach Login das Dashboard Admin-Elemente zeigt (`zhl-mode`-Link zu Admin-Bereichen). Admins umgehen Vorlauf/Dauer/Gates. |
| Schreibende Aktion nur auf **einer** freigegebenen Ressource | Default **Podcaststudio rid 72 / sid 9** (Mig 035: keine Einführung, keine Abholung, keine Rückgabe-Pflicht, kein Hauspost → `pickupApplies`/`returnApplies` = false → **kein** Terminplaner-Call, keine Team-Mail). Override nur per `E2E_RID`/`E2E_SID`. |
| Jede Buchung eindeutig markiert | Projekttitel `E2E-TEST <ISO-Zeitstempel> <Run-ID>`. |
| Jede Buchung wird im selben Lauf storniert | Storno ist Teil des Tests UND im `afterAll`-Teardown (idempotent, über die UI). Zusätzlich **Sweep am Start**: alle „Aktuell/Bevorstehend"-Buchungen des Testnutzers mit Titel-Präfix `E2E-TEST` werden storniert (Altlasten früherer abgebrochener Läufe). Fremde Titel werden nie angefasst. |
| Slot weit genug in der Zukunft, aber nur ein Stunden-Slot | Nächster Werktag ≥ heute+7 (deckt `min_notice`), erste freie Zelle im Wochenraster **07:00–08:00** (Randzeit, minimales Kollisionsrisiko mit echten Nutzern). Ist die Woche voll → nächste Woche, max. 3 Wochen, sonst Test „skipped" mit Begründung (kein Fehler). |
| Keine Mail-Nebenwirkung an Dritte | Buchung → `sendMediaInfoMail` nur an den Testnutzer selbst (enthält den Podcast-Tresor-Code — Postfach ist Pauls). Storno → Snapshot in `zhl_cancelled_booking` (sichtbar nur im Tab „Storniert" des Testnutzers). Natives LibreBooking-Notify: wird in Phase 0 einmal manuell beobachtet (siehe §7). |
| Keine Zugangsdaten im Repo | `E2E_USER_EMAIL` / `E2E_USER_PW` in `librebooking/.zhl-credentials` (gitignored); Loader liest nur `^KEY=value`-Zeilen. Fallback: Umgebungsvariablen. Passwort erscheint nie in Report/Trace (Playwright-`trace` aus für den Login-Schritt; Screenshot erst nach Absenden). |
| Ein Lauf zur Zeit | `workers: 1`, `fullyParallel: false`, `retries: 0` (ein Retry würde doppelt buchen). |

## 4. Aufbau (Erweiterung von `tests-e2e/`, keine neue Toolchain)
```
tests-e2e/
  playwright.config.js      Projekte: local (wie bisher) + live (baseURL https://media.zhl-ubt.de/Web/)
  run-live.sh               Einstieg: prüft Creds, setzt ZHL_TARGET=live, startet nur Projekt live, öffnet Report optional
  tests/live/
    _live.js                Helper: creds(), login(page), logout(page), expectNoServerError(page),
                            assertNotAdmin(page), listOwnBookings(page), cancelByRef(page, ref), sweepE2E(page)
    00-public.spec.js       zhl-start (Katalog), zhl-login laden; geschützte Seite ohne Login → Redirect Login
    10-auth.spec.js         echtes Formular-Login → Dashboard; falsches Passwort → bleibt auf Login mit Hinweis;
                            Abmelden über den Dashboard-Link → geschützte Seite wieder auf Login
    20-tour.spec.js         eingeloggt alle Nutzerseiten „anklicken": zhl-dashboard (+ Suche, Kategorie-Chips),
                            zhl-assistant (jedes aktive Set öffnen), zhl-bookings (alle Tabs), zhl-account,
                            zhl-book für 3 Geräte-Typen (Formular rendert), zhl-bundle-book + zhl-mehrfach-book
                            (rendert, KEIN Submit), zhl-termin-anfrage (rendert). Je Seite: HTTP 200, Fehlwortscan,
                            Screenshot, gesammelte Konsolen-/Page-Errors (transiente Netzfehler ignoriert).
    30-booking-lifecycle.spec.js  serial: Sweep → zhl-book.php?rid=72&sid=9 → Werktag/Slot wählen → Titel →
                            Absenden → Erfolgsseite `?booked=<ref>` → zhl-bookings zeigt Ref unter „Bevorstehend"
                            → zhl-booking-detail.php?id=<ref> → „Ausleihe stornieren" (confirm-Dialog akzeptieren)
                            → Ref weg aus „Bevorstehend", vorhanden unter „Storniert" → Slot im Raster wieder frei.
                            afterAll: falls Ref noch aktiv → cancelByRef.
```
- Fehlwortscan (`expectNoServerError`): `Fatal error`, `Uncaught`, `Warning:`, `SQLSTATE`, `Stack trace`,
  `Unknown column`, `schiefgelaufen`, `is not valid JSON` im `body`-Text.
- Report: `playwright-report/` (HTML, gitignored) + `test-results/` mit Screenshots pro Schritt; Konsolen-Log als
  Attachment. `run-live.sh` gibt am Ende Pfad + Kurzfazit (bestanden/übersprungen/gescheitert) aus.
- Selektoren (aus den Templates verifiziert): Login `#email`, `#password`, `button[name=login]` in `form#login`;
  Abmelden `a.zhl-mode-logout` (→ `logout.php`); Buchen: Raster `table.zhl-weekgrid td.s-free[data-day][data-b]`,
  Klick Start + Klick Ende (gleiche Zelle = 1 Stunde), Hidden `#slotDay/#slotBegin/#slotEnd` gefüllt,
  `input[name=projectTitle]`, Submit `#zhl-submit`; Storno: `form[action*="zhl-booking-detail.php?id="] button[type=submit]`
  mit `page.once('dialog', d => d.accept())`.

## 5. Ablauf eines Laufs
1. `./tests-e2e/run-live.sh` → Creds vorhanden? sonst Abbruch mit Hinweis, wo sie hingehören.
2. Playwright startet Chromium (gecacht unter `~/Library/Caches/ms-playwright`, kein Download).
3. Specs laufen sequentiell 00 → 10 → 20 → 30. 30 ist `test.describe.configure({ mode: 'serial' })`.
4. Ergebnis: Konsole (list-Reporter) + `npm run report` für den HTML-Report mit Screenshots.

## 6. Was der Lauf NICHT beweist (bewusst)
- Mails kommen an (nur „Server hat gebucht"); Terminplaner-Kopplung; Hauspost; Einführungs-Aushandlung;
  Sonderfreigabe; Admin-Seiten. Kandidaten für Phase 2 mit eigenem Termintyp „E2E" auf meet und einem
  Testgerät mit Abholpflicht.

## 7. Phase 0 vor dem ersten Vollstart (einmalig, mit Paul)
- Passwort in `.zhl-credentials` ablegen (`E2E_USER_EMAIL=bt150952@uni-bayreuth.de`, `E2E_USER_PW=…`).
- Erster Lauf nur 00+10+20 (`--grep-invert lifecycle`), danach 30 einmal beobachtet: bt150952 muss
  Buchrecht auf rid 72 haben (Mig 035 kopiert die Rechte-Zeilen des Videostudios; falls nein → Fehlermeldung
  „nicht buchbar" wird als Befund berichtet, nicht umgangen). Postfach prüfen: welche Mails löst eine
  Buchung/Storno aus (auch: bekommt zhlmedien@ eine native Benachrichtigung?). Ergebnis in diese Spec eintragen.

## 8. Offene Entscheidungen
- Soll der Lauf regelmäßig (z. B. wöchentlich auf paulubuntu) laufen? Dann Mail-Rauschen beim Testnutzer
  abwägen und einen festen Slot (Mo 07–08) wählen.
- Zweite Ressource für den Lifecycle (Videostudio rid 21 hat Einführungs-Gate → nur mit Zertifikat sinnvoll).

## 9. Codex-Review 2026-09-18 (docs/zhl/codex-findings-e2e-live.md) — eingearbeitet
| Befund | Umsetzung im Code |
|---|---|
| Admin-Check über `zhl-mode`-Links wirkungslos | `assertNotAdmin()` sucht auf dem Dashboard nach den bedingt gerenderten Admin-Links (`zhl-medienmanager.php`, `zhl-bundles-admin.php`, `zhl-certificates-admin.php`); Fund → Lifecycle bricht VOR jedem Schreibzugriff ab. |
| Freier `E2E_RID`-Override gefährlich | Live-Allowlist hart im Code: `LIVE_WRITE_RIDS = [72]`. Anderer Wert → Abbruch. `sid` wird vom Server ignoriert, wird nicht mehr als Sicherung geführt. |
| Preflight fehlt | Vor Submit auf `zhl-book.php?rid=72`: Seitentitel/Name enthält „Podcaststudio", Wochenraster vorhanden, KEIN `#zhl-pickup-wrap`, `#zhl-einf-wrap`, `#zhl-return-wrap`, keine `.zhl-ff-radio` (Hauspost). Fehlt etwas → Abbruch (Konfiguration hat sich geändert). |
| Doppelbuchung nach abgebrochenem POST | Vor dem Submit wird `zhl-bookings.php` nach dem EXAKTEN Titel durchsucht (muss fehlen). Nach dem Submit gilt: Referenz aus `?booked=` ODER Fund des exakten Titels in „Anstehend" — nie ein zweiter Submit. Playwright-`retries: 0`, `workers: 1`. |
| Zeitzone | `timezoneId: 'Europe/Berlin'` im Live-Projekt; Datumsvergleiche nur über die vom Server gerenderten `data-day`-Strings (YYYY-MM-DD). |
| Wochenende/Vorlauf | Zielzelle = erste vom Server als `s-free` gerenderte Zelle mit `data-b="07:00"` und `data-day ≥ heute+7`; Wochen über den „Weiter ›"-Link blättern, max. 3. Kein clientseitiges Werktag-Raten. |
| Ein Klick genügt | Genau ein Klick auf die Zelle, danach Hidden-Felder `slotDay/slotBegin/slotEnd` = Tag/07:00/08:00 prüfen. |
| Sweep „Aktuell" nicht stornierbar | Sweep bereinigt nur `data-group="upcoming"`; ein `E2E-TEST`-Titel unter „Aktuell" → Test bricht laut ab (manuelle Bereinigung durch Paul). |
| Storno-Snapshot best effort | Hart: Referenz verschwindet aus „Aktuell/Anstehend" und die 07–08-Zelle ist wieder `s-free`. Weich: Eintrag im Tab „Storniert" (fehlt er, Warnung im Report, kein Fail). |
| Prod-Spuren | Bleiben absichtlich: `reservation_series` mit status „Deleted", `zhl_audit`-Eintrag `booking.create`, Snapshot in `zhl_cancelled_booking`. Storno umgeht native Delete-Mails (direkter `ReservationRepository::Delete`). |
| Mails nicht bewiesen | Phase 0 (§7) prüft Live-Flags `reservation.notify.*` in config.php + Postfach nach dem ersten Lauf; bis dahin gilt „keine Drittmail" als Annahme aus dem Repo-Stand. |
| Trace vs. Passwort | Live-Projekt: `trace: 'off'`, `video: 'off'`; Screenshots werden explizit nach dem Login-Submit gemacht. Alte lokale Helfer werden nicht wiederverwendet. |
| Lauf 1 (18.09. 22:06): Browser-Validierung blockte den Submit — Pflicht-Checkbox „Ich besitze eine Haftpflichtversicherung" (Reservierungsattribut, Block „Angaben"). Nichts wurde angelegt. | `fillRequiredAttributes()` setzt alle `required`-Felder im Block `.zhl-attrs` (Checkbox an, Text „E2E", erste Select-Option). |
