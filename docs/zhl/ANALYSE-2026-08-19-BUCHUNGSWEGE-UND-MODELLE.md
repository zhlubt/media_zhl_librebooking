# Analyse — Buchungswege, Modell-Ausdifferenzierung, verlässliche Zuteilung

Stand: 19.08.2026 · Datenbasis: Live-Stand `media.zhl-ubt.de` (PROD), Code + DB gelesen am 19.08.
Anlass: „Bundle buchen" ist für VR-Brillen die falsche Mechanik — wer drei Brillen braucht, braucht
drei **gleiche**, nicht drei beliebige.

---

## 1. Bestand — was das System heute wirklich kann

### 1.1 Der Gerätebestand

`Geräte-Typ` ist ein Ressourcen-Custom-Attribut (`custom_attributes.display_label = 'Geräte-Typ'`,
`attribute_category = 4`, auf Prod `custom_attribute_id = **10**`). Die Notiz „attr 15" in
`SPEC-BUNDLE-BOOKING.md` und im Kopf von `ZhlBundleResolver.php` ist falsch.

Alle **Buchungspfade** lösen das Attribut per **Label** auf und waren daher nie betroffen. **Zwei
Admin-Seiten taten das nicht** und waren dadurch auf Prod kaputt — siehe §6.0. Attribut 15 existiert
auf `media.zhl-ubt.de` überhaupt nicht (`SELECT 1 FROM custom_attributes WHERE
custom_attribute_id = 15` → leer).

| Geräte-Typ | Stück | Modellfamilien darin |
|---|---|---|
| **VR-Brille** | 12 | Meta Quest 2 (3), Meta Quest 3 (3), Meta Quest Pro (3), Pico 4 (3) |
| **AR-Brille** | 5 | Hololens 2 (5) |

Alle 17 liegen auf Schedule 2 („Immersive Medien (VR/AR & 360)"), alle mit
`MaxConcurrentReservations: 1`, alle mit `requires_approval = 1`, keine Einführungspflicht
(`zhl_cert_type_resource` enthält keine Brille).

`schedules.max_resources_per_reservation = 0` auf **allen** Schedules ⇒ unlimitiert. Es gibt
technisch keine Hürde, alle 12 Brillen in EINER Reservierung zu führen.

### 1.2 Die beiden Buchungswege

**A · Einzelbuchung** (`zhl-book.php` → `ZhlBookPresenter`)
- Genau EIN Gerät pro Buchung. **Es gibt kein Mengenfeld** — die Formularfelder sind
  `einsatz_titel`, `pickup_slot`, `return_slot`, `handover_mode`, `fulfillment`, … , aber keine Anzahl.
- Wer drei Brillen will, bucht dreimal: drei Reservierungen, drei Abholtermine, drei Genehmigungen.
- Modellgenau, **solange das angeklickte Gerät frei ist**. Ist es belegt, greift der Pool-Fallback
  (`poolResourceIds()`/`pickFreeUnit()`). Er startet beim gesamten Typ „VR-Brille" und **überschreitet
  dabei Modellgrenzen**, filtert danach aber weiter auf: gleicher Schedule, für den Nutzer buchbar
  und nicht verborgen, `maxConcurrent <= 1`, identische Übergabe-/Einführungsregeln, gleicher
  Zertifikats-Status und dieselben anwendbaren Pflicht-Attribute (`ZhlBookPresenter.php:1159`).
  „Der gesamte Typ" ist also zu absolut — wohl aber „modellblind". Seit dem Fix vom 19.08. wird die
  Zuteilung vorher genannt und muss bestätigt werden; die Modellgrenze kennt der Fallback nicht.

**B · Bundle** (`zhl-bundle-book.php` → `ZhlBundleBookPresenter` → `ZhlBundleResolver`)
- Positionen stehen in `zhl_bundle_item` mit `type_label` + `quantity`. Bundle 5
  („VR-Lehrveranstaltung") hat **genau eine Position: `VR-Brille`, quantity = 5, required = 1**.
- Die Menge ist **in der Datenbank festgeschrieben**. Es gibt keinen Regler im Formular
  (Felder: `bid`, `keep_ui`, `keep_item[]`, `alt_<gruppe>`, `pickup_slot`, `return_slot`,
  `einf_slot`, `handover_mode`). Der Bundle-Hinweistext „Anzahl der Brillen nach Teilnehmerzahl
  (im Assistenten wählbar)" **stimmt nicht** — diese Wahl existiert nirgends.
- Was live schon geht (und was ich im Repo nicht fand — siehe §5.6):
  - **Positionen abwählen** (`applyKeepFilter`, „B-remove"): jede Position mit `quantity > 0` und
    ohne `alt_group` lässt sich per Häkchen weglassen. **„Bundle, aber ohne Stativ" ist damit
    bereits gebaut** — für Bundle 2/3/9/10 sofort nutzbar.
  - **Alternativ-Gruppen** (`alt_group` + `alt_mode`): `choice` = „Stativ ODER Gimbal" (Radio),
    `multi` = „Stativ UND/ODER Gimbal" (Checkboxen).
  - **Kapazitätsbewusster Kalender** (`monthGridForBundle`, `bundleRequirements`,
    `allRequirementsFreeInWindow`): das Raster prüft **alle** Pflichtpositionen mit ihren Mengen,
    nicht mehr nur ein Leitgerät. Der Hinweistext im Template („Der Kalender zeigt grob die
    Verfügbarkeit des **Leitgeräts**", `zhl-bundle-book.tpl:119`, und die Legende in Zeile 113) ist
    insoweit veraltet.
    **Aber „grob" bleibt richtig**, und der Text darf nicht ersatzlos weg: das Raster bewertet
    **jeden Tag einzeln** (`ZhlBundleBookPresenter.php:1632`). Zwei grüne Tage können von
    *verschiedenen* Einheiten stammen — dass dieselben Geräte über die **ganze Spanne** frei sind,
    sagt das Raster nicht zu. Ebenso fließen die aktuelle Alternativ-Wahl und die Vorlaufzeiten
    nicht ins Monatsraster ein. Verbindlich bleibt die Prüfung beim Buchen.

### 1.3 Wie Geräte zugeteilt werden

`ZhlBundleResolver::candidateResourceIds()` sammelt alle erlaubten Ressourcen des Typs und macht
`sort($ids)` — **aufsteigende `resource_id`**, danach „die ersten `quantity` freien". Alle VR-Geräte
haben `sort_order = 0`, es gibt also keinen anderen Ordnungswillen.

Das ist der direkte Grund für Anjas Sets. Ihre beiden Buchungen (beide jetzt genehmigt, 09.–29.10.):

| Buchung | zugeteilte Geräte |
|---|---|
| `6a5dd92c6795f011688078` | Quest 2_1, Quest 2_2, Quest 2_3, **Quest Pro_1, Quest Pro_2** |
| `6a5dd95515586671169547` | Quest Pro_3, Quest 3_1, Quest 3_2, Quest 3_3, **Pico 4_1**, Pico 4_3 |

Zweimal „5× VR-Brille" gebucht ⇒ zwei **modellgemischte** Sätze aus drei bzw. vier Familien. Wer eine
Lehrveranstaltung mit einheitlicher Bedienung plant, bekommt hier ein Sortiment.

---

## 2. Die eigentliche Lücke

**Ein Attribut trägt zwei Bedeutungen.** `Geräte-Typ` ist gleichzeitig

1. **Pool-Schlüssel** — worüber Ersatz gesucht und ein Bundle-Item aufgelöst wird, und
2. **Anzeige-Kategorie** — was im Katalog, im Bundle-Editor und in den Anleitungen als Bezeichnung steht.

Solange beides dasselbe Feld ist, gilt: entweder „VR-Brille" (dann sind 12 Geräte austauschbar,
aber niemand kann ein Modell verlangen) **oder** man spaltet den Typ in „Pico 4", „Meta Quest 3" …
— dann hat jeder Pool nur noch 3 Einheiten, und Bundle 5 mit `quantity = 5` ist **nie** mehr
erfüllbar. Deshalb war mein früherer Vorschlag, den Typ zu splitten, falsch.

**Die Auflösung ist ein zweites, unabhängiges Attribut.**

---

## 3. Vorschlag — Attribut „Modell" (additiv, bricht nichts)

Ein zweites Ressourcen-Attribut `Modell` (`attribute_category = 4`), gepflegt wie „Geräte-Typ" über
die normale Ressourcen-Verwaltung:

| Ressource | Geräte-Typ (bleibt) | Modell (neu) |
|---|---|---|
| Meta Quest 3_1…3 | VR-Brille | Meta Quest 3 |
| Pico 4_1…3 | VR-Brille | Pico 4 |
| Hololens 2_1…5 | AR-Brille | Hololens 2 |

`Geräte-Typ` bleibt unverändert ⇒ Bundle-Auflösung, Katalog-Kategorien
(`ZhlDashboardPresenter::categoryMap`), Anleitungen (`zhl_type_info`), Bundle-Editor und der
Pool-Fallback laufen unverändert weiter. Die **Buchungslogik** bricht nicht: die Pflichtattribut-Regel
beim Reservieren prüft Kategorie `RESERVATION`, nicht Ressourcen-Attribute
(`CustomAttributeValidationRule.php:31`). Ein Gerät ohne `Modell` verhält sich exakt wie heute — der
Rollout kann geräteweise erfolgen.

**Unsichtbar ist das Attribut aber nicht.** Generische Teile des Systems lesen *alle*
Ressourcen-Attribute und zeigen ein neues sofort an: Ressourcenverwaltung und -filter
(`ManageResourcesPresenter.php:148`), der normale Schedule-Filter (`tpl/Schedule/schedule.tpl:358`),
die REST-Antworten (`ResourcesWebService.php:99`), die Ressourcen-Angaben in Reservierungs-Mails
(`ReservationEmailTemplateContext.php:141`) und der CSV-Im-/Export
(`ManageResourcesPresenter.php:940`). Alte CSVs bleiben kompatibel (header-basiert, optional), aber
`admin_only` und öffentliche Sichtbarkeit müssen beim Anlegen **bewusst** gesetzt werden — sonst
taucht „Modell" ungeplant in Filtern und Mails auf.

Daraus folgen drei Fähigkeiten, jede einzeln aktivierbar:

1. **Ersatz bleibt im Modell.** Der Pool-Fallback sucht zuerst innerhalb desselben `Modell`.
   Nur wenn dort nichts frei ist, wird modellfremder Ersatz **angeboten** — über den
   Bestätigungsschritt, der seit heute live ist. Die reine Reihenfolge ist eine lokale Änderung in
   `poolResourceIds()`; dazu kommen aber: fehlende Modellwerte robust behandeln, entscheiden ob auch
   *gleichmodelliger* Ersatz bestätigt werden muss (heute verlangt **jede** abweichende
   `resource_id` eine Bestätigung, `ZhlBookPresenter.php:491`), Kalender-Tooltips um
   „gleiches/fremdes Modell" erweitern (heute nur „dieses Gerät"/„gleicher Typ") und alle Nutzer von
   `poolResourceIds()` — Kalender, Slot-Filter, Commit — gegentesten.
2. **Bundle-Positionen können ein Modell verlangen.** Optionale Spalte
   `zhl_bundle_item.model_label` (NULL = wie heute, jedes Modell des Typs).
3. **Ein neuer Buchungsweg für Mengen** (§4) kann „3 gleiche" überhaupt erst ausdrücken.

---

## 4. Buchungswege ausdifferenzieren

Heute zwei Wege, die beide nicht passen: Einzelbuchung kann keine Menge, Bundle kann kein Modell
und keine wählbare Menge. Vorschlag: **drei** Wege.

### Weg 1 · Einzelgerät (unverändert)
Ein Gerät, modellgenau, Ersatz nur mit Bestätigung. Bleibt wie es ist.

### Weg 2 · Mehrere Geräte desselben Typs — **neu**
Der Fall „ich brauche drei Brillen". Ein Formular, ein Zeitraum:

- **Anzahl** (1 … Anzahl freier Einheiten im Zeitraum)
- **Modellwahl**, drei Stufen:
  - *genau dieses Modell* („3× Meta Quest 3") — schlägt fehl, wenn nicht genug frei sind, mit der
    ehrlichen Auskunft, wie viele frei wären und wann wieder;
  - *egal, aber alle gleich* — das System sucht die Familie mit genug freien Einheiten;
  - *gemischt ist ok* — heutiges Verhalten, dann aber ausdrücklich gewählt.
- Ergebnis: **EINE Reservierung** über alle Einheiten (`max_resources_per_reservation = 0` erlaubt
  das), **EIN Abholtermin, EINE Rückgabe, EINE Genehmigung**. Statt heute drei bis fünf Vorgängen.
- Vor dem Absenden werden die konkreten Geräte namentlich angezeigt.

Der **Reservierungskern ist wiederverwendbar**, der Buchungsweg selbst ist neu:
`ZhlBundleResolver` löst bereits „n freie Einheiten eines Typs" auf (`:189`),
`ZhlBundleBookPresenter` übergibt bereits Primär- plus Zusatzressourcen an die Facade (`:547`), der
native Save-Pfad hängt sie an eine Serie (`ReservationSavePresenter.php:65`), und die Genehmigung
gilt einmal für die ganze Serie, sobald **eine** Ressource genehmigungspflichtig ist
(`RequiresApprovalRule.php:20`). Weg 2 ist im Kern ein Bundle mit **einer** Position, deren Menge und
Modell der Nutzer setzt — aber ein eigener End-to-End-Weg mit eigenem Formular, eigener Validierung
und eigenen Texten. Die Fallstricke stehen in §6.10.

### Weg 3 · Bundle (bestehend, zwei Ergänzungen)
- **Menge je Position wählbar** machen, wo es Sinn ergibt — `zhl_bundle_item` bekommt
  `qty_min`/`qty_max` (NULL = feste Menge wie heute). Damit stimmt der Hinweis bei Bundle 5 endlich.
- **Modellwahl je Position**, sobald `model_label` existiert.
- Positions-Abwahl und Alternativ-Gruppen sind fertig — sie müssen nur benannt und dokumentiert werden.

---

## 5. „Ich will immer wissen und sehen, was ich kriege"

Wo der Bestand das heute nicht leistet:

| Ort | heute | nötig |
|---|---|---|
| Einzelbuchung, Kalender | seit 19.08. dreifarbig, Ersatz wird bestätigt | ✅ erledigt |
| Einzelbuchung, Erfolg + Mail | nennt das reservierte Gerät | ✅ erledigt |
| **Bundle-Formular** | „5× VR-Brille" | die 5 konkreten Geräte **vor** dem Absenden |
| **Bundle-Erfolgsseite** | nur Buchungsnummer | Geräteliste, wie bei der Einzelbuchung |
| **Bundle-Mail** | keine Geräteliste | dito |
| **„Meine Buchungen"** | „Einzelgerät" / „2 Geräte" | Gerätenamen in der Zeile |
| Buchungsakte / Detailseite | nennt „Enthaltene Geräte" | ✅ vorhanden |

Der Bundle-Fall ist der wichtigste: dort werden die meisten Geräte auf einmal vergeben, und dort
erfährt der Nutzer bis heute **gar nichts** über die konkrete Zuteilung. Anja hätte auf einen Blick
gesehen, dass ihre zweite Buchung eine Pico enthält.

---

## 6. Was nicht in der Anfrage stand, aber dazugehört

**0. Zwei Admin-Seiten waren auf Prod kaputt — behoben.** `Web/zhl-typeinfo-admin.php` und
`Web/zhl-uebergabe-admin.php` hatten `private const TYP_ATTR_ID = 15` hart verdrahtet. Auf Prod ist
die ID **10**; Attribut 15 existiert dort nicht. Wirkung, live nachgeprüft:

- **„Info-Material je Geräte-Typ"** zeigte „**0/0 mit Link**" und eine leere Tabelle. Das Team konnte
  die Anleitungs-Links (die nach der Buchung auf der Erfolgsseite und in der Bestätigungs-Mail
  erscheinen) **nicht mehr pflegen**, obwohl `zhl_type_info` 8 Einträge enthält.
- **„Persönliche Übergaben"** warf alle **56 Geräte** in eine einzige Gruppe „(ohne Geräte-Typ)" —
  die Gruppierung nach Gerätetyp war tot.

Die Auslieferung der Info-Links selbst war **nicht** betroffen: `ZhlTypeInfo` löst per Label auf
(`ZhlTypeInfo.php:190`). Behoben durch den gemeinsamen Helfer `zhl_geraete_typ_attr_id()` in
`Web/zhl-handover-lib.php` — Auflösung per Label wie im übrigen Code. **Noch nicht deployt.**
Gefunden durch den Codex-Gegenlauf zu dieser Analyse.

1. **Der Bundle-Hinweis lügt.** „Anzahl der Brillen nach Teilnehmerzahl (im Assistenten wählbar)"
   — es gibt keine solche Wahl. Entweder Text korrigieren oder (besser) die Wahl bauen (§4, Weg 3).
2. **Veralteter Kalender-Hinweis** im Bundle-Formular („zeigt grob die Verfügbarkeit des
   Leitgeräts"). Der Code prüft längst alle Pflichtpositionen. Text streichen.
3. **Hololens hat kein Bundle.** 5 AR-Brillen, aber kein Weg, sie als Satz zu buchen —
   dieselbe Gruppe, dasselbe Szenario, nur ohne Werkzeug. Weg 2 löst das ohne eigenes Bundle.
4. **Genehmigungsaufwand.** Alle 17 Brillen haben `requires_approval = 1`. Drei Einzelbuchungen =
   drei Genehmigungen für dasselbe Vorhaben. Weg 2 macht daraus eine.
5. **Ungleiche Abnutzung.** Zuteilung strikt nach kleinster `resource_id`; über die Historie
   14 bis 32 Ausleihen je Gerät (Pico 4_2: 14, Meta Quest 3_1: 32). Eine Rotation nach
   „am längsten nicht ausgeliehen" braucht eine belastbare Historien-Abfrage und muss an **zwei**
   Stellen greifen (Bundle-Resolver `candidateResourceIds` **und** Einzel-Pool `poolResourceIds`) —
   kein akutes Problem, aber Verschleiß und Akkuzyklen verteilen sich damit gleichmäßiger.
6. **Repo-Drift ist ein echtes Betriebsrisiko.** Vier Live-Dateien liefen unversioniert:
   `ZhlBundleBookPresenter.php` (448 Zeilen mehr als das Repo), `ZhlAvailabilityService.php`,
   `zhl-bundle-book.tpl`, `zhl-uebergabe-admin.php`. Ein Deploy aus dem Repo hätte den
   kapazitätsbewussten Bundle-Kalender und die Alternativ-Gruppen **zurückgedreht**. Jetzt importiert
   (Commit `b2716ccd4`) — die Regel „vor jeder Änderung md5 gegen Live" bleibt Pflicht.
7. **Keine Einführungspflicht für VR/AR.** `zhl_cert_type_resource` kennt keine Brille. Das ist
   vermutlich gewollt (Brillen sind selbsterklärend), aber es ist eine bewusste Entscheidung, die
   nirgends dokumentiert ist.
8. **Kein Zubehör-Bestand.** `accessories` und `resource_accessories` sind **leer**. Controller,
   Ladekabel, Brillenaufsätze existieren im System nicht — bei Rückgabe kann niemand prüfen, ob
   alles zurückkam, außer über die Übergabe-Checkliste (`zhl_handover_check`, 11 Einträge).
9. **AR bleibt korrekt getrennt.** Der Pool-Fallback kann eine Hololens **nicht** als Ersatz für eine
   VR-Brille zuteilen, weil „AR-Brille" ein eigener Typ ist. Das war schon richtig.

10. **Mehrgeräte-Buchungen haben nur EIN Übergabe-Gerät — und das betrifft Anja jetzt.**
    `ZhlBundleBookPresenter` wählt für Abholung und Rückgabe ein **Repräsentativgerät**
    (`:1384`), und `persistHandover()` schreibt die Pickup-/Return-Zeile nur für dessen
    `resource_id` (`:2226`). Live nachgezählt:

    | Buchung | Geräte | Handover-Zeilen | Repräsentant |
    |---|---|---|---|
    | `6a5dd92c6795f011688078` | 5 | **1** | Meta Quest 2_1 |
    | `6a5dd95515586671169547` | 6 | **1** | Meta Quest Pro_3 |

    Folgen: die Übergabe-Checkliste erfasst nur ein Gerät, und der Mahnlauf arbeitet pro
    Handover-Zeile und nennt genau deren Ressource (`Jobs/zhl_overdue.php:64`). Käme Anja zu spät
    zurück, stünde in der Mahnung **eine** Brille statt fünf bzw. sechs. Das ist kein Fehler des
    neuen Wegs 2 — es ist **heute schon so** und wird mit Weg 2 nur häufiger.

11. **`required = 1` ist im Bundle-Formular wirkungslos.** `applyKeepFilter` entfernt jede Position
    mit `quantity > 0` ohne `alt_group`, **auch wenn sie als Pflicht markiert ist**
    (`ZhlBundleBookPresenter.php:981`). Entweder ist „Pflicht" gemeint und muss durchgesetzt werden,
    oder das Flag ist irreführend und sollte anders heißen.

12. **Die Maximaldauer-Vorprüfung rechnet zu kurz.** Sie endet bei `$mainEndUtc`
    (`ZhlBundleBookPresenter.php:517`), nicht am ggf. späteren Rückgabetag. Die native Regel prüft
    korrekt über alle Geräte (`ResourceMaximumDurationRule.php:17`) — der Nutzer erfährt die
    Ablehnung also erst spät statt gleich im Formular.

---

## 7. Empfohlene Reihenfolge

| # | Schritt | Nutzen | Aufwand |
|---|---|---|---|
| 0 | **Attribut-ID-Fix deployen** (§6.0) — fertig gebaut | zwei Admin-Seiten funktionieren wieder | fertig |
| 1 | Geräteliste in Bundle-Formular, Erfolgsseite und Mail | größte Transparenzlücke, betrifft alle Bundles | klein |
| 2 | Gerätenamen in „Meine Buchungen" | Nutzer sieht ohne Klick, was er hat | klein |
| 3 | Zwei falsche Texte korrigieren (§6.1, §6.2) | Vertrauen | minimal |
| 4 | Attribut `Modell` anlegen + an 17 Brillen pflegen | Voraussetzung für alles Weitere; ändert allein noch nichts | klein |
| 5 | Pool-Fallback bevorzugt dasselbe Modell | Ersatz wird plausibel statt willkürlich | klein |
| 6 | **Weg 2: „mehrere Geräte desselben Typs"** | löst den eigentlichen Anwendungsfall | mittel |
| 7 | Bundle: Menge + Modell je Position wählbar | Bundle 5 wird ehrlich | mittel |
| 8 | Zuteilungs-Rotation statt kleinster ID | gleichmäßiger Verschleiß | klein |

Schritte 1–5 sind unabhängig voneinander und jeweils in sich abgeschlossen. Schritt 6 ist der
eigentliche Bau und setzt 4 voraus.

---

## 8. Offene Entscheidungen (brauchen Paul)

- **Weg 2 als eigene Seite** (`zhl-mehrfach-book.php`) oder als **Mengenfeld in der
  Einzelbuchung**? Eigene Seite ist sauberer und lässt die bewährte Einzelbuchung unangetastet;
  ein Mengenfeld ist für Nutzer der kürzere Weg, macht aber `ZhlBookPresenter` (2553 Zeilen) noch
  größer.
- **Was heißt „alle Brillen"?** Soll es eine ausdrückliche Option „alle freien Einheiten dieses
  Typs" geben, oder reicht die Anzahl mit Maximalwert?
- **Modell-Namen**: „Meta Quest 3" / „Pico 4" / „Hololens 2" — oder feiner (Speichergrößen,
  Zubehörstände)?
- **Bundle 5 behalten?** Wenn Weg 2 existiert, ist „VR-Lehrveranstaltung" als Bundle mit einer
  einzigen Position überflüssig — es könnte auf Weg 2 zeigen statt eigenständig zu existieren.
- **Übergabe bei Mehrgeräte-Buchungen** (§6.10): eine Handover-Zeile **je Gerät** (ehrlich, aber
  fünf Checklisten) oder eine Zeile für die **ganze Buchung** mit Geräteliste (eine Checkliste, aber
  Umbau von `zhl_booking_handover`)? Solange nichts passiert, nennen Mahnungen nur ein Gerät.

---

## 9. Prüfung

Dieses Dokument wurde von Codex gegen den Code gegengelesen (Lauf vom 19.08.). Sechs Behauptungen
waren zu absolut oder falsch und sind korrigiert: Label-Auflösung (§1.1/§6.0), Kalender-Aussagekraft
(§1.2), Reichweite des Pool-Fallbacks (§1.2), „Modell-Attribut ist unsichtbar" und
„Modellpräferenz ist ein Zweizeiler" (§3), Rotationsaufwand (§6.5) und „Weg 2 ist kein Neubau" (§4).
Drei Befunde kamen durch die Prüfung hinzu (§6.10–§6.12) und wurden anschließend an Live-Daten
bestätigt. Nicht aus dem Repo prüfbare Angaben (Attribut-ID 10, `sort_order`, Bundle-Inhalte,
`max_resources_per_reservation`, Nutzungszahlen) stammen aus direkten Read-only-Abfragen auf Prod.

---

## 10. Umsetzung (19.08.2026, alles auf Prod)

Reihenfolge wie in §7, nach einem zweiten Codex-Gegenlauf vor Baubeginn und einem dritten danach.

| Schritt | Ergebnis | Nachweis auf Prod |
|---|---|---|
| S0 Attribut-ID-Fix | „Info-Material je Geräte-Typ" **0/18 → 8/18**; „Persönliche Übergaben" gruppiert wieder nach 10 Typen statt einem Sammeltopf | Seiten geladen, Zähler gelesen |
| S1 Geräte sichtbar | Bundle-Formular zeigt die voraussichtlich zugeteilten Einheiten (AJAX, gleiche Auflösung wie beim Buchen); Erfolgsseite und Begleitmail benennen sie | AJAX gibt für 24.–26.11. `Meta Quest 2_1/2_2/2_3, Quest Pro_1/Pro_2` |
| S2 „Meine Buchungen" | Gerätenamen statt „Einzelgerät"/„2 Geräte", auch für Stornos; N+1 in `loadPickupTimes` beseitigt | Übersicht zeigt „DJI mic 1, All-in-One Video Kit …" |
| S3 Texte | „Leitgerät"-Legende und -Hinweis ersetzt (der Kalender prüft längst alle Pflichtpositionen) | keine „Leitgerät"-Stelle mehr im Template |
| S4 Attribut `Modell` | Migration 022, **59 von 59** Geräten gepflegt, keine Lücke; „VR-Brille" zerfällt in Quest 2 / Quest 3 / Quest Pro / Pico 4 (je 3) | Kontrollabfrage; zweiter Lauf idempotent (1 Attribut, 59 Werte, 0 Doppel) |
| S5 Ersatz im Modell | `poolResourceIds` sortiert Modellgleiche vor Modellfremde; Kalender bekommt einen **vierten** Zustand | Quest 3_3 im Oktober: 25 frei, **4** „anderes Exemplar", **23** „nur anderes Modell", 2 belegt |
| S6 Übergabe/Rückgabe | Protokoll je Gerät, Geräte-QR findet auch Nicht-Repräsentativgeräte, Selbst-Rückgabe je Gerät, Mahnung nennt alle | Checkliste zu Anjas Buchung zeigt **6** Geräteblöcke |
| S7 Kalender | Team-Feed: Dauer + geplante Rückgabe + Rückgabe-Art im Abhol-Eintrag. Terminplaner-Notiz (= Kalender des Ausleihenden) trägt dieselben Angaben | Feed-Eintrag: „Ausleihdauer: 21 Tage", „Geplante Rückgabe: 29.10.2026 22:00 Uhr (terminiert)" |
| S8 Weg 2 | Eigene Seite `zhl-mehrfach-book.php`: Typ, Anzahl, Modellwahl in drei Stufen → **eine** Reservierung, ein Abholtermin, eine Genehmigung | Testbuchung 2× Meta Quest 2 angelegt und wieder entfernt (Serie 1480) |

### Wie Weg 2 gebaut ist

`ZhlMehrfachBookPresenter` **erbt** von `ZhlBundleBookPresenter` und ersetzt nur die Herkunft der
Positionen: statt aus `zhl_bundle` werden sie aus der Eingabe synthetisiert. Kalender, Abholung,
Einführung, Rückgabe, Dauerlimits und die native Validierung kommen unverändert aus dem Elternpfad —
kein Duplikat der 2500 Zeilen. Dafür wurde `loadBundle()` `protected` und das Bundle-Template an
zehn Stellen parametrisiert, jeweils **mit Default**, sodass der Bundle-Weg unverändert bleibt.

Modellwahl: *genau dieses Modell* (schlägt fehl statt auszuweichen) · *egal, aber alle gleich* ·
*gemischt ok*. Die Familienwahl für „alle gleich" liegt im Resolver, weil nur der die Verfügbarkeit
kennt.

### Was der Codex-Gegenlauf danach fand (behoben)

- **Blocker:** „alle gleich" fiel still auf gemischte Modelle zurück, sobald keine einzelne Familie
  die Menge liefern konnte — bei 4× VR-Brille also genau der Mix, den die Option ausschließt.
  Jetzt: Ablehnung mit Begründung. Geprüft: 4× „alle gleich" → abgelehnt, 3× → drei Quest 2,
  4× „gemischt ok" → gemischter Satz.
- Übergabe-Protokoll: `ref`/`token` werden auf die gefundene Zeile normalisiert; Selbst-Rückgaben
  zeigen je Gerät auf ihr eigenes Protokoll; Doppel-Submit-Schutz; Audit-Aggregat war bei
  „alles einwandfrei" leer.
- Migration 022 löscht beim zweiten Lauf nur noch die hier gepflegten Ressourcen.

### Eigener Fehler, gefunden und behoben

`MySqlCommandAdapter` ersetzt Parameter per `str_replace` — nummerierte Namen (`@r0…@rN`) sind ab
elf Werten kaputt, weil `@r1` auch in `@r10` trifft. Das riss den Buchungskalender in einen 500er
und ließ zwei weitere Stellen still ausfallen. Alle vier Batch-Abfragen nutzen jetzt **einen**
Array-Parameter; der Adapter baut die escapte `IN`-Liste selbst.

### Weiterhin offen

- **Bundle 6 „Podcast aufnehmen" hat keinen Yeti-Rückfall.** Migration 021 lief wegen derselben
  ID-15-Falle als No-op; `alt_mode='auto'` existiert in der ganzen Datenbank nicht. Ist das Shure
  belegt, ist das Bundle unbuchbar, obwohl das Yeti frei wäre. Datenkorrektur, wartet auf Freigabe.
- Menge und Modell **je Bundle-Position** wählbar machen (§4, Weg 3) — der Hinweis bei Bundle 5
  („im Assistenten wählbar") bleibt bis dahin unwahr.
- Zuteilungs-Rotation statt kleinster ID (§6.5).
- Zwei Geräte heißen beide „DJI mic 6" (res 59 und 60) — vermutlich ein Tippfehler im Bestand.

---

## 11. Zweite Runde (20.08.2026) — Entscheidungen umgesetzt

| Entscheid | Umsetzung |
|---|---|
| Weg 2 als eigene Seite | war bereits so gebaut (`zhl-mehrfach-book.php`) |
| „alle Brillen" = Anzahl mit Maximalwert | Maximum ist der **buchbare** Bestand des gewählten Typs (12 VR-Brillen, 9 Funkmikrofone …). Keine eigene „alle"-Option. |
| Modellnamen ohne weitere Details | unverändert übernommen |
| Bundle 5 auflösen, auf Weg 2 umleiten | `active = 0` (Migration 024). Umleitung als **generelle Regel**: ein Bundle mit genau einer buchbaren Position und Menge ≥ 2 ohne Modellfilter/Mengenbereich zeigt auf Weg 2. Alte Links landen damit nicht im Leeren. |
| Übergabe: eine Zeile je Buchung mit Geräteliste | Migration 023 (siehe unten) |

### Der Übergabe-Umbau im Detail

Der Bestand war **uneinheitlich**: der Buchungs-Flow schrieb eine Zeile je Buchung mit einem
willkürlichen Repräsentativgerät, der Legacy-Backfill eine Zeile **je Gerät** (eine Buchung hatte
zehn Rückgabe-Zeilen). Migration 023 hat konsolidiert:

- 27 überzählige Zeilen entfernt, 2 Selbst-Rückgaben umgehängt,
- alle 101 `pickup`/`return`-Zeilen auf `resource_id = NULL` = „gilt für die ganze Reservierung"
  (so war die Spalte in Migration 002 gemeint),
- `einf` bleibt **absichtlich** gerätebezogen — eine Einführung gilt einem Gerät bzw. dessen
  Zertifikatstyp, nicht der Buchung.

**Kein Informationsverlust:** vor dem Löschen gegen das Backup Zeile für Zeile geprüft — alle 27
Zeilen waren in Status, Zeiten, Terminplaner-ID und Zuständigen identisch mit ihrem Überlebenden.
Die Migration hat inzwischen eine Vorprüfung, die abbricht, falls das anderswo nicht gilt.

**Verwaiste Tokens:** 27 Einträge in `zhl_handover_token` zeigen auf gelöschte Zeilen. Die
Checkliste findet den Vorgang jetzt über `zhl_handover_token.reference_number` wieder — alte
QR-Codes funktionieren. Und sie meldet keinen Erfolg mehr ohne Vorgang; vorher konnte ein toter
Token ein zuordnungsloses Protokoll speichern und „gespeichert" anzeigen.

`legacy_return_handover_backfill.php` ist **gesperrt**: seine `NOT EXISTS`-Prüfung auf
`(reference_number, resource_id, type)` greift bei NULL nie — ein erneuter Lauf hätte wieder eine
Zeile je Gerät angelegt.

### Weitere Punkte der Liste

- **Bundle 6 „Podcast aufnehmen"** hat den Yeti-Rückfall bekommen, den Migration 021 nie
  eingerichtet hat. Geprüft: im Zeitraum einer bestehenden Shure-Buchung löst das Bundle jetzt auf
  das Blue Yeti auf, statt unbuchbar zu sein.
- **Modell und Menge je Bundle-Position** (Migration 025): `model_label`, `qty_min`, `qty_max`.
  „3× Funkmikrofon" konnte bisher ein Rode Go Mic 2 zwischen zwei DJI Mics setzen. Im Bundle-Editor
  pflegbar und sichtbar; NULL = feste Menge, jedes Modell des Typs — also unverändert.
- **Rotation** statt kleinster `resource_id`: „am längsten nicht ausgeliehen zuerst", in Resolver
  und Einzel-Pool. Gezählt werden nur **abgeschlossene** Ausleihen — sonst wirkte eine Buchung in
  sechs Monaten wie eine gerade erfolgte Nutzung.
- **„DJI mic 6" ist kein Tippfehler.** Das Gerät von 2024 (res 59) ist seit Oktober 2025
  ausgeblendet, das Nachfolgegerät (res 60) trägt denselben Namen. Meine frühere Vermutung war
  falsch. Aufgefallen ist dabei, dass ausgeblendete Altgeräte das Mengen-Maximum verfälscht hätten —
  gezählt werden jetzt nur buchbare Einheiten.

### Prüfung

Drei Codex-Läufe: vor dem Bau, nach dem Bau, zum Abschluss. Der zweite fand einen **Blocker**
(„alle gleich" fiel still auf gemischte Modelle zurück), der dritte keinen mehr. Alle „Sollte"-Funde
sind behoben: Mengen-Klemmung ohne Request-Wert, Umleitung bei Modellfilter/Mengenbereich,
Rotations-Zeitfenster, N+1 im Bundle-Editor, fehlende Schlüssel im synthetischen Bundle, halber
Mengenbereich im Editor.

### Aufgeräumt

- `zhl_self_return` id=3 (Juni-Test „alles kaputt (test!)") zeigte auf `handover_id` 76, das es auch
  vor der Migration nicht gab — Altlast, keine Folge der Umbauten. Am 20.08. auf Freigabe gelöscht,
  samt zugehörigem Nachweisfoto. Zeile und Foto liegen unter
  `/var/www/private/backups/2026-08-20-altlast-selfreturn/` (inkl. `rollback.sql`).
  Nachkontrolle: verwaiste Selbst-Rückgaben 0, Foto-Ablage ohne DB-Eintrag 0.

### Offen

- Nichts aus dieser Arbeit. Die weiteren Punkte stehen in §6 der Analyse (TOCTOU-Restfenster,
  `maxConcurrent` pro Ressource, Validierung von Admin-Importen).
