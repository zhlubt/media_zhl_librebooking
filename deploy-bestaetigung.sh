#!/bin/zsh
# Deploy: Tagesbestätigung der Übergaben + Zertifikat aus Ausleihe (Branch feat/zhl-tagesbestaetigung)
#
# Reihenfolge: Live = Ausgangsstand? -> Migrations-Vorschau -> DB-Sicherung -> Datei-Sicherung ->
# Migration 041 -> Dateien -> php -l, Smarty-Cache leeren, Prüfsummen -> Smoke + Job-Vorschau.
# Die Migration läuft VOR den Dateien: die geänderte Erfahrungsregel liest schon zhl_bestaetigung.
# Die Migration braucht die neue Klasse; das Skript schickt beide zusammen als EIN PHP-Skript.
#
# Aufruf im Worktree:  ./deploy-bestaetigung.sh          (Trockenlauf: Prüfung + Migrations-Vorschau, schreibt nichts)
#                      ./deploy-bestaetigung.sh --go     (echter Deploy)
#                      ./deploy-bestaetigung.sh --cron   (danach: 16-Uhr-Job im Cron auf paulubuntu einschalten)
set -euo pipefail
cd "${0:A:h}"
BASE=a2b4912dd          # zhl-main = live seit 08.12.2026
TAG=bak_20261208_bestaetigung
GEAEND=(Web/zhl-cron.php lib/Application/Zhl/ZhlEinfuehrungErfahrung.php tpl/zhl-ausleihen.tpl tpl/zhl-rueckgaben.tpl
        lib/Server/Server.php lib/Application/Zhl/ZhlEmailLayout.php lib/Application/Zhl/ZhlEinfuehrungReport.php)
# Sitzung: 120 Minuten ohne Aktivität statt 30 (Paul 08.12.2026: mindestens eine Stunde angemeldet bleiben).
# Steht nur in der Server-config.php (nicht im Repo); steuert PHP-Sitzungsdauer UND Auto-Abmeldung im Browser.
TIMEOUT_ALT=30
TIMEOUT_NEU=120
NEU=(lib/Application/Zhl/ZhlTagesbestaetigung.php Web/zhl-bestaetigung.php Jobs/zhl_tagesbestaetigung.php Presenters/ZhlTagesbestaetigungEmail.php)
export SSHPASS="$(cat ~/.ssh/zhl-media.pass)"
H=zhl-media@media.zhl-ubt.de
BACKUP_DIR=/Users/paul/Documents/vsc/UBT/zhl_librebooking/docs/zhl/backups
mkdir -p $BACKUP_DIR
LOC_BACKUP=$BACKUP_DIR/zhl_media_pre-bestaetigung_$(date +%Y%m%d_%H%M%S).sql

# Migration + Klasse als ein Skript (Klasse zuerst, Migration ohne eigenes <?php und ohne require der Klasse).
MIG=$(mktemp -t m041)
{ git show HEAD:lib/Application/Zhl/ZhlTagesbestaetigung.php
  git show HEAD:docs/zhl/migrations/041_zhl_tagesbestaetigung.php | sed -e '1d' -e '/ZhlTagesbestaetigung\.php/d'
} > $MIG

if [[ "${1:-}" == "--cron" ]]; then
  echo "Cron auf paulubuntu: Tagesbestätigung zusätzlich eintragen (Token wird nicht ausgegeben)"
  ssh paulubuntu 'f=~/jobs/media-cron/media-cron.conf; cp -p $f $f.bak_20261208_bestaetigung;
    grep -q "zhl_tagesbestaetigung.php" $f || sed -i "s/zhl_ablage_erinnerung\.php/zhl_ablage_erinnerung.php,zhl_tagesbestaetigung.php/" $f;
    grep -q "zhl_tagesbestaetigung.php" $f && echo "ok: Tagesbestätigung eingetragen" || echo "NICHT geändert, bitte $f prüfen"'
  exit 0
fi

echo "0/6 Live = Ausgangsstand $BASE?"
for f in $GEAEND; do
  live=$(sshpass -e ssh -o ConnectTimeout=15 $H "md5sum /var/www/html/$f" | cut -d' ' -f1)
  base=$(git show $BASE:$f | md5 -q)
  if [[ $live != $base ]]; then echo "ABBRUCH: $f live weicht vom Ausgangsstand ab"; exit 1; fi
done
for f in $NEU; do
  if sshpass -e ssh $H "test -e /var/www/html/$f"; then echo "ABBRUCH: $f existiert live schon"; exit 1; fi
done
echo ok
cur=$(sshpass -e ssh $H "grep -c \"'inactivity.timeout' => $TIMEOUT_ALT,\" /var/www/html/config/config.php" || true)
neu=$(sshpass -e ssh $H "grep -c \"'inactivity.timeout' => $TIMEOUT_NEU,\" /var/www/html/config/config.php" || true)
[[ $cur == 1 || $neu == 1 ]] || { echo "ABBRUCH: inactivity.timeout in config.php weder $TIMEOUT_ALT noch $TIMEOUT_NEU"; exit 1; }
echo "    Sitzungsdauer live: $([[ $neu == 1 ]] && echo $TIMEOUT_NEU || echo $TIMEOUT_ALT) Minuten, wird $TIMEOUT_NEU"
echo "    Migrations-Vorschau (schreibt nichts):"
sshpass -e ssh $H 'cd /var/www/html && php -d display_errors=1' < $MIG | sed 's/^/    /'
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-bestaetigung.sh --go"; exit 0; }

echo "1/6 DB-Sicherung (lesend, Volldump) nach $LOC_BACKUP"
sshpass -e ssh $H 'cd /var/www/html && php' < docs/zhl/db_dump.php > $LOC_BACKUP
grep -q "Table: zhl_booking_handover" $LOC_BACKUP && echo "ok ($(du -h $LOC_BACKUP | cut -f1))" || { echo "ABBRUCH: Dump unvollständig"; exit 1; }

echo "2/6 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "    Sitzungsdauer in config.php auf $TIMEOUT_NEU Minuten (Sicherung config.php.$TAG)"
sshpass -e ssh $H "cd /var/www/html && cp -p config/config.php config/config.php.$TAG && sed -i \"s/'inactivity.timeout' => $TIMEOUT_ALT,/'inactivity.timeout' => $TIMEOUT_NEU,/\" config/config.php && php -l config/config.php >/dev/null && grep -n \"inactivity.timeout' =>\" config/config.php"

echo "3/6 Migration 041"
sshpass -e ssh $H 'cd /var/www/html && GO=1 php -d display_errors=1' < $MIG

echo "4/6 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - --no-overwrite-dir && echo ok'

echo "5/6 php -l, Smarty-Cache leeren, Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do case \$f in *.php) php -l \$f >/dev/null || echo FEHLER \$f;; esac; done; rm -f tpl_c/*.php; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/bestaetigung_live_md5.txt
grep -i fehler /tmp/bestaetigung_live_md5.txt && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/bestaetigung_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "6/6 Smoke + Job-Vorschau"
for p in zhl-bestaetigung.php zhl-medienmanager.php zhl-medienmanager-ausleihen.php zhl-book.php; do
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p: Login nötig" || echo "PRÜFEN: $p gab $c"
done
sshpass -e ssh $H 'cd /var/www/html && php -f Jobs/zhl_tagesbestaetigung.php -- --dry' | head -40
echo
echo "Fertig. Jetzt bitte:"
echo "  1. Verwaltung > Rückgaben > Tagesbestätigung: unten deine Adresse eintragen (Paul hat keine automatisch bekommen)."
echo "  2. Cron einschalten: ./deploy-bestaetigung.sh --cron"
echo "Neue Fehler im Log? tail /var/www/private/logs/php-errors.log"

# Rückbau Sitzungsdauer: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && mv config/config.php.bak_20261208_bestaetigung config/config.php'
# Rückbau Dateien: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Web/zhl-cron.php lib/Application/Zhl/ZhlEinfuehrungErfahrung.php tpl/zhl-ausleihen.tpl tpl/zhl-rueckgaben.tpl lib/Server/Server.php lib/Application/Zhl/ZhlEmailLayout.php lib/Application/Zhl/ZhlEinfuehrungReport.php; do mv $f.bak_20261208_bestaetigung $f; done; rm -f lib/Application/Zhl/ZhlTagesbestaetigung.php Web/zhl-bestaetigung.php Jobs/zhl_tagesbestaetigung.php Presenters/ZhlTagesbestaetigungEmail.php tpl_c/*.php'
# Rückbau Altbestand: IDs und alter Status stehen in /var/www/private/backups/bestaetigung_041_altbestand_*.json
#   (UPDATE zhl_booking_handover SET status = <alter Status> WHERE id = <id>). Neue Tabellen stören den alten Code nicht.
# Rückbau Zertifikate: DELETE g FROM zhl_cert_grant g JOIN zhl_cert_auto a ON a.user_id = g.user_id AND a.cert_type_id = g.cert_type_id
#   WHERE g.granted_at >= <Stichtag> (danach Projektion im Zertifikats-Admin neu aufbauen lassen, z. B. durch eine Zuweisung).
