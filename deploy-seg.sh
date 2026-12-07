#!/bin/zsh
# Deploy: Filterleisten auf „Ausleihen“ und „Rückgaben“ (Links ohne Stil) + Knopf „Ablageorte und iPad“
# auf der Rückgaben-Seite (Branch fix/zhl-seg-links) nach media.zhl-ubt.de
#
# Keine Migration. Live ist cache.templates an, deshalb wird tpl_c/*.php nach dem Einspielen geleert.
# Unabhängig von deploy-storno.sh (keine gemeinsamen Dateien), Reihenfolge egal.
#
# Aufruf im Worktree:  ./deploy-seg.sh        (Trockenlauf: nur Schritt 0)
#                      ./deploy-seg.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=df707d1c0          # zhl-main = live seit 06.12.2026
TAG=bak_20261207_seg
GEAEND=(Web/css/zhl-landing.css tpl/zhl-ausleihen.tpl tpl/zhl-rueckgaben.tpl)
export SSHPASS="$(cat ~/.ssh/zhl-media.pass)"
H=zhl-media@media.zhl-ubt.de

echo "0/4 Live = Ausgangsstand $BASE?"
for f in $GEAEND; do
  live=$(sshpass -e ssh -o ConnectTimeout=15 $H "md5sum /var/www/html/$f" | cut -d' ' -f1)
  base=$(git show $BASE:$f | md5 -q)
  if [[ $live != $base ]]; then echo "ABBRUCH: $f live weicht vom Ausgangsstand ab"; exit 1; fi
done
echo ok
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-seg.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD), Template-Cache leeren"
git archive HEAD -- $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - --no-overwrite-dir && rm -f tpl_c/*.php && echo ok'

echo "3/4 Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && md5sum ${GEAEND[*]}" > /tmp/seg_live_md5.txt
for f in $GEAEND; do
  l=$(grep " $f\$" /tmp/seg_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke"
for p in zhl-medienmanager-ausleihen.php zhl-medienmanager.php; do
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p: Login nötig" || echo "PRÜFEN: $p gab $c"
done
c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/css/zhl-landing.css?v=7.1.0-20261207")
[[ $c == 200 ]] && echo "ok CSS erreichbar" || echo "PRÜFEN: CSS gab $c"
echo
echo "Fertig. Ausleihen und Rückgaben einmal öffnen: Filter als Knöpfe, aktiver Filter grün hinterlegt."

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Web/css/zhl-landing.css tpl/zhl-ausleihen.tpl tpl/zhl-rueckgaben.tpl; do mv $f.bak_20261207_seg $f; done; rm -f tpl_c/*.php'
