#!/bin/zsh
# Deploy: Rückgabe am Ablageort ohne Konto (Branch feat/zhl-ablage-ohne-konto) nach media.zhl-ubt.de
#
# Reihenfolge: Prüfen, ob live dem Ausgangsstand entspricht -> DB-Sicherung -> Datei-Sicherung ->
# Migration 040 -> Dateien -> php -l, Smarty-Cache leeren, Prüfsummen -> öffentlicher Smoke.
# Die Migration läuft VOR den Dateien: der neue Code braucht die neuen Tabellen.
#
# Aufruf im Worktree:  ./deploy-ablage.sh          (Trockenlauf: nur Schritt 0)
#                      ./deploy-ablage.sh --go     (echter Deploy)
#                      ./deploy-ablage.sh --cron   (danach: Erinnerung im Cron auf paulubuntu einschalten)
set -euo pipefail
cd "${0:A:h}"
BASE=4e1e53b69
TAG=bak_20261206_ablage
GEAEND=(Web/zhl-return-lib.php Web/zhl-return-drop.php Web/zhl-return-photo.php Web/zhl-return-locations-admin.php
        Web/zhl-resource-return.php Web/zhl-cron.php Presenters/ZhlRueckgabenPresenter.php
        Presenters/ZhlDashboardPresenter.php tpl/zhl-rueckgaben.tpl tpl/zhl-dashboard.tpl)
NEU=(Web/zhl-return-mail-lib.php Web/zhl-ablage-pruefen.php Web/zhl-return-schild.php Jobs/zhl_ablage_erinnerung.php)
export SSHPASS="$(cat ~/.ssh/zhl-media.pass)"
H=zhl-media@media.zhl-ubt.de
# Backups liegen im Haupt-Checkout (gitignored, im Worktree gibt es den Ordner nicht).
BACKUP_DIR=/Users/paul/Documents/vsc/UBT/zhl_librebooking/docs/zhl/backups
mkdir -p $BACKUP_DIR
LOC_BACKUP=$BACKUP_DIR/zhl_media_pre-ablage_$(date +%Y%m%d_%H%M%S).sql

if [[ "${1:-}" == "--cron" ]]; then
  echo "Cron auf paulubuntu: Erinnerung zusätzlich zum Wochenreport (Token wird nicht ausgegeben)"
  ssh paulubuntu 'f=~/jobs/media-cron/media-cron.conf; cp -p $f $f.bak_20261206_ablage;
    sed -i "s/only=zhl_einfuehrung_report\.php\([^,]\|$\)/only=zhl_einfuehrung_report.php,zhl_ablage_erinnerung.php\1/" $f;
    grep -c "zhl_ablage_erinnerung.php" $f >/dev/null && echo "ok: Erinnerung eingetragen" || echo "NICHT geändert, bitte $f prüfen"'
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
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-ablage.sh --go"; exit 0; }

echo "1/6 DB-Sicherung (lesend, Volldump) nach $LOC_BACKUP"
sshpass -e ssh $H 'cd /var/www/html && php' < docs/zhl/db_dump.php > $LOC_BACKUP
grep -q "Table: zhl_self_return" $LOC_BACKUP && echo "ok ($(du -h $LOC_BACKUP | cut -f1))" || { echo "ABBRUCH: Dump unvollständig"; exit 1; }

echo "2/6 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "3/6 Migration 040"
sshpass -e ssh $H 'cd /var/www/html && php -d display_errors=1' < docs/zhl/migrations/040_zhl_ablage_ohne_konto.php

echo "4/6 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - && echo ok'

echo "5/6 php -l, Smarty-Cache leeren, Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do case \$f in *.php) php -l \$f >/dev/null || echo FEHLER \$f;; esac; done; rm -f tpl_c/*.php; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/ablage_live_md5.txt
cat /tmp/ablage_live_md5.txt | grep -i fehler && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/ablage_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "6/6 Öffentlicher Smoke (Ablageort-Seiten, ohne Login)"
TOKENS=$(sshpass -e ssh $H 'cd /var/www/html && php' <<'PHP'
<?php require_once '/var/www/private/config/db.php'; foreach (get_db_connection()->query('SELECT qr_token FROM zhl_return_location WHERE active=1') as $r) echo $r['qr_token'], "\n";
PHP
)
for t in ${(f)TOKENS}; do
  out=$(curl -s "https://media.zhl-ubt.de/Web/zhl-return-drop.php?loc=$t")
  echo "$out" | grep -q "kein Konto nötig" && ! echo "$out" | grep -qiE "Fatal error|Uncaught|Warning:" && echo "ok Ablageort-Seite" || echo "PRÜFEN: Ablageort-Seite"
done
echo
echo "Fertig. Jetzt bitte im Browser: Verwaltung > Rückgaben (Kasten oben), Ablageorte > Schild drucken."
echo "Erinnerung im Cron einschalten: ./deploy-ablage.sh --cron"

# Rückbau bei Problemen (neue Tabellen dürfen bleiben, sie stören den alten Code nicht):
#   sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Web/zhl-return-lib.php Web/zhl-return-drop.php Web/zhl-return-photo.php Web/zhl-return-locations-admin.php Web/zhl-resource-return.php Web/zhl-cron.php Presenters/ZhlRueckgabenPresenter.php Presenters/ZhlDashboardPresenter.php tpl/zhl-rueckgaben.tpl tpl/zhl-dashboard.tpl; do mv $f.bak_20261206_ablage $f; done; rm -f tpl_c/*.php'
