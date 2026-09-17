# Plan: Podcaststudio auf media.zhl-ubt.de + Zugangshinweis (Tresor-Code) nur per Mail

Stand 2026-09-17. Freigabe durch Paul liegt vor (Umsetzung live auf media = PROD).

## Ziele

1. Neue buchbare Ressource **„ZHL Podcaststudio"**: keine Einführung, keine Abholung,
   Buchung **Mo–Fr in Stunden-Slots** (wie Videostudio: Wochen-Raster).
2. Neues Feld **`zhl_type_info.mail_hint`**: vertraulicher Zugangshinweis je Geräte-Typ,
   erscheint **ausschließlich** in der Bestätigungs-Begleitmail (ZhlMediaInfoEmail).
   für Podcaststudio und Videostudio (Codes stehen bewusst NICHT im Repo, nur in der DB).
3. Tutorial `podcaststudio` mit der Ressource verknüpfen (Deeplink + Mail-Link).

## Ist-Fakten (read-only erhoben, live)

- Vorlage Videostudio: `resources` rid 21, schedule 8 („Videostudio", weekdaystart=1,
  daysvisible=7, default_layout=3, layout 20), `resource_type_id`=1 („Raum"),
  autoassign=1, requires_approval=0, allow_display=1, alle notice/duration-Felder NULL.
- Layout 20: `day_of_week` NULL (alle Tage gleich), 00–07 code 2, 07–21 stündlich code 1, 21–24 code 2;
  layout timezone Europe/Zurich, layout_type 0.
- `zhl_uebergabe` rid 21: abholung=nicht_noetig, einfuehrung=notwendig, booking_mode=slot, rueckgabe=abgeben.
- Custom-Attribute Kategorie 4 (auf media): „Geräte-Typ"=id 10, „Modell"=id 11 (IDs per display_label auflösen!).
- Pflicht-Reservierungsattribut id 5 („Haftpflichtversicherung", global) — gilt wie beim Videostudio, kein Handlungsbedarf.
- Rechte: rid 21 hat 300 Full-Einträge (`user_resource_permissions`, permission_type 0); 8 User ohne.
  Neue User bekommen automatisch alle Ressourcen mit `autoassign=1` (Queries::AUTO_ASSIGN_PERMISSIONS).
- Kein Geräte-Typ „Podcaststudio" existiert bisher. max resource_id = 71.
- Native Validierung `SchedulePeriodRule` lehnt Starts auf nicht reservierbaren Perioden ab → Tages-Layout
  mit geschlossenem Sa/So wird auch serverseitig durchgesetzt. `weekGrid()` nutzt `$layout->GetLayout($day)`,
  also werden Sa/So im Raster als „closed" angezeigt.
- Alle zu ändernden Code-Dateien sind lokal md5-identisch mit live (geprüft 2026-09-17).
- Migrationen live bis 033.

## Schritte

### A. Code (Branch `feat/zhl-zugangshinweis-mail`, Commit 9f6d3e2a2 + Ergänzungen)

A1. `lib/Application/Zhl/ZhlTypeInfo.php`: `ForReference()` ohne Hinweis, `ForReferenceForEmail()` mit; `HintMap()` privat
    mit eigenem try/catch; `DedupByType` behält Einträge mit URL **oder** Hinweis; `EmailListHtml`/`EmailBlock`
    rendern „Zugang: …", Button nur bei URL.
A2. Mail-Pfade (`ZhlBookPresenter::sendMediaInfoMail`, `ZhlBundleBookPresenter::sendMediaInfoMail`) → `ForReferenceForEmail()`.
    Erfolgsseiten-Pfade (`?booked=` ohne Besitz-Prüfung) bleiben ohne Hinweis.
A3. `Web/zhl-typeinfo-admin.php`: Spalte „Zugangshinweis — nur Mail", speichert `mail_hint`.
A4. `Jobs/zhl_typeinfo_sync.php`: Map + `'Podcaststudio' => 'podcaststudio'`; UPSERT fasst mail_hint nicht an.
A5. Kategorie „Podcaststudio" in `ZhlDashboardPresenter::categoryMap()` und `Web/zhl-start.php $catMap`
    (sonst landet der Typ unter „Weitere Geräte").
A6. Migration `034_zhl_type_info_mail_hint.sql`: `ALTER TABLE zhl_type_info ADD COLUMN IF NOT EXISTS mail_hint TEXT NULL AFTER info_text`.
A7. Skript `docs/zhl/migrations/035_zhl_podcaststudio_resource.php` (Dry-Run default, `--create` versteckt,
    `--activate`, `--deactivate`; je Modus eine Transaktion mit Read-back; siehe B).

### B. Daten (Skript 035, PDO, Transaktion, Guard „existiert Ressource mit Name ZHL Podcaststudio schon → Abbruch")

B1. `layouts` (timezone Europe/Zurich, layout_type 0) + `time_blocks` als **Tages-Layout** (`day_of_week` 0=So … 6=Sa):
    Mo–Fr (1–5): 00–07 code 2, 07–08 … 20–21 code 1 (14 Stunden-Slots), 21–00 code 2; Sa/So (0,6): 00–00 code 2.
    Öffnungszeiten 07–21 wie Videostudio (Annahme, keine Vorgabe von Paul).
B2. `schedules`: name „Podcaststudio", Felder wie schedule 8 (weekdaystart 1, daysvisible 7, default_layout 3,
    allow_calendar_subscription 1, isdefault 0, published 0), layout_id = B1, public_id = zufällig 20 hex.
B3. `resources`: Kopie der Konfigurationsspalten von rid 21 außer name/location/description/image_name/public_id/schedule_id:
    name „ZHL Podcaststudio", location „Podcaststudio Zapf 4.2.08" (Annahme: alter Videostudio-Raum, Aushang an der Tür —
    vom Kollegen zu prüfen), contact_info zhlmedien@, description kurz (Ausstattung), schedule_id = B2, resource_type_id 1,
    bei `--create` status_id 2 + autoassign 0 (vorbereitet), erst `--activate` setzt 1/1; public_id zufällig, eindeutig.
B4. `custom_attribute_values`: Geräte-Typ = „Podcaststudio", Modell = „ZHL Podcaststudio" (IDs per display_label).
B5. `zhl_uebergabe`: abholung nicht_noetig, einfuehrung keine, einfuehrung_typ NULL, booking_mode slot,
    rueckgabe abgeben, vorlauf_toleranz_h 0, hauspost_allowed 0.
B6. `user_resource_permissions` (erst bei `--activate`): dieselbe User-Menge wie rid 21 (INSERT … SELECT … NOT EXISTS),
    permission_id/permission_type aus rid 21 übernommen.
B7. Keine Einträge in zhl_cert_type_resource / zhl_certificate_required / Bundles.

### C. Reihenfolge live (nach Codex-Review R1 überarbeitet)

C1. Backups: Voll-Dump `docs/zhl/db_dump.php` nach `/var/www/private/backups/2026-09-17-podcaststudio/` + lokal;
    Server-`.bak_20260917` aller zu überschreibenden Dateien.
C2. Migration 034 (ALTER), Spalte verifizieren.
C3. Code: lokal `php -l` + PHPUnit; Dateien in Staging-Ordner auf dem Server entpacken, dort `php -l`,
    dann in einem Schritt an die Zielorte kopieren (kein Halbzustand während des Uploads).
C4. Skript 035 Dry-Run → `--create` (Ressource VORBEREITET: status 2, autoassign 0, keine Nutzerrechte) → Read-back.
    Status 0 würde auch Admins aussperren (loadResource), Status 1 stünde im öffentlichen Katalog (Codex R2).
C5. `php Jobs/zhl_typeinfo_sync.php --apply` (Tutorial ist schon live → kein 404-Link).
C6. mail_hint für Videostudio + Podcaststudio per PHP-Skript über stdin (Code nicht in Repo/Shell-History),
    Zeilenzahl = 2 prüfen.
C7. Smoke als Admin gegen vorbereitete Ressource: zhl-book.php → 200, Raster Mo–Fr offen, Sa/So closed, kein
    Einführungs-/Abhol-Picker; Mail-HTML aus Live-DB offline rendern (ForReferenceForEmail vs ForReference).
C8. Tutorial-Frontmatter `resource_ids`/`schedule_id` setzen, Astro-Deploy (rsync -n zuerst).
C9. `035 --activate` (status 1, autoassign 1, Rechte wie Videostudio) → Read-back; öffentlicher Katalog zeigt Karte.
C10. Echte Testbuchung als Nicht-Admin mit Mail-Kontrolle → Kollege (kein Nicht-Admin-Testkonto vorhanden).

### D. Verifikation

Siehe C7, C9, C10; zusätzlich `/var/www/private/logs/php-errors.log` auf neue Fehler.

## Rollback

- Code: `.bak_20260917` zurückkopieren (alter Code ignoriert mail_hint).
- Ressource: `035 --deactivate` (status 0, autoassign 0). Kein physisches Löschen nach Freischaltung.
  Vor Freischaltung (keine Buchungen möglich) darf manuell gelöscht werden.
- zhl_type_info: aus Voll-Dump; mail_hint auf NULL setzen, falls die Codes zurückgezogen werden sollen.
- Tutorial: Frontmatter zurück, Astro neu deployen.

## Entscheidungen aus Codex-Review R1

- Tresor-Code in der Admin-Seite nur für Application-Admins sichtbar/änderbar; Seite `Cache-Control: no-store`.
- Mail-Zugriff über eigene Methode `ForReferenceForEmail()` statt Flag.
- Kalender-Feed „Übergaben & Studio" nimmt Podcaststudio-Buchungen mit auf.
- Kategorie „Podcaststudio" in Dashboard + Startseite.
- smtp.debug live = false geprüft; EmailService loggt keinen Body.
- Unit-Tests `tests/Application/Zhl/ZhlTypeInfoTest.php`.

## Offene Annahmen (an Paul/Kollegen melden)

- Öffnungszeiten 07–21 Uhr (wie Videostudio).
- Raum 4.2.08.
- Formulierung Videostudio-Hinweis „Transponder-Tresor".
- Videostudio-Ressource trägt noch location „Zapf 4.2.08", obwohl es nach 4.2.38 umgezogen ist — nicht angefasst.
