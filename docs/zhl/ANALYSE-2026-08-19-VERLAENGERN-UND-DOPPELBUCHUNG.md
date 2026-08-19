# Analyse 2026-08-19 — „Buchung verlängern" (Feature) & „Doppelausleihe" (Bug-Meldung)

Stand: 19.08.2026 · Datenbasis: **Prod (media.zhl-ubt.de, DB `zhl_media`), read-only** ·
Codebasis: Repo `feat/zhl-entwicklung-badge` + Live-Abgleich per md5 ·
Gegengeprüft mit Codex (2 Durchläufe: Code-Hypothesen, danach Verifikation der Schlussfolgerungen).

> **Live-Drift beachten:** `Presenters/ZhlBookPresenter.php` ist live **2553 Zeilen**, im Repo 2460
> (live enthält u. a. eine Pool-TOCTOU-Härtung nach dem Save). Alle anderen für diese Analyse
> relevanten Dateien sind live und im Repo byte-gleich (md5 geprüft). Vor jeder Codeänderung an
> `ZhlBookPresenter.php`: erst Live-Stand ziehen.

---

## Fall 2 — „Jonas konnte Medien ausleihen, die Anja bereits ausgeliehen hatte"

### Befund: Es gibt keine Doppelbuchung. Der Konflikt-Check hat korrekt gearbeitet.

Belege aus der Prod-DB (read-only):

| Prüfung | Ergebnis |
|---|---|
| Überlappende Reservierungen auf derselben `resource_id`, Oktober-Fenster | **0** |
| Überlappungen gesamte Historie | nur Altlasten aus Importen 2024/25 (`DJI mic 1`, `DJI mic 7`) + Pseudo-Ressource „Zubehör einzeln buchen" (status 0) |
| Ressourcen mit `MaxConcurrentReservations > 1` | **keine** (alle = 1) |
| Anja Hager (#35), 09.10.–29.10.2026, `status_id=3` (Pending) | belegt **10 von 12** VR-Brillen: `5,6,7,8,9` (ref …688078) + `10,38,39,40,41` (ref …169547) |
| Frei im Fenster | nur **Pico 4_2 (42)** und **Pico 4_3 (43)** |
| Jonas Würdinger (#12), „Testbuchung" 10.–11.10.2026, angelegt 18.08. | reserviert wurde **res 42 = Pico 4_2** |

Die Serien-Beschreibung von Jonas' Buchung ist der Beweis für den Mechanismus:

```text
[ZHL] Abholung · Einführung möglich (Einführung in Medien) · Gerät: VR-Brille
      · Einheit automatisch zugewiesen (gleicher Geräte-Typ)
```

Dieser Suffix wird **ausschließlich** gesetzt, wenn die zugeteilte Einheit von der angeklickten
abweicht (`ZhlBookPresenter.php:476`). Jonas hat also ein von Anja belegtes Gerät angeklickt, und
der **Pool-Fallback** (SPEC-POOL-FALLBACK) hat still auf Pico 4_2 umgeschaltet.

### Die eigentliche Ursache: der Geräte-Typ „VR-Brille" ist als Austausch-Klasse zu grob

`poolResourceIds()` (`ZhlBookPresenter.php:1012 ff.`) hält zwei Einheiten für austauschbar, wenn
sie übereinstimmen in: **Geräte-Typ-Attribut (cat 4)**, Schedule, `zhl_uebergabe`-Signatur,
Einführungs-/Zertifikats-Gate, anwendbare Reservierungsattribute, `max_concurrent = 1`, buchbar,
nicht versteckt. **Modell, Hersteller oder Ressourcenname spielen keine Rolle.**

Auf Prod tragen **alle 12** Geräte denselben Wert `VR-Brille`, alle auf `schedule_id=2`, alle mit
identischer `zhl_uebergabe`-Zeile:

```text
Meta Quest 2_1/2/3 · Meta Quest Pro_1/2/3 · Meta Quest 3_1/2/3 · Pico 4_1/2/3
```

Damit gilt eine **Pico 4 als gleichwertiger Ersatz für eine Meta Quest 3** — fachlich falsch
(andere Controller, anderes Zubehör, andere Software). Zum Vergleich: bei Kameras/Mikrofonen sind
die Typ-Labels bewusst fein kuratiert („Profi-Kamera", „Einfache Allround-Kamera",
„Funkmikrofon (mit zwei Sendern)"). Bei den VR-Brillen fehlt diese Kuratierung.

### Verschärfend: der Buchungskalender zeigt Pool-Verfügbarkeit, nicht Einheiten-Verfügbarkeit

- **ZHL-Dashboard**: zeigt korrekt **pro Einheit** (`ZhlAvailabilityService.php:110/117`) — Anjas
  Geräte erscheinen dort im Oktober als belegt.
- **Kalender auf der Buchungsseite**: Monatsraster, Wochenraster, freie Slots und die Tagesliste
  prüfen alle **den Pool** (`ZhlBookPresenter.php:1323, 1353, 1459, 1567`). Solange **irgendeine**
  VR-Brille frei ist, sieht der Oktober auf der Seite eines belegten Quest-Geräts frei aus.

### Und: der Tausch ist für den Nutzer praktisch unsichtbar

| Ort | Zeigt den Tausch? |
|---|---|
| Formular vor dem Absenden | **nein** — es steht weiter das angeklickte Gerät da (`zhl-book.tpl:45/59`) |
| Erfolgsseite | nur indirekt über `MediaInfos`, und nur wenn für den Typ ein Info-Link gepflegt ist |
| ZHL-Medieninfo-Mail | **nein** — dedupliziert auf den *Typ* (`ZhlTypeInfo.php:101`) |
| Native Buchungsmail | ja (echter Ressourcenname + Description-Suffix) — nur wenn Nutzer-Benachrichtigung aktiv |
| ZHL-Buchungsdetail (Owner) | echtes Gerät ja, Suffix nein (`[ZHL]`-Description wird ausgeblendet) |

**Wirkung im Betrieb:** Der Nutzer glaubt, Gerät X gebucht zu haben; an der Theke liegt Gerät Y;
das Team sieht „Buchung auf ein Gerät, das eigentlich in der WiNBat-Kiste ist" → Meldung
„doppelt ausgeliehen". Genau dieser Effekt, nicht ein Konflikt-Bug.

### Nebenbefund (latenter echter Bug, aktuell nicht auslösbar)

`ReservationConflictIdentifier` nimmt bei Multi-Resource-Buchungen das **Maximum** von
`MaxConcurrentReservations` über *alle* Ressourcen der Serie und vergleicht damit die
Gesamt-Konfliktzahl (`:59` und `:246`).

```text
Ressource A: max 2   Ressource B: max 1   ein Konflikt auf B
Serienmaximum = 2, Konfliktmaximum = 1  →  1 < 2  →  Buchung erlaubt (falsch)
```

Auf media heute **nicht auslösbar** (alle Ressourcen = 1). Sobald ein Gerät/Raum mit
Mehrfachbelegung angelegt wird, reißt das ein echtes Loch — auch in Bundle-Buchungen.
Upstream-relevant (LibreBooking), inkl. fehlendem Testfall für heterogene Werte.

### Empfohlene Maßnahmen (Fall 2)

| # | Maßnahme | Art | Wirkung |
|---|---|---|---|
| **V1** | Geräte-Typ der VR-Brillen aufsplitten: `Meta Quest 2`, `Meta Quest Pro`, `Meta Quest 3`, `Pico 4` | **Daten** (`custom_attribute_values`, cat 4) | Pool tauscht nur noch modellgleich; Kalender zeigt realistische Verfügbarkeit. Vorher prüfen: Bundles (`ZhlBundleResolver` löst über den Typ auf!) und `zhl_type_info`/Tutorial-Verknüpfung |
| **V2** | Ersatz-Zuweisung **vor** dem Speichern anzeigen und bestätigen lassen („Dein Wunschgerät ist belegt — frei ist *Pico 4_2*. Buchen?") | Code (`ZhlBookPresenter` + `zhl-book.tpl`) | Kein stiller Tausch mehr |
| **V3** | Zugeteilte Einheit auf Erfolgsseite, in der ZHL-Mail und in Buchungsakte/Ausleihen-Liste sichtbar machen (Badge „Ersatzgerät zugewiesen") | Code | Theke und Nutzer sehen dasselbe Gerät |
| **V4** | Schalter je Gerätetyp in der Übergabe-Matrix: „Ersatzgerät automatisch zuweisen: ja/nein" | Code + Migration | Für heterogene Typen abschaltbar |
| **V5** | Fix der `MaxConcurrent`-Aggregation + Regressionstest (heterogen 1+2) | Code (Core/Upstream) | Schließt das latente Loch |
| **V6** | Alt-Überlappungen aus Importen (`DJI mic 1`, `DJI mic 7`) einmalig sichten | Daten | Reine Hygiene, kein aktiver Bug |

Zusätzlich Betriebs-Hinweis: **Anjas beide WiNBat-Buchungen stehen seit 20.07. auf „Pending"**
(genehmigungspflichtig, `requires_approval=1` auf allen VR-Geräten). Sie blockieren zwar korrekt,
sind aber nie genehmigt worden — im ZHL-UI gibt es dafür keine Warteschlange.

---

## Fall 1 — „Ich kann über die Admin-Konsole keine Buchung verändern" (Verlängern)

### Befund: Die Buchungsakte ist bewusst read-only; nativ gibt es den Weg, aber er ist versteckt

1. **ZHL-Buchungsakte** (`zhl-buchung-admin.php`) ist als Admin-**Read-only**-Sicht gebaut. Der
   einzige POST-Pfad ist „Ausleihe beenden" (`ZhlBuchungAdminPage.php:35`,
   `ZhlBuchungAdminPresenter::HandleEndLoan`). Es gibt dort **keinen** Verlängern-Pfad — das ist
   der Ort, an dem die Knöpfe fehlen.
2. **Nativ** geht es über *Verwaltung → Reservierungen* → `reservation.php?rn=…`. Live verifiziert
   (authentifizierter Read-only-Smoke als Admin):
   - normale Buchung (`status_id=1`): Titel „Reservierung **bearbeiten**", Button *Aktualisieren*
     → Datum änderbar.
   - **genehmigungspflichtige, noch nicht genehmigte Buchung** (`status_id=3`): Titel
     „Reservierung **anzeigen**", nur *Genehmigen/Ablehnen*. Datumsfelder sind dort nur Text +
     Hidden-Inputs (`view.tpl:40`). Der Editier-Weg existiert nur über den unscheinbaren
     „Update"-Link mit `&update=1` (`approve.tpl:90`, Weiche in
     `ExistingReservationPage.php:162-170`).
3. **Der konkrete Fall passt genau darauf:** Luis Bastidas (#218) hat zwei Buchungen
   19.08. 06:00 – 20.08. 20:00 UTC, **beide `status_id=3` (Pending)**:

   | Ref | Gerät | Zeitraum | Rückgabe-Zeile (`zhl_booking_handover`) |
   |---|---|---|---|
   | 6a75acfb169e8546601047 | Sony ZV1 (#27) | 19.–20.08. | `return`, confirmed, 20.08. 20:00 |
   | 6a75ad45416fe175702409 | DJI mic 1 (#45) | 19.–20.08. | `return`, confirmed, 20.08. 20:00 |

   Beide Geräte sind in den nächsten 30 Tagen **frei** → eine Verlängerung wäre konfliktfrei.

### Was eine Verlängerung außerhalb der Reservierung noch anfassen muss

Ein reines Ändern von `reservation_instances.end_date` (nativ oder per Hand) reicht **nicht**:

- **Mahnwesen/Erinnerungen** hängen an `zhl_booking_handover.scheduled_end_utc` der `return`-Zeile
  (`Jobs/zhl_overdue.php:64 ff.`), **nicht** am Reservierungsende. Ohne Nachzug bekommt Luis am
  alten Termin eine Erinnerung und danach Mahnungen.
- Der **Rückgabetermin im Terminplaner** (meet) ist ein gebuchter Slot mit `booking_id`; ein neuer
  Termin bräuchte Storno + Neubuchung über `tpRequest()`.
- **Audit-Log** (`zhl_audit`) soll die Verlängerung mitschreiben (wie `ausleihe.end_loan_now`).

### Vorschlag: „Ausleihe verlängern" in der Buchungsakte (voll integriert)

**Architektur** — der native Update-Pfad bleibt die letzte Instanz, damit die Konfliktprüfung
greift (`ResourceAvailabilityRule` ist **nicht** admin-befreit — auch ein Admin kann so keine
Doppelbelegung erzeugen):

```text
zhl-buchung-admin.php (POST action=verlaengern, CSRF, Admin-Gate)
  → ZhlBuchungAdminPresenter::HandleExtend()
      → ZhlReservationUpdateFacade  (implements IReservationUpdatePage)
           befüllt aus ReservationViewRepository::GetReservationForEditing($ref)
      → ReservationPresenterFactory::Update() → ReservationUpdatePresenter
      → ReservationHandler (volle native Validierung inkl. Konflikt)
  → bei Erfolg: zhl_booking_handover(return).scheduled_start/end_utc nachziehen
                + zhl_audit('buchung.verlaengert') + optional Mail an Ausleihende:n
```

**Kritischer Punkt (Codex-verifiziert):** `ReservationUpdatePresenter::BuildReservation()` behandelt
die Getter als **vollständigen Soll-Zustand**, nicht als Patch. Eine Facade, die (wie
`ZhlReservationFacade`) leere Werte liefert, würde beim Verlängern **stillschweigend löschen**:

| Getter | muss liefern | sonst |
|---|---|---|
| `GetResources()` | `$view->AdditionalResourceIds` | alle Zusatzgeräte fliegen aus der Buchung |
| `GetAttributes()` | bestehende Attributwerte (z. B. „Haftpflichtversicherung", bei Luis gesetzt) | Attribute weg + Pflichtfeld-Validierung schlägt fehl |
| `GetParticipants()` / `GetInvitees()` / Gäste | Bestand | Teilnehmende/Gäste werden entfernt |
| `GetAccessories()` | Bestand | Zubehör wird entfernt |
| `Has*Reminder()` / Reminder-Werte | Bestand | vorhandene Reminder werden gelöscht |
| `GetRepeat*()` | Bestand | Wiederholung wird verändert/entfernt |
| `GetTitle()` / `GetDescription()` / `GetUserId()` / `GetResourceId()` | Bestand | Titel/ZHL-Description/Eigentümer werden überschrieben |
| `GetSeriesUpdateScope()` | `SeriesUpdateScope::FullSeries` | `ThisInstance`/`FutureInstances` legen eine **neue Serie** an (Anhänge bleiben an der alten hängen) |
| `GetRetryParameters()` | fest `[]` | `SKIP_CONFLICTS` darf nie aus dem Request kommen |

**Weitere Regeln beim Update:** zusätzlich zu den Add-Regeln greifen
`ResourceMinimumNoticeRuleUpdate`, `CurrentUserIsReservationUserRule` und
`ExistingResourceAvailabilityRule` (`PreReservationFactory.php:150`). Für Admins ist die
Vorlaufzeit-Regel per `AdminExcludedRule` übersprungen — für eine laufende Ausleihe (Start liegt in
der Vergangenheit) ist das wichtig, sonst wäre Verlängern gar nicht möglich.

**Pending bleibt Pending:** Der Status wird beim Laden übernommen und unverändert zurückgeschrieben;
solange `reservation.updates.require.approval` aus ist bzw. der Admin die Regel überspringt, wird
aus der Pending-Buchung durch das Verlängern **keine** genehmigte Buchung. Genehmigen bleibt der
separate `Approve()`-Pfad.

**Guardrails für v1:**
- nur **verlängern** (neues Ende > altes Ende), Startzeitpunkt unverändert
- nur für Buchungen, die noch nicht als zurückgegeben markiert sind
- Konflikt-Fehler der nativen Validierung wörtlich anzeigen (inkl. „welche Buchung blockiert")
- Dauer-Limit (`SPEC-AUSLEIHDAUER-LIMIT`) gilt für Admins bewusst nicht (Paul-Entscheid 07-02)

### Offene Entscheidungen für die Umsetzung

1. **Rückgabetermin im Terminplaner**: v1 nur die `return`-Zeile in `zhl_booking_handover` auf das
   neue Ende setzen und im UI vermerken „Rückgabetermin bitte neu vereinbaren" — oder gleich
   Slot-Storno + Neubuchung über die meet-API?
2. **Mail an die/den Ausleihende:n** bei Verlängerung durch das Team: ja/nein?
3. **Selbstbedienung**: soll später auch der Nutzer eine Verlängerung *anfragen* können
   (analog Sonderfreigabe-Token-Kette)? Für v1 aus dem Scope.
4. Soll die Buchungsakte zusätzlich einen direkten Link „nativ bearbeiten" (`&update=1`) bekommen
   — als Notausgang für alles, was das ZHL-Formular nicht abdeckt?

---

## Quellen / Reproduktion

- Read-only-Diagnose-Skripte (4 Runden) liefen per `ssh zhl-media@… 'cd /var/www/html && php'`;
  ausschließlich `SELECT`. Keine Schreiboperation, kein Dump.
- Authentifizierter Smoke (GET) auf `reservation.php?rn=…` für beide Status-Varianten.
- Codex-Läufe: (1) Hypothesen-Suche über alle Save-Pfade, (2) Verifikation der Schlussfolgerungen
  + Getter-Matrix für den Update-Pfad. Korrekturen aus (2) sind oben eingearbeitet
  (Dashboard ≠ Pool-Sicht; `status_id=3` allein bestimmt das Template nicht, sondern
  `IsApprovable`; `approve.tpl` hat einen `&update=1`-Link).

---

## Umsetzungsstand (19.08.2026, Branch `feat/zhl-buchungsakte-aktionen`, NICHT deployt)

**Fall 1 — umgesetzt.** Die Buchungsakte hat jetzt die vollen Team-Aktionen: Genehmigen,
Verlängern, Stornieren/Ablehnen, Ausleihe beenden, plus „Erweitert bearbeiten" als Notausgang und
einen sichtbaren Status „wartet auf Genehmigung". Verlängern läuft über den nativen Update-Pfad
(`ZhlReservationUpdateFacade`), Storno über die extrahierte Pipeline `ZhlBookingCancellation`
(die auch die Owner-Seite nutzt). Entscheidungen dabei:

- **Rückgabetermin:** wandert mit (`scheduled_start/end_utc`), und noch nicht versandte Mahnungen
  werden in derselben Transaktion verworfen. Hängt an der Rückgabe ein **gebuchter
  Terminplaner-Slot**, wird NICHT verlängert, sondern zum Neuvereinbaren aufgefordert — sonst
  liefen Kalender (`zhl-calendar.php` nutzt `scheduled_end_utc` als DTEND) und Mahnwesen
  auseinander. Betroffen sind laut Prod-Daten **0 von 106** offenen Rückgaben.
- **Mails** an alle erreichbaren Beteiligten: Ausleihende:r (To), Medien-Team + handelnde:r Admin
  (CC). Die Übergabe-Hilfskraft hat im Buchungssystem keine Adresse (steckt im Terminplaner).
- **Berechtigung:** neue `ZhlBookingAuthorization` — Mutationen erfordern Application-Admin ODER
  Admin für den Eigentümer ODER Admin für ALLE Geräte der Buchung. Das schließt drei bestehende
  Lücken: die „Ausleihe beenden"-Pfade in Buchungsakte, Ausleihen-Liste und Geräteakte konnten
  bisher von JEDER Admin-Rolle für JEDE fremde Buchung ausgelöst werden.
- Nebenbefund gefixt: `Date::AddSeconds()` existiert nicht → der Filter „Diese Woche" der
  Ausleihen-Liste lief in einen Fatal Error.

**Wo genehmigt wird (Antwort auf die Rückfrage):** nativ an drei Stellen — *Verwaltung →
Reservierungen* (Spalte „Genehmigen", grüner Haken; live 19 offene Einträge), auf
`reservation.php?rn=…` und im nativen `dashboard.php` (im ZHL-Menü nirgends verlinkt). Neu und
sichtbar: direkt in der Buchungsakte.

**Fall 2 — offen.** Die Transparenz beim Ersatzgerät (V2/V3) ist noch nicht gebaut:
`Presenters/ZhlBookPresenter.php` (live 2553 Zeilen vs. Repo 2460) und `tpl/zhl-book.tpl` sind
gegenüber dem Repo **gedriftet**. Vor der Änderung muss der Live-Stand gezogen und dort gepatcht
werden ([[zhl-media-staging-server]]: „download-live → Hunk patchen → upload"). Alle für Fall 1
geänderten Dateien waren dagegen md5-gleich mit Live.

---

# Nachtrag 19.08.2026 — Live-Experimente auf Prod + zweite Codex-Runde

Anlass: Meldung, Jonas habe „explizit die Meta Quest 3" gebucht; Paul konnte selbst eine Brille
buchen, die belegt sein müsste, und bekam „Pico 4_2"; Anja meint, sie habe „alle" VR-Brillen.

## Was ich getestet habe (echte Buchungen auf Prod, danach wieder entfernt)

| Test | Eingabe | Ergebnis |
|---|---|---|
| 1 | `resourceId=40` (Meta Quest 3_3, von Anja belegt), 20.10. | gebucht — auf **Pico 4_2** |
| 2 | dasselbe, 21.10. | gebucht — auf **Pico 4_2** |
| 3 | dasselbe, 21.10. | gebucht — auf **Pico 4_3** |
| 4 | dasselbe, 21.10. | **abgelehnt**: „Im gewählten Zeitraum ist aktuell kein Gerät dieses Typs frei." |
| 5 | dasselbe, 21.10. | **abgelehnt**, gleiche Meldung |
| 6 | Bundle „VR-Lehrveranstaltung" (5× VR-Brille), 21.10. (alle 12 belegt) | **abgelehnt**: „Nicht genügend freie Einheiten vom Typ ‚VR-Brille'" |

Danach SQL-Kontrolle über alle VR-Geräte, gesamte Historie: **0 Überlappungen**. Die drei
Testbuchungen wurden über den nativen Lösch-Endpunkt wieder entfernt (Serien 1477–1479 auf
`status_id=2`, keine Handover-Reste); die Geräte sind wieder frei.

**Damit ist belegt:** Es gibt keine Doppelbuchung, und die Konfliktprüfung greift — sowohl im
Einzel- als auch im Bundle-Pfad. Was fehlt, ist Ehrlichkeit in der Anzeige.

## Der sichtbare Kern: der Kalender lügt

Auf der Buchungsseite von **Meta Quest 3_3** (`zhl-book.php?rid=40`) sind im Oktober
**31 von 31 Tagen** als `zhl-mg-cell s-free` markiert — obwohl genau dieses Gerät vom 09. bis
29.10. reserviert ist. Grund: `monthGrid()` färbt einen Tag grün, sobald **irgendeine** Einheit des
Pools frei ist (`ZhlBookPresenter.php:1594` → `poolWindowFree()` `:1153`). Für das Wochenraster
gilt dasselbe (`:1476`).

Codex hat dabei einen weiteren Anzeigefehler gefunden: **mehrere grüne Tage müssen nicht von
derselben Einheit stammen.** Einheit A kann Montag frei sein, Einheit B Dienstag — eine
durchgehend grün aussehende Auswahl kann beim Speichern trotzdem abgelehnt werden.

Und der **Bundle-Kalender** prüft nicht einmal den Pool, sondern nur ein Leitgerät
(`ZhlBundleBookPresenter.php:1406`; das Template nennt es immerhin „frei (Leitgerät)").

## Warum Anja denkt, sie habe „alle" Brillen

Das Bundle „VR-Lehrveranstaltung" enthält genau **eine Position: 5× VR-Brille**
(`zhl_bundle_item.quantity = 5`). Anja hat es **zweimal** gebucht → 10 von 12 Einheiten.
Pico 4_2 und Pico 4_3 blieben frei — genau die beiden, die Jonas, Paul und meine Tests bekommen
haben. Nirgends im Bundle-Flow steht, **welche** Einheiten zugeteilt wurden oder wie viele es
insgesamt gibt.

Dazu: beide Buchungen stehen seit dem 20.07. auf **Pending** und wurden nie genehmigt.

## Echte Restrisiken (von Codex belegt, unabhängig von diesem Vorfall)

1. **Reservierungen ohne Owner-Zeile sind für die Konfliktprüfung unsichtbar.** Die Belegungs-Query
   hat einen `INNER JOIN reservation_users` + Filter `reservation_user_level = 1`
   (`Queries.php:744`/`:1306`). Fehlt die Zeile, existiert die Buchung für die Prüfung nicht.
   **Betroffen sind aktuell 2 Instanzen:** 1518 (Videostudio, Leni Flügel, 14.07.) und 1525
   (Flipchart 1, Tom Rüther, 21.–23.07.). Diese beiden Geräte können also überbucht werden.
   Entstehungsweg u. a.: Ownerwechsel löscht die alte Zeile und fügt die neue erst danach ein
   (`ReservationRepository.php:891`), ohne Transaktion; kollidiert der Insert (PK ist
   `(instance, user)` ohne Level, `create-schema.sql:323`), bleibt die Instanz ownerlos.
2. **TOCTOU:** Prüfen und Speichern sind nicht serialisiert (`ReservationHandler.php:89`). Zwei
   wirklich gleichzeitige Requests können dieselbe Einheit belegen. Serielles Klicken testet das
   nicht.
3. **`maxConcurrentReservations` wird bei Mehrgeräte-Buchungen als Maximum über alle Geräte
   angewandt** (`ReservationConflictIdentifier.php:59`/`:246`) — heute nicht auslösbar (alle = 1).
4. **Admin-Importe** (CSV `UnsafeAdd`, ICS, Quartzy) umgehen jede Validierung.

## Korrigierter Fix-Plan (Reihenfolge zählt)

> **Wichtige Korrektur gegenüber dem ersten Bericht:** Den Geräte-Typ „VR-Brille" einfach in
> Modelle aufzusplitten, wäre **schädlich**. `ZhlBundleResolver` matcht `zhl_bundle_item.type_label`
> exakt gegen den Geräte-Typ (`ZhlBundleResolver.php:345`); nach einem Split fände das Bundle-Item
> „VR-Brille, Menge 5" **kein einziges Gerät** mehr — und jeder Modell-Pool hätte ohnehin nur 3
> Einheiten, könnte die Menge 5 also nie erfüllen. Zusätzlich ist „VR-Brille" in
> `ZhlDashboardPresenter.php:175` hart verdrahtet.

1. **Live/Repo-Abgleich** für `ZhlBookPresenter.php` (live 2553 vs. Repo 2460 Zeilen) und
   `zhl-book.tpl` — die 93 Zusatzzeilen können überall liegen.
2. **Owner-Zeilen reparieren** (nicht nur die 2 bekannten: alle Instanzen gegen
   `reservation_series.owner_id` prüfen; bei bestehender Teilnehmerzeile das Level ändern statt
   INSERT) + danach Überlappungsprüfung erneut laufen lassen.
3. **Kalender ehrlich machen:** dritter Zustand statt binär —
   *dieses Gerät frei* / *dieses Gerät belegt, gleichwertige Einheit frei* / *Pool komplett belegt*.
   Dazu eine Gesamtfenster-Prüfung, damit eine durchgehende Auswahl auch von EINER Einheit
   abgedeckt ist. Bundle-Kalender kapazitätsbasiert statt „Leitgerät".
4. **Zuteilung transparent:** vor dem Absenden die konkrete Einheit nennen und bestätigen lassen,
   beim finalen Submit erneut auflösen (die Voranzeige ist keine Reservierung), Gerätename auf
   Erfolgsseite, in der Mail und in der Buchungsakte.
5. **Pool-Modell entkoppeln,** bevor Labels migriert werden: stabile Pool-/Modell-Zuordnung
   getrennt von Anzeige-Label, Ersatz-Pool und Bundle-Beschaffung. Erst danach A3/A4
   (Modell-Typen, wählbare Bundle-Menge mit „X von Y frei").
6. Kern-Härtung: `maxConcurrent` pro Ressource statt global; Serialisierung gegen das TOCTOU-Race;
   Admin-Importe validieren oder deutlich kennzeichnen.

---

## Prod-Änderungen am 19.08.2026 (alle vom Nutzer freigegeben)

| # | Aktion | Ergebnis |
|---|---|---|
| 1 | Testbuchung „test Paul 19.8.26" (`6a85b0e6126ac105219628`, Pico 4_2, 17.10.) gelöscht | Serie 1476 → `status_id=2` |
| 2 | Anjas beide WiNBat-Buchungen genehmigt (nativer Approve-Endpunkt) | `6a5dd92c…` und `6a5dd955…` → `status_id=1` |
| 3 | Pico 4_3 (res 43) zu `6a5dd95515586671169547` hinzugefügt (nativer Update-Pfad) | Geräte jetzt 10, 38, 39, 40, 41, **43** — Anja hält 11 von 12 VR-Brillen |
| 4 | Owner-Zeilen repariert | Instanzen 1518 + 1525 bekamen `reservation_users`-Zeilen mit Level 1; Instanzen ohne Owner-Zeile jetzt **0**, keine Überlappungen |

**Pico 4_2 konnte NICHT zu Anja**: Jonas' „Testbuchung" (`6a842277058e9701680260`, 10.–11.10.) liegt
in ihrem Zeitraum. Die Konfliktprüfung hat das korrekt verhindert. Sobald diese Buchung weg ist,
kann Pico 4_2 mit demselben Skript nachgetragen werden
(`docs/zhl/…` — Skript lag im Scratchpad, Vorgehen siehe unten).

**Ursache der fehlenden Owner-Zeilen (jetzt belegt):** beide gehören den User-IDs 308/309 — genau
die Nutzer aus dem Delta-Sync vom 15.07.2026, bei dem zwei Buchungen direkt in die DB importiert
wurden. Der Import schrieb `reservation_instances`/`_series`/`_resources`, aber keine
`reservation_users`-Zeile. **Lehre für jeden künftigen Direktimport:** die Owner-Zeile
(`reservation_user_level = 1`) gehört zwingend dazu, sonst ist die Buchung für die Konfliktprüfung
unsichtbar.

Rollback-SQL für Schritt 4 (falls je nötig):

```sql
DELETE FROM reservation_users WHERE reservation_instance_id=1518 AND user_id=308 AND reservation_user_level=1;
DELETE FROM reservation_users WHERE reservation_instance_id=1525 AND user_id=309 AND reservation_user_level=1;
```

## Code-Stand (Branch `feat/zhl-buchungsakte-aktionen`, NICHT deployt)

- `9f53a6ccc` — Live-Stand von `ZhlBookPresenter.php`/`zhl-book.tpl` ins Repo geholt (Repo war 93
  Zeilen hinter Live: Admin-Bypässe, Pool-TOCTOU-Hinweis, `filterPickupSlotsByResourceFree`).
- `86e9094fb` — Kalender mit drei Zuständen + Ersatzgerät-Bestätigung + Gerätenamen auf
  Erfolgsseite und in der Mail.
- `f0775c6d2` — Buchungsakte mit Team-Aktionen (genehmigen/verlängern/stornieren) + geteilte
  Storno-Pipeline + objektbezogene Berechtigung.

Offen und bewusst nicht angefasst: Pool-Modell von den Anzeige-Labels entkoppeln (Voraussetzung für
Modell-Typen und wählbare Bundle-Menge), Bundle-Kalender kapazitätsbasiert, TOCTOU-Serialisierung,
`maxConcurrent` pro Ressource statt global, Validierung der Admin-Importe.
