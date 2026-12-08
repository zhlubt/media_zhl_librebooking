#!/bin/zsh
# Deploy: Frühere Ausleihe ersetzt die Einführung (Branch fix/zhl-erfahrung-statt-einfuehrung)
#
# Wer dasselbe Modell schon ausgeliehen hat (eigene, angelegte, bereits begonnene Reservierung),
# braucht keinen Einführungstermin mehr, auch ohne Zertifikat. Gilt für Einzel- und Paketbuchung,
# Buchungsdetail und Buchungsakte. Keine Migration. Live ist cache.templates an, deshalb wird
# tpl_c/*.php nach dem Einspielen geleert.
#
# Aufruf im Worktree:  ./deploy-erfahrung.sh        (Trockenlauf: nur Schritt 0)
#                      ./deploy-erfahrung.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=6b7758f38          # zhl-main = live seit 07.12.2026
TAG=bak_20261208_erfahrung
GEAEND=(Presenters/ZhlBookPresenter.php Presenters/ZhlBundleBookPresenter.php Presenters/ZhlBookingDetailPresenter.php Presenters/ZhlBuchungAdminPresenter.php tpl/zhl-book.tpl)
NEU=(lib/Application/Zhl/ZhlEinfuehrungErfahrung.php)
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
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-erfahrung.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $NEU $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - --no-overwrite-dir && echo ok'

echo "3/4 php -l, Template-Cache leeren, Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${NEU[*]} ${GEAEND[*]}; do case \$f in *.php) php -l \$f >/dev/null || echo FEHLER \$f;; esac; done; rm -f tpl_c/*.php; md5sum ${NEU[*]} ${GEAEND[*]}" > /tmp/erfahrung_live_md5.txt
grep -i fehler /tmp/erfahrung_live_md5.txt && exit 1 || true
for f in $NEU $GEAEND; do
  l=$(grep " $f\$" /tmp/erfahrung_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke: Buchungsseiten antworten (Login nötig)"
for p in zhl-book.php zhl-bundle-book.php zhl-booking-detail.php zhl-buchung-admin.php; do
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p: Login nötig" || echo "PRÜFEN: $p gab $c"
done
echo
echo "Fertig. Neue Fehler im Log? tail /var/www/private/logs/php-errors.log"

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Presenters/ZhlBookPresenter.php Presenters/ZhlBundleBookPresenter.php Presenters/ZhlBookingDetailPresenter.php Presenters/ZhlBuchungAdminPresenter.php tpl/zhl-book.tpl; do mv $f.bak_20261208_erfahrung $f; done; rm -f lib/Application/Zhl/ZhlEinfuehrungErfahrung.php tpl_c/*.php'
