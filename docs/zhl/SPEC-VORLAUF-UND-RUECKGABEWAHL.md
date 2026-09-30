# SPEC-VORLAUF-UND-RUECKGABEWAHL — Vorlauf-Toleranz + Rückgabe-Wahl

Status: **live auf media seit 2026-09-30**. Auslöser: Nutzer-Fehlerbericht vom 30.09.2026 — eine
Buchung des Smartphone-Video-Kits scheiterte mit „Diese Reservierung benötigt eine Vorankündigung.
Der früheste zu reservierende Zeitpunkt ist 07.10.2026 16:02:22", egal ob die Abholung auf den 05.10.
oder den 07.10. gelegt wurde. Zugleich fehlte die Rückgabe-Abfrage komplett.

## Teil A — Vorlauf-Toleranz

### Befund
Die Reservierung wird beim Buchen auf den **Abholtag vorgezogen** (`ZhlBookPresenter`, Abschnitt
„Reservierungsbeginn = ABHOLTAG") — ab der Übergabe ist das Gerät physisch weg. Die native
`ResourceMinimumNoticeRuleAdd` prüft `resources.min_notice_time_add` gegen genau diesen vorgezogenen
Start, **auf die Minute**. Eine Tagesbuchung startet aber am Tagesanfang (00:00), während die Frist
mitten am Tag endet. Bei 7 Tagen Frist fiel die Abholung am siebten Tag morgens deshalb zwingend
durch — rechnerisch um die Stunden zwischen Mitternacht und der Uhrzeit des Buchungsversuchs.

Zusätzlich bot der Abhol-Picker Termine ab übermorgen an. Keiner davon konnte je durchgehen.

### Entscheidung (Nutzer 2026-09-30)
- Die Frist wird um eine **Toleranz von 24 h** entspannt: „Wir können nicht binnen 24 Stunden
  reagieren, in sechs Tagen aber sehr wohl."
- Quelle der Toleranz: global `zhl_settings['vorlauf_toleranz_h']` (Default 24, Migration 037),
  je Gerät überschreibbar durch `zhl_uebergabe.vorlauf_toleranz_h`, **wenn > 0**. `0` heißt
  „globalen Default nehmen". Die Spalte existierte seit Migration 009 und war bis dahin toter Code.
- Die 11 Bestandswerte von 48 h wurden vor dem Deploy auf 0 gesetzt, damit die Toleranz überall
  einheitlich 24 h ist (Rollback-SQL liegt lokal unter `docs/zhl/backups/zhl_uebergabe_toleranz_rollback_20260930.sql`; der Ordner ist gitignored).

### Umsetzung
- `lib/Application/Zhl/ZhlVorlauf.php` — Toleranzquelle + `EffektiverVorlauf()`, Request-Cache.
- `lib/Application/Zhl/ZhlResourceMinimumNoticeRuleAdd.php` — Unterklasse der nativen Regel,
  überschreibt `GetMinimumNotice()` und `EnforceMinimumNotice()`. Registriert in
  `PreReservationFactory::CreateAddService()` (eine Zeile; die native Klasse bleibt unangetastet,
  damit ein Upstream-Merge sie nicht neu verhandeln muss).
- `ZhlBookPresenter::lookupMinNotice()` liefert die bereits entspannte Frist → Kalender, Wochen-
  Raster und Validierung ziehen dieselbe Grenze.
- `ZhlBookPresenter::earliestBookableYmd()` — **tagesgenau**: fällt die Frist mitten in einen Tag,
  ist dieser Tag noch nicht buchbar, der früheste rückt einen weiter. Genutzt von `bindForm`
  (Klammerung von `beginDate`) und `monthGrid`. `ZhlAvailabilityService` macht dasselbe fürs
  Dashboard-Raster (Mitternachts-Regel, ohne Layout-Abfrage — konservativ).

### Abhol-/Einführungstermine im Fenster
- **Untergrenze** (`terminFloorYmd` → `slotVorFrist`): Kein Termin vor dem frühesten buchbaren Tag.
  Solche Slots würden beim Speichern zwingend am MinNotice-Fehler scheitern. Gilt auch für
  Einführungstermine, weil im „Zusammen"-Modus der Einführungs-Slot ZUGLEICH die Übergabe ist und
  den Reservierungsbeginn mitzieht.
- **Obergrenze** (`terminCeilingUtc`): Im Slotmodus wie bisher der echte Ausleihstart. Im
  **Tagesmodus** das Ende des Starttags statt des 09:00-Proxys — sonst blieb am frühesten buchbaren
  Tag kein einziger Slot übrig (die ZHL-Übergabezeiten liegen nachmittags) und die Seite war für
  genau diesen Tag eine Sackgasse.
- Angewandt an allen fünf Stellen: `AjaxSlots`, `bindForm` (Einführung + Abholung), `HandlePost`
  (Einführung + Abholung). Die Auflösung beim Absenden nutzt dieselben Grenzen, damit ein veralteter
  oder manipulierter `slot_id` eine klare Meldung bekommt statt des rohen Vorlauf-Fehlers.

### Wirkung (Stand 30.09.2026)
| Geräte | Frist | effektiv |
|---|---|---|
| 25 Geräte mit 7 Tagen (Smartphone-Kits, DJI mics, Objektive, Gimbals, Stativ, Rode, Sony ZV1, …) | 7 Tage | **6 Tage** |
| Videoschnitt-PCs 1–4 | 5 Tage | **4 Tage** |
| Zubehör einzeln buchen | 3 Tage | **2 Tage** |

Geräte ohne gesetzte Frist (Hololens, Quest, Pico, Flipcharts, Metaplanwände, Studios, Insta360)
bleiben unberührt. Admins umgehen die Frist weiterhin komplett (`AdminExcludedRule`).

## Teil B — Rückgabe-Wahl: Termin ODER Ablage

### Befund
Der Rückgabe-Picker hing an `zhl_uebergabe.rueckgabe = 'abgeben_persoenlich'` — live trug das genau
**ein** Gerät (Blackmagic Pocket Cam). Alle anderen 59 Geräte standen auf `abgeben` und bekamen beim
Buchen gar keine Rückgabe-Abfrage; die Ablage lief ausschließlich über den QR-Weg vor Ort, ohne dass
das Team vorher wusste, wann und wo etwas zurückkommt.

### Entscheidung (Nutzer 2026-09-30)
Beim Buchen wählt der Ausleihende **einen von zwei Wegen**:
1. **Persönlich übergeben** — Terminplaner-Slot wie bisher (`return_mode = 'termin'`).
2. **Selbst ablegen** — Ort aus den für das Gerät freigegebenen Ablageorten **plus selbst gewähltem
   Datum und Uhrzeit** (`return_mode = 'ablage'`).

Stehen beide Wege offen, ist keiner vorbelegt — die Wahl ist der erste Schritt.

### Datenmodell (Migration 038)
- `zhl_uebergabe_ablageort (resource_id, location_id)` — welche Ablageorte je Gerät erlaubt sind.
  **Keine Zeile = keine Ablage**, dann bleibt nur der persönliche Termin.
- `zhl_booking_handover.return_mode` (`termin|ablage`) und `.return_location_id`.

Seed: beide Orte für alle Geräte, **nur Videostudio** für die großen (Blackmagic Pocket Cam, Stativ
Manfrotto, DJI RS3/Ronin Gimbals, Insta360 Pro 2, Podcast-Bundle, Sigma/Tokina-Objektive,
Videoschnitt-PCs). VR-Brillen, Moderationsmaterial und die kleinen teuren Kameras dürfen bewusst in
beide Orte (Nutzer-Entscheidung 30.09.).

### Regeln
- `returnStepApplies()`: Rückgabe-Angabe für jedes Gerät außer `rueckgabe = 'nicht_noetig'` — **und**
  außer `abholung = 'nicht_noetig'`. Videostudio und Podcaststudio sind Räume, keine Geräte; ohne
  diese Klammer verlangte eine Raumbuchung plötzlich eine Rückgabe-Angabe.
- `ablageErlaubt()`: alles außer `rueckgabe = 'abgeben_persoenlich'`.
- Die Ablage darf **nicht vor dem `returnFloorUtc`** liegen (Endtag-Anfang bzw. Ausleihstart-Anker,
  wie beim Termin-Weg). Serverseitig geprüft, nicht nur per `min`-Attribut.
- Der Ablage-Zeitpunkt verlängert die Reservierung genauso wie ein Rückgabetermin — bis dahin bleibt
  das Gerät gebucht. Auch die Puffer-Grenze aus SPEC-AUSLEIHDAUER-LIMIT greift unverändert, weil
  beide Wege in derselben `$returnPlan`-Form landen.
- Die Ablage bucht **keinen** Terminplaner-Slot; nur der Termin-Weg ruft `book_slot.php`.
- Pflicht, aber ohne Sackgasse: Gibt es weder einen Ablageort noch einen freien Termin, bleibt es
  beim Altverhalten (Rückgabe-Zeile am Ausleihende), statt die Buchung zu blockieren.

### QR-Selbstrückgabe
`zhl_return_open_items_for_user($userId, $locationId)` prüft jetzt mit, ob das Gerät an **diesem**
Ort abgelegt werden darf. Nicht zugelassene Geräte erscheinen deaktiviert mit dem Hinweis, wohin sie
gehören; die Sperre gilt **auch im POST-Pfad**, damit ein manipuliertes Formular ein großes Gerät
nicht doch im Cateringwagen ablegt. Geräte ganz ohne Zuordnung gelten als überall erlaubt — so
bleibt die Seite funktionsfähig, falls der Seed noch nicht gelaufen ist.

### Admin
`Web/zhl-uebergabe-admin.php` bekommt die Spalte **„Selbst ablegen"**: je Gerät eine Checkbox pro
aktivem Ablageort. Speichern ersetzt die Zuordnungen (erst löschen, dann die angehakten schreiben).

## Teil C — Bundle-Buchung (nachgezogen 2026-09-30)

`ZhlBundleBookPresenter` ist eine bewusste Kopie des Einzel-Flows und hatte **gar keine**
Vorlauf-Behandlung: Der Kalender begann bei „heute", die Abhol-Slots kannten weder Unter- noch
Obergrenze, und der native Save lehnte danach ab. Eine Rückgabe-Abfrage gab es nur, wenn ein Gerät
`abgeben_persoenlich` trug.

### Frist
- `bundleNoticeSeconds()` = **strengste** effektive Frist aller Kandidaten-Geräte (Maximum): ein
  Bundle ist erst buchbar, wenn ALLE seine Geräte die Frist erfüllen.
- `bundleEarliestYmd()` rechnet tagesgenau wie `ZhlBookPresenter::earliestBookableYmd()`.
- `monthGridForBundle()` markiert alles davor als `past`; das Formular nennt die Frist („Vorlauf
  6 Tage — frühester Aufnahme-Beginn: 07.10.2026. Es zählt das Gerät mit der längsten Frist im
  Bundle.").
- Der POST prüft in Schritt 2b gegen die **tatsächlich zugeteilten** Einheiten und gibt eine eigene
  Meldung statt des rohen MinNotice-Fehlers.
- `slotCutoffUtc()` → `terminCeilingUtc()`: Bundles sind immer Tagesbuchungen, also das ENDE des
  Starttags statt der 09:00-Schranke. Untergrenze über `slotVorFrist()` in beiden Fetchern.

### Rückgabe-Wahl
`bundleReturnConfig()` bildet das Bundle als Ganzes ab:
- Rückgabe-Angabe nötig, sobald **irgendein** Gerät sie braucht (nicht mehr nur bei Pflicht-Übergabe).
- Selbst-Ablage nur, wenn **kein** Gerät eine persönliche Übergabe verlangt.
- Ablageorte = **Schnittmenge** der erlaubten Orte aller rückgabepflichtigen Geräte.

Gemessen an den vier aktiven Sets:

| Set | Wege | Ablageorte | Grund |
|---|---|---|---|
| 1 Video-Blog | Termin + Ablage | Cateringwagen, Videostudio | alle Geräte erlauben beides |
| 2 Vorlesung aufzeichnen | Termin + Ablage | nur Videostudio | Stativ Manfrotto ist Videostudio-only |
| 3 Imagefilm | nur Termin | — | Blackmagic Pocket Cam = persönliche Rückgabe |
| 4 Profi-Film | nur Termin | — | dito |

Die Anzeige rechnet über die **Kandidaten** je Typ, der POST über die **zugeteilten** Einheiten. Die
Schnittmenge über mehr Geräte ist die kleinere — die Anzeige kann also nichts versprechen, was der
POST ablehnt. Nach der Pool-Neuauflösung (Schritt 6b) kann eine andere Einheit nachrutschen und die
Schnittmenge verengen; deshalb wird der gewählte Ablageort dort **erneut** geprüft statt
stillschweigend weiterzubuchen.

Die Rückgabe wird im Bundle komplett per JavaScript gerendert (`renderReturn`), also liegt die
Zwei-Wege-Oberfläche dort. Die Wahl und die Ablage-Eingaben überleben ein Re-Render über
`data-sel-returnmode` / `-returnloc` / `-returndate` / `-returntime` auf dem Slot-Container.
`needReturn` kommt jetzt aus dem VM statt aus dem statischen `data-return-mandatory`, weil die
Termin-Pflicht am gewählten Weg hängt.

## Offene Punkte
- **Blackmagic Pocket Cam** bleibt bewusst auf `abgeben_persoenlich` (Paul-Entscheid 2026-09-30:
  „gut als persönliche Rückgabe, wir müssen die Inhalte davon überprüfen") — die Sets 3 und 4 haben
  deshalb nur den Termin-Weg.
- Buchungs-Detailseite und Bestätigungsmails zeigen den gewählten Rückgabeweg noch nicht
  ausdrücklich an (die Zeit steht drin, Modus und Ort nur in der Datenbank).
