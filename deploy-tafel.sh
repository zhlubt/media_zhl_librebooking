#!/bin/zsh
# Deploy: iPad-Übersicht ohne Login (Branch feat/zhl-ipad-tafel) nach media.zhl-ubt.de
#
# Keine Migration: der Token liegt in zhl_settings (k='tafel_token') und entsteht beim ersten
# „Link erzeugen" in der Ablageort-Verwaltung. Bis dahin antwortet zhl-tafel.php mit 404.
#
# Aufruf im Worktree:  ./deploy-tafel.sh        (Trockenlauf: nur Schritt 0)
#                      ./deploy-tafel.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=76c8fb8c3          # live seit 06.12.2026 18:15 (Ablage ohne Konto)
TAG=bak_20261206_tafel
GEAEND=(Web/zhl-return-locations-admin.php)
NEU=(Web/zhl-tafel.php Web/zhl-tafel-lib.php)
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
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-tafel.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - && echo ok'

echo "3/4 php -l und Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do php -l \$f >/dev/null || echo FEHLER \$f; done; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/tafel_live_md5.txt
grep -i fehler /tmp/tafel_live_md5.txt && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/tafel_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke: ohne Token 404, Verwaltung nur mit Login"
c1=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/zhl-tafel.php?k=0")
c2=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/zhl-return-locations-admin.php")
[[ $c1 == 404 ]] && echo "ok Tafel ohne Token: 404" || echo "PRÜFEN: Tafel ohne Token gab $c1"
[[ $c2 == 302 ]] && echo "ok Verwaltung: Login nötig" || echo "PRÜFEN: Verwaltung gab $c2"
echo
echo "Fertig. Jetzt: Verwaltung > Ablageorte > „iPad-Übersicht" > Link erzeugen, QR mit dem iPad scannen."

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && mv Web/zhl-return-locations-admin.php.bak_20261206_tafel Web/zhl-return-locations-admin.php && rm -f Web/zhl-tafel.php Web/zhl-tafel-lib.php'
