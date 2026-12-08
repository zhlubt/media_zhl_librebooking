#!/bin/zsh
# Deploy Runde 2: Menü „Ausleihbetrieb“, Markierung „wo bin ich“ mit Pfadzeile, Fehlerseiten mit Menü,
# Seitentitel ohne „?“ (Branch fix/zhl-menue-ueberall). Keine Migration. Live ist cache.templates an,
# deshalb wird tpl_c/*.php nach dem Einspielen geleert.
#
# Aufruf im Worktree:  ./deploy-menue2.sh        (Trockenlauf: nur Prüfung)
#                      ./deploy-menue2.sh --go   (echter Deploy)
set -euo pipefail
cd "${0:A:h}"
BASE=8f89a0f0b          # live seit 08.12.2026 (Runde 1: deploy-menue.sh)
TAG=bak_20261208_menue2
GEAEND=(Pages/ZhlAccountPage.php Pages/ZhlAssistantPage.php Pages/ZhlAusleihenPage.php Pages/ZhlBookPage.php Pages/ZhlBookingDetailPage.php Pages/ZhlBookingsPage.php Pages/ZhlBuchungAdminPage.php Pages/ZhlBundleBookPage.php Pages/ZhlBundlesAdminPage.php Pages/ZhlCertificatesAdminPage.php Pages/ZhlChrome.php Pages/ZhlDashboardPage.php Pages/ZhlGeraetAdminPage.php Pages/ZhlMehrfachBookPage.php Pages/ZhlPaketBookPage.php Pages/ZhlRueckgabenPage.php Pages/ZhlTerminAnfragePage.php Pages/ZhlUebergabenPage.php Web/zhl-buchung-admin.php Web/zhl-geraet-admin.php Web/zhl-handover-admin.php Web/zhl-medienmanager-ausleihen.php Web/zhl-medienmanager.php config/lang-overrides.php tpl/globalheader.tpl )
export SSHPASS="$(cat ~/.ssh/zhl-media.pass)"
H=zhl-media@media.zhl-ubt.de

echo "0/4 Live = Ausgangsstand $BASE?"
sshpass -e ssh -o ConnectTimeout=15 $H "cd /var/www/html && md5sum ${GEAEND[*]}" > /tmp/menue2_base_md5.txt
for f in $GEAEND; do
  live=$(grep " $f\$" /tmp/menue2_base_md5.txt | cut -d' ' -f1); base=$(git show $BASE:$f | md5 -q)
  if [[ $live != $base ]]; then echo "ABBRUCH: $f live weicht vom Ausgangsstand ab"; exit 1; fi
done
echo ok
[[ "${1:-}" == "--go" ]] || { echo "Trockenlauf fertig. Für den Deploy: ./deploy-menue2.sh --go"; exit 0; }

echo "1/4 Datei-Sicherung auf dem Server (*.$TAG)"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do cp -p \$f \$f.$TAG; done && echo ok"

echo "2/4 Dateien einspielen (git archive HEAD)"
git archive HEAD -- $GEAEND | sshpass -e ssh $H 'cd /var/www/html && tar xf - --no-overwrite-dir && echo ok'

echo "3/4 php -l, Template-Cache leeren, Prüfsummen"
sshpass -e ssh $H "cd /var/www/html && for f in ${GEAEND[*]}; do case \$f in *.php) php -l \$f >/dev/null || echo FEHLER \$f;; esac; done; rm -f tpl_c/*.php; md5sum ${GEAEND[*]}" > /tmp/menue2_live_md5.txt
grep -i fehler /tmp/menue2_live_md5.txt && exit 1 || true
for f in $GEAEND; do
  l=$(grep " $f\$" /tmp/menue2_live_md5.txt | cut -d' ' -f1); g=$(git show HEAD:$f | md5 -q)
  [[ $l == $g ]] || { echo "ABWEICHUNG: $f"; exit 1; }
done
echo "ok: live = HEAD $(git rev-parse --short HEAD)"

echo "4/4 Smoke: Seiten antworten (Login nötig)"
for p in zhl-dashboard.php zhl-bestaetigung.php zhl-medienmanager.php zhl-buchung-admin.php zhl-geraet-admin.php zhl-handover-admin.php zhl-bundle-book.php; do
  c=$(curl -s -o /dev/null -w "%{http_code}" "https://media.zhl-ubt.de/Web/$p")
  [[ $c == 302 ]] && echo "ok $p" || echo "PRÜFEN: $p gab $c"
done
echo
echo "Fertig. Im Browser neu laden: Menü „Ausleihbetrieb“, darunter die Pfadzeile."

# Rückbau: sshpass -e ssh zhl-media@media.zhl-ubt.de 'cd /var/www/html && for f in Pages/ZhlAccountPage.php Pages/ZhlAssistantPage.php Pages/ZhlAusleihenPage.php Pages/ZhlBookPage.php Pages/ZhlBookingDetailPage.php Pages/ZhlBookingsPage.php Pages/ZhlBuchungAdminPage.php Pages/ZhlBundleBookPage.php Pages/ZhlBundlesAdminPage.php Pages/ZhlCertificatesAdminPage.php Pages/ZhlChrome.php Pages/ZhlDashboardPage.php Pages/ZhlGeraetAdminPage.php Pages/ZhlMehrfachBookPage.php Pages/ZhlPaketBookPage.php Pages/ZhlRueckgabenPage.php Pages/ZhlTerminAnfragePage.php Pages/ZhlUebergabenPage.php Web/zhl-buchung-admin.php Web/zhl-geraet-admin.php Web/zhl-handover-admin.php Web/zhl-medienmanager-ausleihen.php Web/zhl-medienmanager.php config/lang-overrides.php tpl/globalheader.tpl ; do mv $f.bak_20261208_menue2 $f; done; rm -f tpl_c/*.php'
