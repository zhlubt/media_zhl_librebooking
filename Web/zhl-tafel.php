<?php
/**
 * ZHL iPad-Übersicht („Tafel"): was ist verliehen, bei wem, was liegt an den Ablageorten
 * (Paul, 2026-12-06). Daten: zhl-tafel-lib.php.
 *
 * Aufruf: zhl-tafel.php?k=<48 Hex-Zeichen>, ohne Login. Den Link erzeugt, erneuert oder
 * schaltet ein Admin in der Ablageort-Verwaltung ab. Mit &part=1 kommt nur der innere Teil
 * (für die minütliche Aktualisierung per fetch, ohne die Seite neu zu laden).
 *
 * Nur lesend, keine Session (kein Cookie), keine externen Dateien. Zeigt Namen von Ausleihenden:
 * der Link gehört nur auf das Team-iPad.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'lib/Config/namespace.php');
require_once(__DIR__ . '/zhl-tafel-lib.php');

/** Bremse für falsche Links (der Token selbst ist mit 192 Bit nicht zu erraten). */
const ZHL_TAFEL_DENY_DELAY_US = 300000;
/** Aktualisierung im Browser. */
const ZHL_TAFEL_REFRESH_MS = 60000;
/** Alle 6 Stunden die ganze Seite neu laden (neue Version nach einem Deploy). */
const ZHL_TAFEL_FULL_RELOAD_MS = 6 * 3600 * 1000;

$nonce = base64_encode(random_bytes(16));
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-" . $nonce . "'; connect-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

$given = isset($_GET['k']) && is_string($_GET['k']) ? $_GET['k'] : '';
$ok = false;
try {
    $ok = zhl_tafel_token_ok($given);
} catch (Throwable $e) {
    $ok = false;
}
if (!$ok) {
    usleep(ZHL_TAFEL_DENY_DELAY_US);
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Dieser Link ist ungültig oder wurde abgeschaltet.';
    exit;
}

try {
    $data = zhl_tafel_data();
    $html = zhl_tafel_render($data);
} catch (Throwable $e) {
    error_log('ZHL Tafel: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Die Übersicht konnte gerade nicht geladen werden.';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
if (isset($_GET['part']) && $_GET['part'] === '1') {
    echo $html;
    exit;
}

// --------------------------------------------------------------------------------------------------
// Darstellung
// --------------------------------------------------------------------------------------------------

/** Escape für die Tafel; kürzt dabei jede Mailadresse auf den lokalen Teil (nie volle Adressen auf dem iPad). */
function zhl_tafel_e(?string $s): string
{
    return htmlspecialchars(zhl_tafel_no_mail((string)$s), ENT_QUOTES, 'UTF-8');
}

/** Zelle „wer + wann + Vermerk". */
function zhl_tafel_cell(array $info, string $warnKinds = ''): string
{
    $kind = (string)($info['kind'] ?? '');
    $cls = in_array($kind, explode(',', $warnKinds), true) ? ' warn' : '';
    $out = '';
    if (($info['who'] ?? '') !== '') {
        $out .= '<div class="who' . $cls . '">' . zhl_tafel_e($info['who']) . '</div>';
    }
    if (($info['whenLabel'] ?? '') !== '') {
        $out .= '<div class="when">' . zhl_tafel_e($info['whenLabel']) . '</div>';
    }
    if (($info['note'] ?? '') !== '') {
        $muted = ($info['who'] ?? '') === '' ? ' muted' . $cls : '';
        $out .= '<div class="note' . $muted . '">' . zhl_tafel_e($info['note']) . '</div>';
    }
    return $out;
}

/** Eine Tabelle Ausleihen. $mode: active | overdue | upcoming */
function zhl_tafel_table(array $rows, string $mode): string
{
    $personHead = $mode === 'upcoming' ? 'An' : 'Bei';
    $out = '<table class="loans"><thead><tr><th>Medium</th><th>' . $personHead . '</th><th>Ausgabe</th><th>Buchung</th><th>Rückgabe</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $badges = '';
        if ($r['pending']) {
            $badges .= '<span class="badge grey">noch nicht genehmigt</span>';
        }
        if ($r['einf']) {
            $badges .= '<span class="badge grey">mit Einführung</span>';
        }
        if ($mode === 'active' && $r['endsToday'] && $r['droppedAt'] === null) {
            $badges .= '<span class="badge amber">heute zurück</span>';
        }
        if ($r['droppedAt'] !== null) {
            $badges .= '<span class="badge green">liegt im ' . zhl_tafel_e($r['droppedAt']) . '</span>';
        }
        $devices = '';
        foreach ($r['devices'] as $d) {
            $devices .= '<div class="dev">' . zhl_tafel_e($d) . '</div>';
        }
        $buchung = '<div class="when">' . zhl_tafel_e($r['startLabel']) . '</div>'
            . '<div class="when">bis ' . zhl_tafel_e($r['endLabel']) . '</div>'
            . '<div class="note">' . zhl_tafel_e($r['duration']) . '</div>';
        if ($mode === 'overdue') {
            $buchung .= '<div class="note warn">abgelaufen</div>';
        }
        $out .= '<tr>'
            . '<td data-h="Medium">' . $devices . ($badges !== '' ? '<div class="badges">' . $badges . '</div>' : '') . '</td>'
            . '<td data-h="' . $personHead . '"><div class="who">' . zhl_tafel_e($r['borrower']) . '</div></td>'
            . '<td data-h="Ausgabe">' . zhl_tafel_cell($r['pickup']) . '</td>'
            . '<td data-h="Buchung">' . $buchung . '</td>'
            . '<td data-h="Rückgabe">' . zhl_tafel_cell($r['return'], $mode === 'overdue' ? 'none,termin,ablage' : '') . '</td>'
            . '</tr>';
    }
    return $out . '</tbody></table>';
}

/** Innerer Teil (wird minütlich ersetzt). */
function zhl_tafel_render(array $d): string
{
    /** @var DateTimeImmutable $now */
    $now = $d['now'];
    $days = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
    $o = '<div class="stand">' . zhl_tafel_e($days[(int)$now->format('w')] . ', ' . $now->format('d.m.Y')) . ' · Stand ' . $now->format('H:i') . ' Uhr</div>';

    // Ablageorte
    $o .= '<h2>Ablageorte</h2><div class="locs">';
    foreach ($d['locations'] as $l) {
        $n = count($l['batches']);
        $o .= '<section class="loc"><div class="loc-head"><h3>' . zhl_tafel_e($l['label']) . '</h3>'
            . '<span class="count' . ($n > 0 ? ' on' : '') . '">' . ($n > 0 ? $n . ' gemeldet' : 'leer') . '</span></div>';
        if ($n === 0) {
            $o .= '<p class="empty">Nichts als abgelegt gemeldet.</p>';
        }
        foreach ($l['batches'] as $b) {
            $what = $b['devices'] !== '' ? $b['devices'] : '';
            if ($b['deviceText'] !== '') {
                $what .= ($what !== '' ? ', ' : '') . '„' . $b['deviceText'] . '"';
            }
            $o .= '<div class="item"><div class="dev">' . zhl_tafel_e($what !== '' ? $what : 'ohne Angabe') . '</div>'
                . ($b['borrowers'] !== '' ? '<div class="note">von ' . zhl_tafel_e($b['borrowers']) . '</div>' : '')
                . '<div class="note' . ($b['old'] ? ' warn' : '') . '">abgelegt ' . zhl_tafel_e($b['reportedLabel']) . ' (' . zhl_tafel_e($b['ageLabel']) . '), '
                . ($b['partial'] ? 'teilweise geprüft' : 'noch nicht geprüft') . '</div>'
                . ($b['missing'] !== '' ? '<div class="note warn">fehlt: ' . zhl_tafel_e($b['missing']) . '</div>' : '')
                . '</div>';
        }
        if ($l['announced']) {
            $o .= '<div class="sub">Angekündigt</div>';
            foreach ($l['announced'] as $a) {
                $o .= '<div class="item ann"><div class="dev">' . zhl_tafel_e(implode(', ', $a['devices'])) . '</div>'
                    . '<div class="note">von ' . zhl_tafel_e($a['borrower']) . '</div>'
                    . '<div class="note' . ($a['late'] ? ' warn' : '') . '">'
                    . ($a['plannedLabel'] !== '' ? 'geplant ' . zhl_tafel_e($a['plannedLabel']) : 'ohne Uhrzeit')
                    . ($a['late'] ? ', noch nicht gemeldet' : '') . '</div></div>';
            }
        }
        $o .= '</section>';
    }
    $o .= '</div>';

    $o .= '<h2>Gerade verliehen <span class="n">' . count($d['active']) . '</span></h2>';
    $o .= $d['active'] ? zhl_tafel_table($d['active'], 'active') : '<p class="empty">Gerade ist nichts verliehen.</p>';

    if ($d['overdue']) {
        $o .= '<h2>Abgelaufen, Rückgabe nicht erfasst <span class="n">' . count($d['overdue']) . '</span></h2>'
            . '<p class="hint">Buchungen der letzten ' . ZHL_TAFEL_OVERDUE_DAYS . ' Tage, bei denen weder eine Rückgabe bestätigt noch etwas am Ablageort gemeldet ist.</p>'
            . zhl_tafel_table($d['overdue'], 'overdue');
    }

    $o .= '<h2>Nächste Ausgaben <span class="n">' . count($d['upcoming']) . '</span></h2>';
    $o .= $d['upcoming'] ? zhl_tafel_table($d['upcoming'], 'upcoming') : '<p class="empty">In den nächsten ' . ZHL_TAFEL_AHEAD_DAYS . ' Tagen beginnt keine Ausleihe.</p>';
    return $o;
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Medien">
<meta name="theme-color" content="#009260">
<title>Medienausleihe: Übersicht</title>
<style>
  :root { --g:#009260; --g2:#e6f4ee; --ink:#1a1a1a; --mut:#5f6b66; --line:#dfe7e3; --amber:#b25e00; --amberbg:#fff3e0; }
  * { box-sizing: border-box; }
  html { -webkit-text-size-adjust: 100%; }
  body { margin:0; background:#f4f7f5; color:var(--ink); font: 16px/1.35 -apple-system, "Source Sans 3", system-ui, Arial, sans-serif; }
  header { position:sticky; top:0; z-index:2; display:flex; justify-content:space-between; align-items:center; gap:12px;
           background:var(--g); color:#fff; padding: calc(10px + env(safe-area-inset-top)) 20px 10px; }
  header h1 { font-size:20px; margin:0; font-weight:600; }
  #conn { font-size:14px; opacity:.9; }
  #conn.off { background:#fff; color:var(--amber); padding:3px 10px; border-radius:12px; opacity:1; font-weight:600; }
  main { padding: 6px 20px 40px; max-width: 1400px; margin: 0 auto; }
  .stand { color:var(--mut); font-size:14px; margin:10px 0 0; }
  h2 { font-size:19px; margin:22px 0 10px; font-weight:600; }
  h2 .n { display:inline-block; min-width:28px; text-align:center; background:var(--g2); color:var(--g); border-radius:12px; padding:0 8px; font-size:15px; }
  .locs { display:grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap:14px; }
  .loc { background:#fff; border:1px solid var(--line); border-radius:12px; padding:14px 16px; }
  .loc-head { display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; }
  .loc h3 { font-size:18px; margin:0; }
  .count { font-size:14px; color:var(--mut); }
  .count.on { background:var(--g); color:#fff; border-radius:12px; padding:2px 10px; font-weight:600; }
  .item { border-top:1px solid var(--line); padding:8px 0; }
  .item.ann { opacity:.95; }
  .sub { margin-top:10px; font-size:14px; font-weight:600; color:var(--mut); }
  .empty { color:var(--mut); margin:6px 0; }
  .hint { color:var(--mut); font-size:14px; margin:-4px 0 8px; }
  table.loans { width:100%; border-collapse:separate; border-spacing:0; background:#fff; border:1px solid var(--line); border-radius:12px; overflow:hidden; }
  .loans th { text-align:left; font-size:13px; color:var(--mut); font-weight:600; padding:9px 12px; background:#fafcfb; border-bottom:1px solid var(--line); }
  .loans td { vertical-align:top; padding:10px 12px; border-bottom:1px solid var(--line); }
  .loans tr:last-child td { border-bottom:0; }
  .loans th:nth-child(1) { width:30%; }
  .dev { font-weight:600; }
  .who { font-weight:600; }
  .when { white-space:nowrap; }
  .note { font-size:14px; color:var(--mut); }
  .warn { color:var(--amber); }
  .badges { margin-top:4px; display:flex; flex-wrap:wrap; gap:4px; }
  .badge { font-size:12.5px; border-radius:10px; padding:1px 8px; font-weight:600; white-space:nowrap; }
  .badge.grey { background:#eef1ef; color:var(--mut); }
  .badge.amber { background:var(--amberbg); color:var(--amber); }
  .badge.green { background:var(--g2); color:var(--g); }
  @media (max-width: 760px) {
    .loans thead { display:none; }
    .loans, .loans tbody, .loans tr, .loans td { display:block; width:100%; }
    .loans tr { border-bottom:1px solid var(--line); padding:6px 0; }
    .loans td { border:0; padding:4px 12px; display:grid; grid-template-columns: 90px 1fr; gap:8px; }
    .loans td::before { content: attr(data-h); font-size:13px; color:var(--mut); }
  }
</style>
</head>
<body>
<header>
  <h1>Medienausleihe · Übersicht</h1>
  <span id="conn">aktualisiert sich jede Minute</span>
</header>
<main id="board"><?= $html ?></main>
<script nonce="<?= zhl_tafel_e($nonce) ?>">
(function () {
  var board = document.getElementById('board');
  var conn = document.getElementById('conn');
  var url = new URL(window.location.href);
  url.searchParams.set('part', '1');
  var loadedAt = Date.now();
  var failedSince = null;
  var revoked = false;
  var seq = 0;      // jüngste gestartete Abfrage
  var applied = 0;  // jüngste ausgewertete Antwort (Erfolg oder Fehler); ältere werden verworfen

  function hhmm(d) { return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }

  function tick() {
    if (revoked) { return; }
    var mine = ++seq;
    if (Date.now() - loadedAt > <?= ZHL_TAFEL_FULL_RELOAD_MS ?> && failedSince === null) {
      window.location.reload();
      return;
    }
    fetch(url.toString(), { cache: 'no-store', credentials: 'omit' }).then(function (r) {
      if (revoked) { return null; }
      if (r.status === 404) {
        revoked = true;
        // Abgeschaltet (z. B. iPad verloren): keine Namen mehr stehen lassen.
        board.innerHTML = '<p class="empty" style="margin-top:24px">Dieser Link wurde abgeschaltet. Einen neuen gibt es in der Ablageort-Verwaltung.</p>';
        conn.textContent = 'Link abgeschaltet';
        conn.className = 'off';
        clearInterval(timer);
        return null;
      }
      if (!r.ok) { throw new Error(String(r.status)); }
      return r.text();
    }).then(function (html) {
      // Nach einer 404 nie wieder Daten zeigen, und ältere Antworten nie über neuere legen.
      if (revoked || html === null || html === undefined || mine < applied) { return; }
      applied = mine;
      board.innerHTML = html;
      failedSince = null;
      conn.textContent = 'aktualisiert sich jede Minute';
      conn.className = '';
    }).catch(function () {
      if (revoked || mine < applied) { return; }
      applied = mine;
      if (failedSince === null) { failedSince = new Date(); }
      conn.textContent = 'keine Verbindung seit ' + hhmm(failedSince) + ', Anzeige veraltet';
      conn.className = 'off';
    });
  }
  var timer = setInterval(tick, <?= ZHL_TAFEL_REFRESH_MS ?>);

  // Bildschirm wach halten, solange die Seite sichtbar ist (Safari ab iPadOS 16.4).
  function wake() {
    if ('wakeLock' in navigator) { navigator.wakeLock.request('screen').catch(function () {}); }
  }
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') { wake(); tick(); }
  });
  document.addEventListener('click', wake);
  wake();
})();
</script>
</body>
</html>
