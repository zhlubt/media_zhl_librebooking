# ZHL E2E-Tests (Playwright)

Zwei Projekte in einer Config:

| Projekt | Ziel | Specs | Start |
|---|---|---|---|
| `live` | **media.zhl-ubt.de (PROD)** als regulärer Nutzer | `tests/live/*.spec.js` | `./run-live.sh` |
| `local` | lokale `php -S`-Instanz (historisch, siehe `docs/zhl/LOCAL-DEV.md`) | `tests/*.spec.js` | `npm test` |

## Live-Lauf (Ausprobier-System)
Plan, Regeln und Codex-Review: `docs/zhl/SPEC-E2E-LIVE.md`.

```bash
cd tests-e2e
./run-live.sh            # alles: öffentlich, Login/Logout, Klick-Tour, Buchen + Stornieren
./run-live.sh --tour     # nur lesend (keine Buchung)
./run-live.sh --report   # danach HTML-Report öffnen (Screenshots je Schritt)
npm run report           # Report später öffnen
```

Zugangsdaten des Testnutzers: `E2E_USER_EMAIL=` / `E2E_USER_PW=` in `librebooking/.zhl-credentials`
(gitignored) oder als Umgebungsvariablen. Der Nutzer darf **kein Admin** sein (der Lifecycle bricht sonst ab).

Was der Lifecycle auf Prod tut: eine Stunde (07–08 Uhr, nächster freier Werktag ≥ heute+7) im
**Podcaststudio (rid 72)** buchen, Titel `E2E-TEST <Zeitstempel>`, und im selben Lauf wieder stornieren.
Nur diese Ressource ist für Schreibzugriffe freigegeben (Allowlist im Code). Bleibende Spuren: Storno-Eintrag
im Tab „Storniert" des Testnutzers, Audit-Log, Buchungs-Mail an den Testnutzer.

| Spec | Prüft |
|---|---|
| `live/00-public.spec.js` | Katalog + Login-Seite laden; Nutzerseiten ohne Session landen auf dem Login |
| `live/10-auth.spec.js` | Login → Dashboard; falsches Passwort abgelehnt; Abmelden beendet Session |
| `live/20-tour.spec.js` | Dashboard/Suche, jedes Set im Assistenten, Buchungen-Tabs, Konto, Buchungsformulare (ohne Absenden); keine Browser-Fehler |
| `live/30-booking-lifecycle.spec.js` | Sweep alter `E2E-TEST`-Buchungen → Preflight → Buchen → sichtbar → Stornieren → weg + Zelle frei |

## Lokal (historisch)
Voraussetzungen und Seed-User: `docs/zhl/LOCAL-DEV.md`, `docs/zhl/seed-test-users.sh`
(Logins in `docs/zhl/CREDENTIALS-LOCAL.md`). Andere Basis-URL: `ZHL_BASE_URL=http://host/Web/ npm test`.
Hinweis: die lokalen Specs stammen von Juni 2026 (vor dem ZHL-UI-Takeover) und sind nicht gepflegt.
