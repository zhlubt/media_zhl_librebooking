#!/bin/zsh
# Deploy: Termin-Anfragen stornierter Buchungen schliessen (Branch fix/zhl-storno-anfrage-live)
# nach media.zhl-ubt.de
#
# Keine Migration. Wer die Anfragenliste (zhl-termin-anfrage-admin.php) zuerst öffnet, schließt
# verwaiste Anfragen automatisch; am 07.12.2026 gab es live keine, also gehen keine Absagen raus.
#
# Aufruf im Worktree:  ./deploy-storno.sh        (Trockenlauf: nur Schritt 0)
#                      ./deploy-storno.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=df707d1c0          # zhl-main = live seit 06.12.2026 (Ablage + iPad-Übersicht)
TAG=bak_20261207_storno
GEAEND=(Presenters/ZhlBookingDetailPresenter.php Web/zhl-termin-anfrage-admin.php Web/zhl-termin-storno.php
        Web/zhl-typeinfo-admin.php lib/Application/Zhl/ZhlTerminRequest.php)
NEU=(lib/Application/Zhl/ZhlTerminCancel.php)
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
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-storno.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - && echo ok'

echo "3/4 php -l und Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do php -l \$f >/dev/null || echo FEHLER \$f; done; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/storno_live_md5.txt
grep -i fehler /tmp/storno_live_md5.txt && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/storno_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke: Seiten nur mit Login, Startseite erreichbar"
for p in zhl-termin-anfrage-admin.php zhl-typeinfo-admin.php zhl-booking-detail.php; do
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p: Login nötig" || echo "PRÜFEN: $p gab $c"
done
c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/index.php")
[[ $c == 200 ]] && echo "ok Startseite" || echo "PRÜFEN: Startseite gab $c"
echo
echo "Fertig. Einmal Verwaltung > Termin-Anfragen öffnen: Die Seite muss normal laden."

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Presenters/ZhlBookingDetailPresenter.php Web/zhl-termin-anfrage-admin.php Web/zhl-termin-storno.php Web/zhl-typeinfo-admin.php lib/Application/Zhl/ZhlTerminRequest.php; do mv $f.bak_20261207_storno $f; done && rm -f lib/Application/Zhl/ZhlTerminCancel.php'
