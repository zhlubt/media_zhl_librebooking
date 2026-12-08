#!/bin/zsh
# Deploy: Druckschild mit QR-Code zur iPad-Übersicht (Branch feat/zhl-tafel-schild) nach media.zhl-ubt.de
#
# Neu: Web/zhl-tafel-schild.php (nur Admins, QR live aus dem aktuellen Link). In „Ablageorte und iPad“
# bekommt die iPad-Karte den Knopf „Schild drucken“. Keine Migration.
#
# Aufruf im Worktree:  ./deploy-tafel-schild.sh        (Trockenlauf: nur Schritt 0)
#                      ./deploy-tafel-schild.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=6b7758f38          # zhl-main = live seit 07.12.2026
TAG=bak_20261208_tafelschild
GEAEND=(Web/zhl-return-locations-admin.php)
NEU=(Web/zhl-tafel-schild.php)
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
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-tafel-schild.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - && echo ok'

echo "3/4 php -l und Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do php -l \$f >/dev/null || echo FEHLER \$f; done; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/tafelschild_live_md5.txt
grep -i fehler /tmp/tafelschild_live_md5.txt && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/tafelschild_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke: beide Seiten nur mit Login"
for p in zhl-tafel-schild.php zhl-return-locations-admin.php; do
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p: Login nötig" || echo "PRÜFEN: $p gab $c"
done
echo
echo "Fertig. Rückgaben > Ablageorte und iPad > Schild drucken."

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && mv Web/zhl-return-locations-admin.php.bak_20261208_tafelschild Web/zhl-return-locations-admin.php && rm -f Web/zhl-tafel-schild.php'
