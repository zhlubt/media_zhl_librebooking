#!/usr/bin/env bash
# Einstieg für den Live-Lauf gegen media.zhl-ubt.de (siehe docs/zhl/SPEC-E2E-LIVE.md).
#   ./run-live.sh            alle Live-Specs (inkl. Buchen + Stornieren auf dem Podcaststudio)
#   ./run-live.sh --tour     nur lesend: öffentliche Seiten, Login/Logout, Klick-Tour (keine Buchung)
#   ./run-live.sh --deep     Tiefen-Tour: alle Geräte + alle Sets bis vor den Submit (lesend), Matrix in results/
#   ./run-live.sh --report   danach HTML-Report öffnen
set -euo pipefail
cd "$(dirname "$0")"
CREDS="../.zhl-credentials"
if [[ -z "${E2E_USER_EMAIL:-}" || -z "${E2E_USER_PW:-}" ]]; then
  if ! grep -qE '^E2E_USER_EMAIL=' "$CREDS" 2>/dev/null || ! grep -qE '^E2E_USER_PW=' "$CREDS" 2>/dev/null; then
    echo "FEHLT: E2E_USER_EMAIL= und E2E_USER_PW= in $CREDS (oder als Umgebungsvariablen)." >&2
    exit 2
  fi
fi
[[ -d node_modules/@playwright ]] || npm install --no-audit --no-fund
ARGS=(test --project=live)
OPEN=0
DEEP=0
for a in "$@"; do
  case "$a" in
    --tour) ARGS+=(--grep-invert 'lifecycle|deep-tour') ;;
    --deep) DEEP=1; ARGS+=(--grep deep-tour) ;;
    --report) OPEN=1 ;;
    '#'*) break ;;   # eingefügter Kommentar (zsh reicht '#' interaktiv als Argument durch) -> Rest ignorieren
    --*) ARGS+=("$a") ;;
    *) echo "Unbekanntes Argument: '$a'. Erlaubt: --tour, --report (und Playwright-Optionen mit --)." >&2; exit 2 ;;
  esac
done
[[ $DEEP -eq 1 || " ${ARGS[*]} " == *"--grep-invert"* ]] || ARGS+=(--grep-invert deep-tour)
set +e
npx playwright "${ARGS[@]}"
RC=$?
set -e
echo
echo "Exit $RC — Report: $(pwd)/playwright-report/index.html (npm run report)"
if [[ $OPEN -eq 1 ]]; then
  if lsof -nP -iTCP:9323 -sTCP:LISTEN >/dev/null 2>&1; then
    echo "Report-Server läuft bereits (Port 9323) — im Browser http://localhost:9323 öffnen oder alten Prozess beenden: pkill -f show-report" >&2
  else
    npx playwright show-report
  fi
fi
exit $RC
