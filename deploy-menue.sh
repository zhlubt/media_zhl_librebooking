#!/bin/zsh
# Deploy: grünes Menü auf allen ZHL-Seiten mit eigenem HTML (Branch fix/zhl-menue-ueberall)
#
# 15 angemeldete Seiten bekommen Kopf und Fuß mit Menü (Pages/ZhlChrome.php). Ohne Menü bleiben
# bewusst: Druckseiten (Schilder), öffentliche Seiten ohne Login (Ablage-QR, iPad, Termin-Links,
# Zertifikatsbestätigung, Startseite), Login/Registrierung. Keine Migration, keine Template-Änderung.
#
# Aufruf im Worktree:  ./deploy-menue.sh        (Trockenlauf: nur Prüfung)
#                      ./deploy-menue.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=ee8f569ce          # zhl-main = live seit 08.12.2026 (Tagesbestätigung)
TAG=bak_20261208_menue
GEAEND=(Web/zhl-ablage-pruefen.php Web/zhl-audit.php Web/zhl-bestaetigung.php Web/zhl-dauer-ausnahme-admin.php
        Web/zhl-dauer-ausnahme.php Web/zhl-einfuehrung-report-admin.php Web/zhl-handover-check.php
        Web/zhl-handover-select.php Web/zhl-mahnungen-admin.php Web/zhl-resource-return.php
        Web/zhl-return-locations-admin.php Web/zhl-termin-anfrage-admin.php Web/zhl-termine-admin.php
        Web/zhl-typeinfo-admin.php Web/zhl-uebergabe-admin.php)
NEU=(Pages/ZhlChrome.php)
export SSHPASS="$(cat ~/.ssh/zhl-media.pass)"
H=zhl-media@media.zhl-ubt.de

echo "0/4 Live = Ausgangsstand $BASE?"
for f in $GEAEND; do
  live=$(sshpass -e ssh -o ConnectTimeout=15 $H "md5sum /var/www/html/$f" | cut -d' ' -f1)
  base=$(git show $BASE:$f | md5 -q)
  if [[ $live != $base ]]; then echo "ABBRUCH: $f live weicht vom Ausgangsstand ab"; exit 1; fi
done
for f in $NEU; do
  if sshpass -e ssh $H "test -e /var/www/html/$f"; then echo "ABBRUCH: $f existiert live schon"; exit 1; fi
done
echo ok
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-menue.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - --no-overwrite-dir && echo ok'

echo "3/4 php -l, Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do php -l \$f >/dev/null || echo FEHLER \$f; done; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/menue_live_md5.txt
grep -i fehler /tmp/menue_live_md5.txt && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/menue_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke: Seiten antworten (Login nötig)"
for f in $GEAEND; do
  p=${f#Web/}
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p" || echo "PRÜFEN: $p gab $c"
done
echo
echo "Fertig. Bitte im Browser z. B. Tagesbestätigung und Ablageorte öffnen: oben muss das grüne Menü stehen."

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Web/zhl-ablage-pruefen.php Web/zhl-audit.php Web/zhl-bestaetigung.php Web/zhl-dauer-ausnahme-admin.php Web/zhl-dauer-ausnahme.php Web/zhl-einfuehrung-report-admin.php Web/zhl-handover-check.php Web/zhl-handover-select.php Web/zhl-mahnungen-admin.php Web/zhl-resource-return.php Web/zhl-return-locations-admin.php Web/zhl-termin-anfrage-admin.php Web/zhl-termine-admin.php Web/zhl-typeinfo-admin.php Web/zhl-uebergabe-admin.php; do mv $f.bak_20261208_menue $f; done; rm -f Pages/ZhlChrome.php'
