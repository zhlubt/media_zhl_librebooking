<?php
/**
 * ZHL Rückgabe am Ablageort: öffentliche QR-Seite, OHNE Konto (Migration 040, Paul 2026-12-06).
 *
 * Aufruf vom orts-eigenen QR: zhl-return-drop.php?loc=<qr_token>
 *
 * Die Person kreuzt die abgelegten Geräte an (Liste der gerade verliehenen Geräte, die an diesen
 * Ort dürfen; nur Gerätenamen, keine Buchungsdaten) oder beschreibt sie im Freitext, macht ein oder
 * mehrere Fotos und gibt optional ihre Uni-Adresse für den Abgabe-Beleg an. Ist sie eingeloggt,
 * sind ihre eigenen Geräte vorausgewählt und die Abgabe hängt an ihrem Konto.
 *
 * Danach: Vorgang in zhl_self_return_batch, Mail an das Team, Beleg an die Adresse. Die Buchung
 * bleibt offen, bis das Team auf der Seite „Rückgaben" prüft und bestätigt.
 *
 * Schutz der öffentlichen Seite: nur gültiger QR-Token, Honeypot, Mengenbegrenzung je Absender und
 * insgesamt, Beleg nur an Uni-Adressen, Fotos privat abgelegt und per MIME geprüft.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'lib/Common/namespace.php');
require_once(ROOT_DIR . 'lib/Config/namespace.php');
require_once(ROOT_DIR . 'lib/Database/namespace.php');
require_once(ROOT_DIR . 'lib/Server/namespace.php');
require_once(ROOT_DIR . 'lib/Email/namespace.php');
require_once(__DIR__ . '/zhl-return-lib.php');
require_once(__DIR__ . '/zhl-return-mail-lib.php');

ExceptionHandler::SetExceptionHandler(new WebExceptionHandler(function () {
    http_response_code(500);
    echo 'Es ist ein Fehler aufgetreten. Bitte später erneut versuchen oder dem ZHL-Team Bescheid geben.';
}));

if (!headers_sent()) {
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex');
}

$h = fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
$fail = function (string $msg) use ($isAjax): ?string {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    return $msg;
};

// --- Standort -------------------------------------------------------------------------------------
$loc = (string)($_REQUEST['loc'] ?? '');
$location = $loc !== '' ? zhl_return_location_by_qr($loc) : null;

// --- Optional eingeloggt --------------------------------------------------------------------------
$session = ServiceLocator::GetServer()->GetUserSession();
$userId = 0;
$userEmail = '';
$userName = '';
if ($session->IsLoggedIn()) {
    $userId = (int)$session->UserId;
    $userEmail = (string)($session->Email ?? '');
    $userName = trim((string)($session->FirstName ?? '') . ' ' . (string)($session->LastName ?? ''));
}

$error = null;
$form = ['devices' => [], 'device_text' => '', 'note' => '', 'receipt_email' => $userEmail];

// --- Absenden -------------------------------------------------------------------------------------
if ($location !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $error = $fail('Die Fotos waren zusammen zu groß. Bitte weniger oder kleinere Fotos wählen.');
    } else {
        $form['devices'] = array_map('intval', is_array($_POST['devices'] ?? null) ? $_POST['devices'] : []);
        $form['device_text'] = mb_substr(trim((string)($_POST['device_text'] ?? '')), 0, 500);
        $form['note'] = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        $form['receipt_email'] = trim((string)($_POST['receipt_email'] ?? ''));

        // Eingeloggt zählt nur mit gültigem Sitzungs-Token, sonst als anonyme Abgabe behandeln.
        if ($userId > 0 && !hash_equals((string)$session->CSRFToken, (string)($_POST['csrf'] ?? ''))) {
            $userId = 0;
        }
        $photos = array_slice(zhl_return_normalize_files($_FILES['photos'] ?? null), 0, ZHL_RETURN_MAX_PHOTOS);
        $ipHash = zhl_return_client_ip_hash();

        if (trim((string)($_POST['website'] ?? '')) !== '') {
            $error = $fail('Die Abgabe konnte nicht gespeichert werden.'); // Honeypot
        } elseif (!zhl_return_rate_ok($ipHash)) {
            $error = $fail('Gerade sind sehr viele Abgaben eingegangen. Bitte in ein paar Minuten erneut versuchen oder dem ZHL-Team Bescheid geben.');
        } elseif (empty($form['devices']) && $form['device_text'] === '') {
            $error = $fail('Bitte kreuzen Sie an, was Sie abgelegt haben, oder beschreiben Sie es unter „Sonstiges".');
        } elseif (empty($photos)) {
            $error = $fail('Bitte machen Sie mindestens ein Foto der abgelegten Medien.');
        } elseif ($form['receipt_email'] !== '' && !zhl_return_receipt_email_ok($form['receipt_email'])) {
            $error = $fail('Für den Beleg bitte eine Uni-Adresse angeben (@uni-bayreuth.de oder @myubt.de), oder das Feld leer lassen.');
        } else {
            $stored = [];
            foreach ($photos as $f) {
                $res = zhl_return_store_photo($f);
                if (!$res['ok']) {
                    zhl_return_discard_photos($stored);
                    $error = $fail((string)$res['error']);
                    break;
                }
                $stored[] = (string)$res['path'];
            }
            if ($error === null) {
                $receipt = null;
                $batchId = 0;
                try {
                    $receipt = $form['receipt_email'] !== '' && zhl_return_receipt_rate_ok($form['receipt_email'])
                        ? $form['receipt_email'] : null;
                    $batchId = zhl_return_create_batch(
                        (int)$location['id'],
                        $userId,
                        $receipt,
                        $form['devices'],
                        $form['device_text'],
                        $form['note'],
                        $stored,
                        $ipHash
                    );
                } catch (Throwable $e) {
                    Log::Error('zhl-return-drop: %s', $e);
                    $batchId = 0;
                }
                if ($batchId <= 0) {
                    zhl_return_discard_photos($stored);
                    $error = $fail('Die Abgabe konnte nicht gespeichert werden. Bitte wählen Sie die Geräte erneut aus oder beschreiben Sie sie unter „Sonstiges".');
                } else {
                    zhl_return_notify_team($batchId);
                    if ($receipt !== null) {
                        zhl_return_send_receipt($batchId);
                    }
                    $target = 'zhl-return-drop.php?loc=' . rawurlencode((string)$location['qr_token'])
                        . '&ok=' . $batchId . ($receipt !== null ? '&m=1' : '');
                    if ($isAjax) {
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode(['ok' => true, 'redirect' => $target]);
                        exit;
                    }
                    header('Location: ' . $target, true, 303);
                    exit;
                }
            }
        }
    }
}

// --- Danke-Seite (nach Weiterleitung) ------------------------------------------------------------
$done = null;
if ($location !== null && isset($_GET['ok'])) {
    $b = zhl_return_batch_get((int)$_GET['ok']);
    // Nur frische Abgaben dieses Orts anzeigen (keine Auskunft über alte Vorgänge).
    if ($b !== null && (int)$b['location_id'] === (int)$location['id']
        && strtotime((string)$b['created_at'] . ' UTC') > time() - 3600) {
        $done = ['id' => (int)$b['id'], 'label' => (string)$location['label'], 'mail' => !empty($_GET['m'])];
    }
}

$devices = ($location !== null && $done === null) ? zhl_return_droppable_devices((int)$location['id'], $userId) : [];
$here = array_values(array_filter($devices, static fn(array $d): bool => $d['location_allowed']));
$elsewhere = array_values(array_filter($devices, static fn(array $d): bool => !$d['location_allowed']));
$selected = array_flip($form['devices']);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$loginUrl = zhl_return_base_url() . 'index.php';
if ($location !== null) {
    $loginUrl .= '?redirect=' . rawurlencode('zhl-return-drop.php?loc=' . (string)$location['qr_token']);
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Medien zurückgeben: ZHL Medienausleihe</title>
    <link rel="stylesheet" href="assets/vendor/bootstrap/5.3.3/css/bootstrap.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/1.11.3/css/bootstrap-icons.min.css">
    <link rel="stylesheet" href="css/zhl-theme.css">
    <style>
        body { background:#f6f8f7; }
        .wrap { max-width: 620px; }
        .btn-zhl { background:#009260; border-color:#009260; color:#fff; }
        .btn-zhl:hover, .btn-zhl:focus { background:#007a50; border-color:#007a50; color:#fff; }
        .step { display:flex; gap:10px; align-items:baseline; margin:22px 0 8px; }
        .step .num { flex:none; width:26px; height:26px; border-radius:50%; background:#009260; color:#fff;
                     font-weight:600; display:inline-flex; align-items:center; justify-content:center; font-size:.9rem; }
        .step h2 { font-size:1.05rem; margin:0; }
        .dev { display:flex; gap:10px; align-items:center; border:1px solid #e3eae6; border-radius:10px;
               padding:10px 12px; margin-bottom:8px; background:#fff; cursor:pointer; }
        .dev.own { border-color:#9fd4bd; background:#f2fbf6; }
        .dev.off { opacity:.6; cursor:default; }
        .thumbs { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
        .thumb { position:relative; width:96px; height:96px; border-radius:8px; overflow:hidden; border:1px solid #d5ddd9; }
        .thumb img { width:100%; height:100%; object-fit:cover; }
        .thumb button { position:absolute; top:3px; right:3px; border:0; border-radius:50%; width:24px; height:24px;
                        background:rgba(0,0,0,.6); color:#fff; line-height:1; padding:0; }
        .hp { position:absolute; left:-5000px; width:1px; height:1px; overflow:hidden; }
    </style>
</head>
<body>
<div class="container wrap py-4">
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <h1 class="h4 mb-1"><i class="bi bi-box-arrow-in-down text-success"></i> Medien zurückgeben</h1>

      <?php if ($location === null): ?>
        <div class="alert alert-danger mt-3"><i class="bi bi-x-circle"></i> Dieser QR-Code ist ungültig oder der Ablageort ist nicht aktiv.</div>
        <p class="text-muted small mb-0">Bitte geben Sie dem ZHL-Medienteam Bescheid (zhlmedien@uni-bayreuth.de).</p>

      <?php elseif ($done !== null): ?>
        <div class="alert alert-success mt-3">
          <i class="bi bi-check-circle"></i> <strong>Vielen Dank!</strong> Ihre Abgabe am <?= $h($done['label']) ?> ist gemeldet.
          <div class="mt-1">Abgabe-Nr. <strong><?= (int)$done['id'] ?></strong></div>
        </div>
        <?php if ($done['mail']): ?>
          <p class="mb-2"><i class="bi bi-envelope-check text-success"></i> Den Abgabe-Beleg mit Foto haben wir an Ihre E-Mail-Adresse geschickt.</p>
        <?php else: ?>
          <p class="mb-2 text-muted">Tipp: Machen Sie ein Bildschirmfoto dieser Seite als Nachweis.</p>
        <?php endif; ?>
        <p class="text-muted small mb-0">
          Das ZHL-Medienteam ist informiert, prüft die Abgabe und räumt alles zurück. Danach bekommt das Konto,
          das die Geräte ausgeliehen hat, eine Bestätigung, und die Ausleihe ist abgeschlossen.
        </p>

      <?php else: ?>
        <p class="text-muted mb-2">Ablageort: <strong><?= $h((string)$location['label']) ?></strong> · kein Konto nötig</p>
        <?php if (($location['note'] ?? '') !== ''): ?>
          <div class="alert alert-light border small mb-2"><i class="bi bi-info-circle text-success"></i> <?= $h((string)$location['note']) ?></div>
        <?php endif; ?>

        <div id="errBox" class="alert alert-danger" <?= $error === null ? 'style="display:none"' : '' ?>>
          <i class="bi bi-exclamation-triangle"></i> <span id="errText"><?= $h($error) ?></span>
        </div>

        <form method="post" enctype="multipart/form-data" id="dropForm" novalidate>
          <input type="hidden" name="loc" value="<?= $h((string)$location['qr_token']) ?>">
          <?php if ($userId > 0): ?><input type="hidden" name="csrf" value="<?= $h((string)$session->CSRFToken) ?>"><?php endif; ?>
          <div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

          <div class="step"><span class="num">1</span><h2>Was haben Sie abgelegt?</h2></div>
          <?php if ($userId > 0): ?>
            <p class="small text-muted mb-2">Angemeldet als <?= $h($userName !== '' ? $userName : $userEmail) ?>. Ihre ausgeliehenen Geräte sind schon ausgewählt.</p>
          <?php else: ?>
            <p class="small text-muted mb-2">Bitte alles ankreuzen, was Sie gerade hingelegt haben.
              <a href="<?= $h($loginUrl) ?>">Mit ZHL-Konto anmelden</a>, dann sind Ihre Geräte schon ausgewählt (freiwillig).</p>
          <?php endif; ?>

          <?php if (count($here) > 8): ?>
            <input type="search" class="form-control form-control-sm mb-2" id="devFilter" placeholder="Gerät suchen, z. B. Mic">
          <?php endif; ?>
          <div id="devList">
            <?php foreach ($here as $d):
                $checked = $isPost ? isset($selected[$d['resource_id']]) : $d['own'];
            ?>
              <label class="dev <?= $d['own'] ? 'own' : '' ?>" data-name="<?= $h(mb_strtolower($d['resource_name'])) ?>">
                <input class="form-check-input m-0" type="checkbox" name="devices[]" value="<?= (int)$d['resource_id'] ?>" <?= $checked ? 'checked' : '' ?>>
                <span><?= $h($d['resource_name']) ?><?php if ($d['own']): ?> <span class="badge text-bg-success">Ihre Ausleihe</span><?php endif; ?></span>
              </label>
            <?php endforeach; ?>
            <?php if (empty($here)): ?>
              <p class="small text-muted">Für diesen Ort sind gerade keine verliehenen Geräte bekannt. Bitte beschreiben Sie unten, was Sie abgelegt haben.</p>
            <?php endif; ?>
          </div>
          <?php if (!empty($elsewhere)): ?>
            <details class="mb-2">
              <summary class="small text-muted">Gerät nicht dabei? Diese Geräte gehören an einen anderen Ort</summary>
              <?php foreach ($elsewhere as $d): ?>
                <div class="dev off mt-2">
                  <i class="bi bi-signpost-split text-warning"></i>
                  <span><?= $h($d['resource_name']) ?><br><span class="small text-muted">Bitte ablegen:
                    <?= $h($d['erlaubte_orte'] !== '' ? $d['erlaubte_orte'] : 'persönlich beim ZHL-Team') ?>, und dort den QR-Code scannen.</span></span>
                </div>
              <?php endforeach; ?>
            </details>
          <?php endif; ?>
          <label class="form-label small mt-2 mb-1" for="deviceText">Sonstiges oder weiß nicht genau (optional)</label>
          <textarea class="form-control" id="deviceText" name="device_text" rows="2" maxlength="500"
                    placeholder="z. B. Stativ und zwei Akkus, Name des Geräts unbekannt"><?= $h($form['device_text']) ?></textarea>

          <div class="step"><span class="num">2</span><h2>Fotos der Ablage</h2></div>
          <p class="small text-muted mb-2">Mindestens ein Foto, auf dem alles zu sehen ist. Gern mehrere (bis zu <?= ZHL_RETURN_MAX_PHOTOS ?>).</p>
          <input class="form-control" type="file" name="photos[]" id="photoInput" accept="image/*" multiple>
          <button type="button" class="btn btn-outline-success w-100" id="addPhoto" style="display:none">
            <i class="bi bi-camera"></i> Foto aufnehmen oder auswählen
          </button>
          <div class="thumbs" id="thumbs"></div>

          <div class="step"><span class="num">3</span><h2>Beleg per E-Mail (optional)</h2></div>
          <input class="form-control" type="email" name="receipt_email" id="receiptEmail" inputmode="email" autocomplete="email"
                 value="<?= $h($form['receipt_email']) ?>" placeholder="name@uni-bayreuth.de">
          <div class="form-text">Nur Uni-Adressen (@uni-bayreuth.de, @myubt.de). Sie bekommen dann einen Abgabe-Beleg mit Foto.</div>

          <label class="form-label small mt-3 mb-1" for="note">Hinweis an das Team (optional)</label>
          <textarea class="form-control" id="note" name="note" rows="2" maxlength="500"
                    placeholder="z. B. Akku fast leer, Kabel fehlt"><?= $h($form['note']) ?></textarea>

          <button class="btn btn-zhl btn-lg w-100 mt-4" type="submit" id="submitBtn">
            <i class="bi bi-check2-circle"></i> Abgabe melden
          </button>
          <p class="small text-muted text-center mt-2 mb-0">Das ZHL-Medienteam wird sofort informiert.</p>
        </form>

        <script>
        (function () {
          var MAX = <?= ZHL_RETURN_MAX_PHOTOS ?>;
          var MAX_EDGE = 1800;
          var form = document.getElementById('dropForm');
          var input = document.getElementById('photoInput');
          var addBtn = document.getElementById('addPhoto');
          var thumbs = document.getElementById('thumbs');
          var errBox = document.getElementById('errBox');
          var errText = document.getElementById('errText');
          var submitBtn = document.getElementById('submitBtn');
          var files = [];

          function showError(msg) {
            errText.textContent = msg;
            errBox.style.display = '';
            errBox.scrollIntoView({behavior: 'smooth', block: 'center'});
          }

          // Mit JavaScript: eigene Fotoliste (mehrfach hinzufügen, Vorschau, entfernen).
          // Ohne JavaScript bleibt das normale Dateifeld und das Formular funktioniert trotzdem.
          if (window.FormData && window.fetch) {
            input.style.display = 'none';
            input.removeAttribute('name');
            addBtn.style.display = '';
            addBtn.addEventListener('click', function () { input.click(); });
            input.addEventListener('change', function () {
              for (var i = 0; i < input.files.length && files.length < MAX; i++) {
                files.push(input.files[i]);
              }
              input.value = '';
              render();
            });

            form.addEventListener('submit', function (ev) {
              ev.preventDefault();
              errBox.style.display = 'none';
              var anyDevice = form.querySelector('input[name="devices[]"]:checked');
              if (!anyDevice && document.getElementById('deviceText').value.trim() === '') {
                showError('Bitte kreuzen Sie an, was Sie abgelegt haben, oder beschreiben Sie es unter „Sonstiges".');
                return;
              }
              if (files.length === 0) {
                showError('Bitte machen Sie mindestens ein Foto der abgelegten Medien.');
                return;
              }
              submitBtn.disabled = true;
              submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Wird hochgeladen …';
              var fd = new FormData(form);
              Promise.all(files.map(shrink)).then(function (blobs) {
                blobs.forEach(function (b, i) { fd.append('photos[]', b, 'foto-' + (i + 1) + '.jpg'); });
                return fetch(form.action || location.href, {
                  method: 'POST', body: fd, credentials: 'same-origin',
                  headers: {'X-Requested-With': 'fetch'}
                });
              }).then(function (r) { return r.json(); }).then(function (res) {
                if (res.ok && res.redirect) { location.href = res.redirect; return; }
                throw new Error(res.error || 'Die Abgabe konnte nicht gespeichert werden.');
              }).catch(function (e) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="bi bi-check2-circle"></i> Abgabe melden';
                showError(e && e.message && e.message.indexOf('JSON') === -1 ? e.message
                  : 'Die Übertragung hat nicht geklappt. Bitte prüfen Sie die Verbindung und versuchen Sie es erneut.');
              });
            });
          }

          function render() {
            thumbs.innerHTML = '';
            files.forEach(function (f, i) {
              var div = document.createElement('div');
              div.className = 'thumb';
              var img = document.createElement('img');
              img.src = URL.createObjectURL(f);
              img.alt = 'Foto ' + (i + 1);
              var del = document.createElement('button');
              del.type = 'button';
              del.setAttribute('aria-label', 'Foto entfernen');
              del.textContent = '×';
              del.addEventListener('click', function () { files.splice(i, 1); render(); });
              div.appendChild(img);
              div.appendChild(del);
              thumbs.appendChild(div);
            });
            addBtn.innerHTML = files.length >= MAX
              ? 'Höchstzahl erreicht'
              : '<i class="bi bi-camera"></i> ' + (files.length ? 'Weiteres Foto hinzufügen' : 'Foto aufnehmen oder auswählen');
            addBtn.disabled = files.length >= MAX;
          }

          // Fotos vor dem Hochladen verkleinern (spart Datenvolumen; wandelt HEIC in JPEG, wo der
          // Browser es lesen kann). Klappt das nicht, geht das Original hoch.
          function shrink(file) {
            return new Promise(function (resolve) {
              var img = new Image();
              var url = URL.createObjectURL(file);
              img.onload = function () {
                var scale = Math.min(1, MAX_EDGE / Math.max(img.naturalWidth, img.naturalHeight));
                var c = document.createElement('canvas');
                c.width = Math.round(img.naturalWidth * scale);
                c.height = Math.round(img.naturalHeight * scale);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(function (b) { resolve(b || file); }, 'image/jpeg', 0.82);
              };
              img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
              img.src = url;
            });
          }

          var filter = document.getElementById('devFilter');
          if (filter) {
            filter.addEventListener('input', function () {
              var q = filter.value.trim().toLowerCase();
              document.querySelectorAll('#devList .dev').forEach(function (el) {
                el.style.display = !q || el.getAttribute('data-name').indexOf(q) !== -1 ? '' : 'none';
              });
            });
          }
        })();
        </script>
      <?php endif; ?>
    </div>
  </div>
  <p class="text-center text-muted small mt-3">Medienausleihe des ZHL · Universität Bayreuth</p>
</div>
</body>
</html>
