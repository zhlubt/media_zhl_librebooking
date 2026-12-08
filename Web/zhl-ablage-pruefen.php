<?php
/**
 * ZHL Rückgabe am Ablageort: Prüfseite fürs Team (Migration 040, Paul 2026-12-06).
 *
 * Aufruf: zhl-ablage-pruefen.php?id=<Vorgang> (verlinkt aus „Rückgaben", Team-Mail, Erinnerung).
 *
 * Das Team sieht Fotos, Angaben und je Gerät die vermutete Buchung, entscheidet je Gerät
 * (da und vollständig / fehlt oder unvollständig / nicht abgelegt), kann die Buchung umhängen und
 * Geräte aus dem Freitext ergänzen, und bestätigt „alles da" und „alles zurückgeräumt".
 * Sind alle Geräte einer Buchung zurück, wird sie geschlossen und die ausleihende Person bekommt
 * eine Bestätigung. Fehlt etwas, bleibt der Vorgang als „teilweise" offen und die Person erfährt,
 * was fehlt. Verwerfen (Test, Irrtum) lässt alle Buchungen unverändert.
 *
 * Nur fürs ZHL-Team (Admin-Rollen). SecurePage + CSRF.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(ROOT_DIR . 'Pages/ZhlChrome.php');
require_once(__DIR__ . '/zhl-return-lib.php');
require_once(__DIR__ . '/zhl-return-mail-lib.php');
require_once(__DIR__ . '/zhl-audit-lib.php');

class ZhlAblagePruefenPage extends SecurePage
{
    use ZhlChrome;

    public function __construct()
    {
        parent::__construct('');
    }

    public function PageLoad()
    {
        $session = $this->server->GetUserSession();
        if (!($session->IsAdmin || $session->IsResourceAdmin || $session->IsScheduleAdmin || $session->IsGroupAdmin)) {
            http_response_code(403);
            echo 'Nur für das ZHL-Team (Admin).';
            return;
        }

        $batchId = (int)$this->GetQuerystring('id');
        $batch = zhl_return_batch_get($batchId);
        if ($batch === null) {
            http_response_code(404);
            echo 'Abgabe nicht gefunden.';
            return;
        }

        $checkerName = trim((string)$session->FirstName . ' ' . (string)$session->LastName);
        $flash = null;
        $error = null;
        $result = null;

        if ($this->IsPost()) {
            $this->EnforceCSRFCheck();
            $action = (string)$this->GetForm('action');
            if ($action === 'confirm') {
                [$error, $result] = $this->handleConfirm($batchId, $session, $checkerName);
            } elseif ($action === 'cancel') {
                $reason = trim((string)$this->GetForm('reason'));
                if ($reason === '') {
                    $error = 'Bitte einen Grund angeben, warum die Abgabe verworfen wird.';
                } elseif (zhl_return_batch_cancel($batchId, (int)$session->UserId, $checkerName, $reason)) {
                    $flash = 'Abgabe verworfen. Buchungen wurden nicht verändert.';
                    zhl_audit_log(array_merge(zhl_audit_actor($session), [
                        'action' => 'self_return.cancelled', 'entity_type' => 'self_return_batch',
                        'entity_id' => (string)$batchId, 'detail' => ['reason' => $reason],
                    ]));
                } else {
                    $error = 'Verwerfen fehlgeschlagen (bereits abgeschlossen?).';
                }
            }
            $batch = zhl_return_batch_get($batchId) ?? $batch;
        }

        $this->render($batch, $session, $flash, $error, $result);
    }

    /** @return array{0:?string,1:?array} [Fehler, Ergebnis] */
    private function handleConfirm(int $batchId, $session, string $checkerName): array
    {
        if (!$this->GetForm('chk_all') || !$this->GetForm('chk_away')) {
            return ['Bitte beide Punkte abhaken: alles geprüft und alles zurückgeräumt.', null];
        }
        $states = (array)$this->GetForm('state');
        $refs = (array)$this->GetForm('ref');
        $notes = (array)$this->GetForm('rnote');
        $decisions = [];
        foreach ($states as $rowId => $state) {
            $decisions[(int)$rowId] = [
                'state' => (string)$state,
                'ref' => (string)($refs[$rowId] ?? ''),
                'note' => (string)($notes[$rowId] ?? ''),
            ];
        }
        $added = [];
        foreach ((array)$this->GetForm('add') as $val) {
            [$rid, $ref] = array_pad(explode('|', (string)$val, 2), 2, '');
            if ((int)$rid > 0) {
                $added[] = ['resource_id' => (int)$rid, 'ref' => $ref];
            }
        }
        $res = zhl_return_batch_confirm($batchId, $decisions, $added, (int)$session->UserId, $checkerName,
            trim((string)$this->GetForm('check_note')));
        if (!$res['ok']) {
            return [$res['error'] ?? 'Speichern fehlgeschlagen.', null];
        }
        zhl_return_mail_owners($batchId, $res['refs']);
        zhl_audit_log(array_merge(zhl_audit_actor($session), [
            'action' => 'self_return.checked', 'entity_type' => 'self_return_batch',
            'entity_id' => (string)$batchId,
            'detail' => ['status' => $res['status'], 'refs' => $res['refs']],
        ]));
        return [null, $res];
    }

    private function render(array $batch, $session, ?string $flash, ?string $error, ?array $result): void
    {
        $h = fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $batchId = (int)$batch['id'];
        $rows = zhl_return_batch_rows($batchId);
        $photos = zhl_return_batch_photos($batchId);
        $isOpen = in_array($batch['status'], ZHL_RETURN_OPEN_STATES, true);
        $statusLabel = [
            'open' => ['Offen', 'text-bg-warning'],
            'partial' => ['Teilweise, fehlt noch etwas', 'text-bg-warning'],
            'confirmed' => ['Bestätigt', 'text-bg-success'],
            'cancelled' => ['Verworfen', 'text-bg-secondary'],
        ][$batch['status']] ?? [$batch['status'], 'text-bg-secondary'];
        $rowLabel = [
            'reported' => ['offen', 'text-bg-warning'],
            'missing' => ['fehlt', 'text-bg-danger'],
            'confirmed' => ['zurück', 'text-bg-success'],
            'cancelled' => ['nicht abgelegt', 'text-bg-secondary'],
        ];
        $inBatch = [];
        foreach ($rows as $r) {
            if ($r['status'] !== 'cancelled') {
                $inBatch[(int)$r['resource_id']] = true;
            }
        }
        // Für „Zusätzlich gefunden": alle offenen Ausleihen, Geräte des Vorgangs ausgenommen.
        $extra = $isOpen ? array_values(array_filter(zhl_return_open_loans(),
            static fn(array $l): bool => !isset($inBatch[(int)$l['resource_id']]))) : [];
        $loanLabel = static function (?array $l): string {
            if ($l === null) {
                return '';
            }
            $title = trim((string)($l['title'] ?? ''));
            return ($l['owner_name'] !== '' ? $l['owner_name'] : 'unbekannt')
                . ($title !== '' ? ' · ' . $title : '')
                . ' · bis ' . zhl_return_fmt_local((string)$l['end_date'], 'd.m.');
        };
        $csrf = (string)$session->CSRFToken;
        ?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Abgabe Nr. <?= $batchId ?> prüfen: ZHL Medienausleihe</title>
    <link rel="stylesheet" href="assets/vendor/bootstrap/5.3.3/css/bootstrap.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/1.11.3/css/bootstrap-icons.min.css">
    <link rel="stylesheet" href="css/zhl-theme.css">
    <style>
        body { background:#f6f8f7; }
        .zhl-wrap { max-width: 860px; }
        .btn-zhl { background:#009260; border-color:#009260; color:#fff; }
        .btn-zhl:hover { background:#007a50; border-color:#007a50; color:#fff; }
        .photos { display:flex; flex-wrap:wrap; gap:10px; }
        .photos a img { width:180px; height:180px; object-fit:cover; border-radius:10px; border:1px solid #d5ddd9; }
        .row-card { border:1px solid #e3eae6; border-radius:10px; padding:12px 14px; margin-bottom:10px; background:#fff; }
    </style>
</head>
<body>
<div class="container zhl-wrap py-4">
  <div class="mb-3"><a href="zhl-medienmanager.php" class="text-decoration-none"><i class="bi bi-arrow-left"></i> Rückgaben</a></div>
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <div class="d-flex justify-content-between align-items-start gap-2">
        <h1 class="h4 mb-1"><i class="bi bi-box-arrow-in-down text-success"></i> Abgabe Nr. <?= $batchId ?></h1>
        <span class="badge <?= $statusLabel[1] ?> fs-6"><?= $h($statusLabel[0]) ?></span>
      </div>
      <p class="text-muted mb-3">
        <strong><?= $h((string)$batch['location_label']) ?></strong> ·
        abgegeben <?= $h(zhl_return_fmt_local((string)$batch['reported_at'])) ?> Uhr ·
        <?php if ((int)($batch['user_id'] ?? 0) > 0): ?>
          mit Konto <?= $h(trim(($batch['fname'] ?? '') . ' ' . ($batch['lname'] ?? ''))) ?>
        <?php elseif (($batch['receipt_email'] ?? '') !== ''): ?>
          ohne Konto, Beleg an <?= $h((string)$batch['receipt_email']) ?>
        <?php else: ?>
          ohne Konto, ohne E-Mail
        <?php endif; ?>
      </p>

      <?php if ($flash !== null): ?><div class="alert alert-success"><?= $h($flash) ?></div><?php endif; ?>
      <?php if ($error !== null): ?><div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <?= $h($error) ?></div><?php endif; ?>
      <?php if ($result !== null): ?>
        <div class="alert alert-success">
          <i class="bi bi-check-circle"></i> Gespeichert.
          <?php $closed = array_keys(array_filter($result['refs'], static fn(array $i): bool => !empty($i['closed']))); ?>
          <?php if (!empty($closed)): ?>
            <?= count($closed) ?> Buchung<?= count($closed) === 1 ? '' : 'en' ?> abgeschlossen, die ausleihende Person ist informiert, die Geräte sind wieder buchbar.
          <?php endif; ?>
          <?php if ($result['status'] === 'partial'): ?>
            Es fehlt noch etwas; der Vorgang bleibt auf der Seite „Rückgaben" sichtbar.
          <?php endif; ?>
          <div class="mt-2"><a class="btn btn-sm btn-outline-success" href="zhl-medienmanager.php">Zurück zu Rückgaben</a></div>
        </div>
      <?php endif; ?>

      <h2 class="h6 mt-2">Fotos (<?= count($photos) ?>)</h2>
      <div class="photos mb-3">
        <?php foreach ($photos as $p): ?>
          <a href="zhl-return-photo.php?photo=<?= (int)$p['id'] ?>" target="_blank" rel="noopener">
            <img src="zhl-return-photo.php?photo=<?= (int)$p['id'] ?>" alt="Foto der Abgabe" loading="lazy">
          </a>
        <?php endforeach; ?>
        <?php if (empty($photos)): ?><span class="text-muted small">Keine Fotos vorhanden.</span><?php endif; ?>
      </div>

      <?php if (($batch['device_text'] ?? '') !== ''): ?>
        <div class="alert alert-light border"><strong>Sonstiges laut Angabe:</strong> <?= $h((string)$batch['device_text']) ?></div>
      <?php endif; ?>
      <?php if (($batch['note'] ?? '') !== ''): ?>
        <div class="alert alert-light border"><strong>Hinweis:</strong> <?= $h((string)$batch['note']) ?></div>
      <?php endif; ?>

      <?php if ($isOpen): ?>
        <form method="post" action="zhl-ablage-pruefen.php?id=<?= $batchId ?>">
          <input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="confirm">

          <h2 class="h6 mt-3">Geräte prüfen</h2>
          <?php foreach ($rows as $r):
              $rid = (int)$r['resource_id'];
              $id = (int)$r['id'];
              $lab = $rowLabel[$r['status']] ?? [$r['status'], 'text-bg-secondary'];
              $editable = in_array($r['status'], ['reported', 'missing'], true);
          ?>
            <div class="row-card">
              <div class="d-flex justify-content-between">
                <strong><?= $h((string)$r['resource_name']) ?></strong>
                <span class="badge <?= $lab[1] ?>"><?= $h($lab[0]) ?></span>
              </div>
              <?php if (!$editable): ?>
                <div class="small text-muted mt-1">
                  <?= $r['reference_number'] ? 'Buchung: ' . $h($r['owner_name'] . ($r['booking_title'] ? ' · ' . $r['booking_title'] : '')) : 'ohne Buchung' ?>
                  <?php if (($r['check_note'] ?? '') !== ''): ?> · <?= $h((string)$r['check_note']) ?><?php endif; ?>
                </div>
              <?php else:
                  $opts = zhl_return_assignable_refs($rid, (string)($r['reference_number'] ?? ''));
              ?>
                <div class="row g-2 mt-1 align-items-center">
                  <div class="col-12">
                    <label class="form-label small mb-0">Buchung</label>
                    <select class="form-select form-select-sm" name="ref[<?= $id ?>]">
                      <?php foreach ($opts as $ref => $loan): ?>
                        <option value="<?= $h((string)$ref) ?>" <?= (string)$ref === (string)$r['reference_number'] ? 'selected' : '' ?>>
                          <?= $h($loan !== null ? $loanLabel($loan) : $loanLabel(['owner_name' => (string)$r['owner_name'], 'title' => (string)($r['booking_title'] ?? ''), 'end_date' => (string)($r['end_date'] ?? '')])) ?>
                        </option>
                      <?php endforeach; ?>
                      <option value="" <?= ($r['reference_number'] ?? '') === '' ? 'selected' : '' ?>>keine Buchung zuordnen</option>
                    </select>
                    <?php if ($r['reference_number']): ?>
                      <a class="small" href="zhl-buchung-admin.php?ref=<?= $h(rawurlencode((string)$r['reference_number'])) ?>" target="_blank" rel="noopener">Buchungsakte</a>
                    <?php endif; ?>
                  </div>
                  <div class="col-12">
                    <div class="btn-group btn-group-sm w-100" role="group">
                      <input type="radio" class="btn-check" name="state[<?= $id ?>]" id="ok<?= $id ?>" value="ok" required>
                      <label class="btn btn-outline-success" for="ok<?= $id ?>">Da, vollständig</label>
                      <input type="radio" class="btn-check" name="state[<?= $id ?>]" id="mis<?= $id ?>" value="missing" <?= $r['status'] === 'missing' ? 'checked' : '' ?>>
                      <label class="btn btn-outline-danger" for="mis<?= $id ?>">Fehlt / unvollständig</label>
                      <input type="radio" class="btn-check" name="state[<?= $id ?>]" id="no<?= $id ?>" value="none">
                      <label class="btn btn-outline-secondary" for="no<?= $id ?>">Nicht abgelegt</label>
                    </div>
                  </div>
                  <div class="col-12">
                    <input class="form-control form-control-sm" name="rnote[<?= $id ?>]" maxlength="500"
                           value="<?= $h((string)($r['check_note'] ?? '')) ?>" placeholder="Notiz, z. B. Ladekabel fehlt">
                  </div>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php if (empty($rows)): ?>
            <p class="small text-muted">Es wurde kein Gerät angekreuzt. Bitte die gefundenen Geräte unten ergänzen.</p>
          <?php endif; ?>

          <details class="mt-2 mb-3" <?= empty($rows) ? 'open' : '' ?>>
            <summary>Zusätzlich gefundene Geräte ergänzen (<?= count($extra) ?> offene Ausleihen)</summary>
            <div class="mt-2" style="max-height:320px;overflow:auto">
              <?php foreach ($extra as $l): $val = (int)$l['resource_id'] . '|' . (string)$l['reference_number']; ?>
                <label class="d-flex gap-2 align-items-start small py-1 border-bottom">
                  <input class="form-check-input mt-1" type="checkbox" name="add[]" value="<?= $h($val) ?>">
                  <span><strong><?= $h((string)$l['resource_name']) ?></strong><br><span class="text-muted"><?= $h($loanLabel($l)) ?></span></span>
                </label>
              <?php endforeach; ?>
              <?php if (empty($extra)): ?><span class="small text-muted">Keine weiteren offenen Ausleihen.</span><?php endif; ?>
            </div>
            <div class="form-text">Ergänzte Geräte gelten als „da, vollständig".</div>
          </details>

          <div class="border rounded p-3 bg-light">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="chk_all" id="chkAll" value="1" required>
              <label class="form-check-label" for="chkAll"><strong>Alles da:</strong> Ich habe die Ablage mit den Angaben oben verglichen.</label>
            </div>
            <div class="form-check mt-1">
              <input class="form-check-input" type="checkbox" name="chk_away" id="chkAway" value="1" required>
              <label class="form-check-label" for="chkAway"><strong>Alles zurückgeräumt:</strong> Die zurückgegebenen Geräte sind an ihrem Platz.</label>
            </div>
            <textarea class="form-control form-control-sm mt-2" name="check_note" rows="2" maxlength="400" placeholder="Notiz zur Prüfung (optional)"></textarea>
            <button class="btn btn-zhl mt-3" type="submit"><i class="bi bi-check2-all"></i> Rückgabe bestätigen</button>
            <div class="form-text">Sind alle Geräte einer Buchung zurück, wird sie abgeschlossen und die ausleihende Person bekommt eine Bestätigung.</div>
          </div>
        </form>

        <form method="post" action="zhl-ablage-pruefen.php?id=<?= $batchId ?>" class="mt-4"
              onsubmit="return confirm('Abgabe wirklich verwerfen? Buchungen bleiben unverändert.');">
          <input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="cancel">
          <details>
            <summary class="text-muted small">Abgabe verwerfen (Test, Irrtum, nichts abgelegt)</summary>
            <div class="input-group input-group-sm mt-2">
              <input class="form-control" name="reason" maxlength="300" placeholder="Grund" required>
              <button class="btn btn-outline-danger" type="submit">Verwerfen</button>
            </div>
          </details>
        </form>

      <?php else: ?>
        <h2 class="h6 mt-3">Geräte</h2>
        <?php foreach ($rows as $r): $lab = $rowLabel[$r['status']] ?? [$r['status'], 'text-bg-secondary']; ?>
          <div class="row-card d-flex justify-content-between">
            <span><strong><?= $h((string)$r['resource_name']) ?></strong>
              <span class="small text-muted"><?= $r['reference_number'] ? ' · ' . $h($r['owner_name']) : ' · ohne Buchung' ?><?= ($r['check_note'] ?? '') !== '' ? ' · ' . $h((string)$r['check_note']) : '' ?></span></span>
            <span class="badge <?= $lab[1] ?>"><?= $h($lab[0]) ?></span>
          </div>
        <?php endforeach; ?>
        <p class="small text-muted mt-2">
          Geprüft <?= $h(zhl_return_fmt_local((string)($batch['checked_at'] ?? ''))) ?> Uhr
          <?= ($batch['checked_by_name'] ?? '') !== '' ? 'von ' . $h((string)$batch['checked_by_name']) : '' ?>
        </p>
        <?php if (($batch['check_note'] ?? '') !== ''): ?>
          <div class="small" style="white-space:pre-line"><?= $h((string)$batch['check_note']) ?></div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
        <?php
    }
}

$page = new ZhlAblagePruefenPage();
$page->PageLoadWithChrome();
