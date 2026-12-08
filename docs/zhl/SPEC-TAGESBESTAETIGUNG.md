# Tagesbestätigung der Übergaben und Zertifikat aus Ausleihe

Stand 08.12.2026, Entscheide von Paul.

## Warum

Das System wusste fast nie, ob ein Gerät wirklich ausgegeben oder zurückgegeben wurde: Abholungen waren 1 von 39 als erledigt markiert, Rückgaben 9 von 124. Damit fehlte die Grundlage für ein automatisches Zertifikat.

## Ablauf

- Montag bis Freitag ab 16:00 Uhr geht je Person mit offenen Übergaben eine Mail an die Person, die den Übergabetermin hatte. Das Team-Postfach (zhlmedien@) steht in CC.
- Punkte ohne zuständige Person oder ohne hinterlegte Adresse gehen direkt an das Team-Postfach.
- Der Link führt auf `Web/zhl-bestaetigung.php`. Dort braucht es eine Anmeldung mit Admin-Rolle. Die Seite ist auch über die Knöpfe „Tagesbestätigung“ auf „Rückgaben“ und „Ausleihen“ erreichbar.
- Offene Punkte bleiben stehen und kommen am nächsten Tag wieder.

| Art | Antworten | Folge |
|---|---|---|
| Ausgabe | persönlich übergeben, vor die Tür gestellt | Abholung erledigt |
| Ausgabe | nur einen Teil mitgenommen | Abholung erledigt, Link auf „Reservierungen“ zum Herausnehmen der übrigen Geräte |
| Ausgabe | nicht abgeholt | Keine Rückgabe-Frage, zählt nicht als Erfahrung, kein Zertifikat. Link auf die Buchungsakte zum Stornieren |
| Rückgabe | zurück | Wie „Ausleihe beenden“: Rückgabe erledigt, laufende Reservierung endet jetzt. Zertifikat für Geräte mit Zertifikatstyp |
| Rückgabe | fehlt | Bleibt offen (Abschnitt „Fehlt noch“), bis jemand „zurück“ wählt |
| Einführung | gemacht, nicht nötig | Zertifikat des Geräts sofort |
| Einführung | ausgefallen | Nur vermerkt |

- Die Mail ist HTML: je Übergabe eine Karte mit den Antwortknöpfen. Ein Knopf öffnet die Seite mit dieser Antwort vorausgewählt (`?k=<Punkt>&o=<Antwort>`), gespeichert wird erst dort mit „Speichern“. Grund: Microsoft Safe Links ruft Mail-Links beim Empfang vorab auf, ein GET darf deshalb nichts ändern.

## Was als offen gilt

- **Zeitraum:** fällig nach dem Stichtag `zhl_settings.bestaetigung_ab` und bis jetzt.
- **Ausgenommen:** Räume, also Geräte mit Abholung „nicht nötig“.
- **Buchungsstatus:** „angelegt“ und „wartet auf Genehmigung“ zählen beide, weil auch ohne Genehmigung ausgegeben wird.
- **Ausgabe:** fällig zum Abholtermin, sonst zum Einführungstermin, sonst zum Beginn der Reservierung. Sie entfällt, wenn die Rückgabe schon erledigt ist.
- **Rückgabe:** fällig zum Rückgabetermin, sonst zum Ende der Reservierung. Sie entfällt in drei Fällen:
  - die Rückgabe ist auf anderem Weg erledigt (Rückgaben-Seite, Ablage-Prüfung, Checkliste, „Ausleihe beenden“);
  - die Ausgabe ist als „nicht abgeholt“ bestätigt;
  - eine Abgabe am Ablageort ist gemeldet und dort in Prüfung.
- **Einführung:** je Einführungstermin mit Gerät.

## Zertifikat

- **Erfolgreiche Ausleihe:**
  - die Reservierung ist zu Ende;
  - die Ausgabe ist nicht als „nicht abgeholt“ bestätigt;
  - die Rückgabe ist „zurück“ oder auf anderem Weg erledigt.

  Vor dem Stichtag beendete Ausleihen zählen ohne Bestätigung („bei null anfangen“).
- **Was vergeben wird:** Jedes Gerät der Buchung mit Zertifikatstyp bringt der ausleihenden Person dieses Zertifikat, unbefristet. Ein noch gültiges, befristetes Zertifikat bleibt unverändert, ein abgelaufenes wird erneuert.
- **Ausnahme Räume:** Räume bekommen nie ein Zertifikat aus einer Ausleihe. Das Videostudio-Zertifikat kommt nur aus der Einführung.
- **Einmal je Buchung:** Jede Vergabe steht in `zhl_cert_auto` und passiert je Buchung, Person und Typ nur einmal. Ein vom Team entzogenes Zertifikat kommt erst mit der nächsten erfolgreichen Ausleihe zurück.
- **Täglicher Abgleich:** Der 16-Uhr-Job vergibt auch Zertifikate für Rückgaben, die auf anderen Wegen erledigt wurden, und zieht das Buchungsrecht nach.
- **Lücke:** Nur 6 Zertifikatstypen decken 9 Geräte ab. 32 Geräte mit Einführung haben keinen Typ: alle DJI Mic, VR-Brillen, Gimbals, Rode, Blue Yeti und das Podcast-Bundle. Dort gibt es nichts zu vergeben, es greift nur die Erfahrungsregel.

## Erfahrungsregel (ZhlEinfuehrungErfahrung)

Eine frühere Ausleihe zählt jetzt auch, wenn die Buchung auf „wartet auf Genehmigung“ stand. Ausleihen, die als „nicht abgeholt“ bestätigt sind, zählen nicht.

## Empfänger

Der Terminplaner liefert keine Adressen. Deshalb steht die Adresse in `zhl_tp_member.email`.

- **Vorbelegung durch die Migration:** nur bei eindeutigem Namenstreffer auf ein @uni-bayreuth.de-Konto.
- **Pflege:** unten auf der Seite Tagesbestätigung, nur Application-Admins.

## Technik

- **Migration 041:** neue Tabellen `zhl_bestaetigung` und `zhl_cert_auto`, Spalte `zhl_tp_member.email`, Stichtag, Altbestand.
- **Altbestand:** Offene Termine vor dem Stichtag gehen auf erledigt. Die Sicherung liegt als JSON unter `/var/www/private/backups/`.
- **Fachlogik:** `lib/Application/Zhl/ZhlTagesbestaetigung.php`, nur PDO, damit Seite, Job und Migration sie teilen.
- **Job:** `Jobs/zhl_tagesbestaetigung.php`, aufgerufen über `Web/zhl-cron.php`. Der Tagesmarker wird vor dem Versand atomar gesetzt.
- **Testaufrufe:**
  - `--dry [--now=JJJJ-MM-TTTHH:MM]` schreibt und sendet nichts;
  - `--force [--to=adresse]` versendet sofort, an alle Empfänger oder nur an die Testadresse.
- **Deploy:** `deploy-bestaetigung.sh`, danach `--cron` für den paulubuntu-Timer.
