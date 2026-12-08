<?php
/**
 * ZHL Tagesbestätigung: offene Ausgaben, Rückgaben und Einführungen bestätigen (Paul, 08.12.2026).
 *
 * Aufruf: zhl-bestaetigung.php (alle) oder ?fuer=<Terminplaner-Person> (aus der 16-Uhr-Mail),
 * ?fuer=0 = Punkte ohne zuständige Person. Fachlogik und Regeln: lib/Application/Zhl/ZhlTagesbestaetigung.php.
 *
 * Nur fürs ZHL-Team (Admin-Rollen). SecurePage + CSRF. Die Adressen der Terminplaner-Personen pflegt
 * nur ein Application-Admin (unten auf der Seite).
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(ROOT_DIR . 'Pages/ZhlChrome.php');
require_once(__DIR__ . '/zhl-return-lib.php');
require_once(__DIR__ . '/zhl-audit-lib.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlCertPermission.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTagesbestaetigung.php');

class ZhlBestaetigungPage extends SecurePage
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
        $pdo = zhl_handover_db();
        $fuerRaw = $this->GetQuerystring('fuer');
        $fuer = ($fuerRaw === null || $fuerRaw === '') ? null : (int)$fuerRaw;
        $flash = null;
        $error = null;
        $links = [];

        if ($this->IsPost()) {
            $this->EnforceCSRFCheck();
            $action = (string)$this->GetForm('action');
            if ($action === 'confirm') {
                [$flash, $error, $links] = $this->handleConfirm($pdo, $session);
            } elseif ($action === 'emails' && $session->IsAdmin) {
                [$flash, $error] = $this->handleEmails($pdo, $session);
            }
        }

        // Aus der Mail: ?k=<Punkt>&o=<Antwort> wählt nur vor; gespeichert wird erst per Klick (POST),
        // weil Safe Links die Mail-Links beim Empfang vorab aufruft.
        $pre = null;
        if (!$this->IsPost()) {
            $pre = ['key' => (string)$this->GetQuerystring('k'), 'outcome' => (string)$this->GetQuerystring('o')];
            if ($pre['key'] === '') {
                $pre = null;
            }
        }
        $this->render($pdo, $session, $fuer, $flash, $error, $links, $pre);
    }

    /** @return array{0:?string,1:?string,2:array<int,array{0:string,1:string}>} */
    private function handleConfirm(PDO $pdo, $session): array
    {
        $parsed = ZhlTagesbestaetigung::ParseItemKey((string)$this->GetForm('key'));
        $outcome = (string)$this->GetForm('outcome');
        if ($parsed === null) {
            return [null, 'Unbekannter Eintrag.', []];
        }
        [$kind, $ref, $rid] = $parsed;
        $name = trim((string)$session->FirstName . ' ' . (string)$session->LastName);
        $res = ZhlTagesbestaetigung::Confirm($pdo, $kind, $ref, $rid, $outcome, (string)$this->GetForm('note'),
            (int)$session->UserId, $name);
        if (!$res['ok']) {
            return [null, $res['error'] ?? 'Speichern fehlgeschlagen.', []];
        }
        zhl_audit_log(array_merge(zhl_audit_actor($session), [
            'action' => 'bestaetigung.' . $kind, 'entity_type' => 'reservation', 'entity_id' => $ref,
            'detail' => ['outcome' => $outcome, 'resource_id' => $rid, 'certs' => $res['certs'] ?? 0],
        ]));
        $msg = ZhlTagesbestaetigung::KIND_LABELS[$kind] . ' „' . ZhlTagesbestaetigung::OutcomeLabel($kind, $outcome)
            . '“ gespeichert.';
        $links = [];
        if (($res['effect'] ?? '') === 'shortened') {
            $msg .= ' Die Buchung endet jetzt, die Geräte sind wieder buchbar.';
        }
        if (($res['certs'] ?? 0) > 0) {
            $msg .= ' Zertifikat vergeben (' . (int)$res['certs'] . ').';
        }
        $refEnc = rawurlencode($ref);
        if ($outcome === ZhlTagesbestaetigung::OUT_TEILWEISE) {
            $msg .= ' Bitte jetzt die nicht mitgenommenen Geräte aus der Buchung nehmen.';
            $links[] = ['admin/manage_reservations.php?rn=' . $refEnc, 'Buchung unter „Reservierungen" bearbeiten'];
        } elseif ($outcome === ZhlTagesbestaetigung::OUT_NICHT_ABGEHOLT) {
            $msg .= ' Die Buchung läuft weiter. Wird sie nicht mehr gebraucht, bitte stornieren, damit die Geräte frei werden.';
            $links[] = ['zhl-buchung-admin.php?ref=' . $refEnc, 'Buchungsakte öffnen'];
        } elseif ($outcome === ZhlTagesbestaetigung::OUT_FEHLT) {
            $msg .= ' Die Rückgabe bleibt offen und erscheint weiter in der Liste, bis das Gerät zurück ist.';
            $links[] = ['zhl-buchung-admin.php?ref=' . $refEnc, 'Buchungsakte öffnen'];
        }
        return [$msg, null, $links];
    }

    /** @return array{0:?string,1:?string} */
    private function handleEmails(PDO $pdo, $session): array
    {
        $emails = (array)$this->GetForm('email');
        $bad = [];
        foreach ($emails as $mid => $email) {
            if (!ZhlTagesbestaetigung::SetMemberEmail($pdo, (int)$mid, (string)$email)) {
                $bad[] = (string)$email;
            }
        }
        zhl_audit_log(array_merge(zhl_audit_actor($session), [
            'action' => 'bestaetigung.emails', 'entity_type' => 'tp_member', 'entity_id' => '',
            'detail' => ['count' => count($emails)],
        ]));
        return empty($bad) ? ['Adressen gespeichert.', null] : [null, 'Ungültige Adresse: ' . implode(', ', $bad)];
    }

    private function render(PDO $pdo, $session, ?int $fuer, ?string $flash, ?string $error, array $links, ?array $pre = null): void
    {
        $h = fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $cutoff = ZhlTagesbestaetigung::Cutoff($pdo);
        $members = $cutoff !== null ? ZhlTagesbestaetigung::Members($pdo) : [];
        $all = $cutoff !== null ? ZhlTagesbestaetigung::OpenItems($pdo) : [];
        $counts = [];
        foreach ($all as $it) {
            $counts[(int)$it['staffId']] = ($counts[(int)$it['staffId']] ?? 0) + 1;
        }
        $preItem = null;
        $preMsg = null;
        if ($pre !== null) {
            $parsed = ZhlTagesbestaetigung::ParseItemKey($pre['key']);
            foreach ($all as $it) {
                if ($it['key'] === $pre['key']) {
                    $preItem = $it;
                }
            }
            if ($parsed === null || !ZhlTagesbestaetigung::IsValidOutcome($parsed[0], $pre['outcome'])) {
                $preItem = null;
                $preMsg = 'Der Link aus der Mail ist unvollständig. Bitte die Antwort unten wählen.';
            } elseif ($preItem === null) {
                $preMsg = 'Dieser Punkt ist schon bestätigt oder nicht mehr offen.';
            }
        }
        $items = $fuer === null ? $all : array_values(array_filter($all, static fn(array $it): bool => (int)$it['staffId'] === $fuer));
        $open = array_values(array_filter($items, static fn(array $it): bool => !$it['missing']));
        $missing = array_values(array_filter($items, static fn(array $it): bool => $it['missing']));
        $byDay = [];
        foreach ($open as $it) {
            $byDay[zhl_return_fmt_local($it['dueUtc'], 'Y-m-d')][] = $it;
        }
        $recent = $cutoff !== null ? ZhlTagesbestaetigung::RecentConfirmations($pdo) : [];
        $staffName = static function (int $sid) use ($members): string {
            return $sid > 0 ? (string)($members[$sid]['name'] ?? ('Person ' . $sid)) : 'ohne Zuständige';
        };
        $dayLabel = static function (string $ymd): string {
            $days = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
            $ts = strtotime($ymd . ' 12:00:00');
            return $ts ? $days[(int)date('w', $ts)] . ' ' . date('d.m.Y', $ts) : $ymd;
        };
        $kindBadge = [
            ZhlTagesbestaetigung::KIND_PICKUP => 'text-bg-primary',
            ZhlTagesbestaetigung::KIND_RETURN => 'text-bg-success',
            ZhlTagesbestaetigung::KIND_EINF => 'text-bg-info',
        ];
        $btnClass = [
            ZhlTagesbestaetigung::OUT_PERSOENLICH => 'btn-outline-success',
            ZhlTagesbestaetigung::OUT_VOR_TUER => 'btn-outline-success',
            ZhlTagesbestaetigung::OUT_TEILWEISE => 'btn-outline-warning',
            ZhlTagesbestaetigung::OUT_NICHT_ABGEHOLT => 'btn-outline-danger',
            ZhlTagesbestaetigung::OUT_ZURUECK => 'btn-outline-success',
            ZhlTagesbestaetigung::OUT_FEHLT => 'btn-outline-danger',
            ZhlTagesbestaetigung::OUT_GEMACHT => 'btn-outline-success',
            ZhlTagesbestaetigung::OUT_AUSGEFALLEN => 'btn-outline-danger',
            ZhlTagesbestaetigung::OUT_NICHT_NOETIG => 'btn-outline-secondary',
        ];
        $csrf = (string)$session->CSRFToken;
        $self = 'zhl-bestaetigung.php' . ($fuer !== null ? '?fuer=' . $fuer : '');
        $card = function (array $it) use ($h, $csrf, $self, $staffName, $kindBadge, $btnClass): void {
            $kind = (string)$it['kind'];
            $refEnc = rawurlencode((string)$it['ref']);
            ?>
            <div class="item-card">
              <div class="d-flex justify-content-between gap-2 flex-wrap">
                <div>
                  <span class="badge <?= $kindBadge[$kind] ?? 'text-bg-secondary' ?>"><?= $h(ZhlTagesbestaetigung::KIND_LABELS[$kind]) ?></span>
                  <strong class="ms-1"><?= !empty($it['timed']) ? $h(zhl_return_fmt_local((string)$it['dueUtc'], 'H:i')) : 'ohne Termin' ?></strong>
                  · <?= $h($it['ownerName'] !== '' ? $it['ownerName'] : 'unbekannt') ?>
                  <?php if ($it['title'] !== ''): ?><span class="text-muted">· <?= $h($it['title']) ?></span><?php endif; ?>
                </div>
                <span class="small text-muted"><?= $h($staffName((int)$it['staffId'])) ?></span>
              </div>
              <div class="small mt-1"><?= $h((string)$it['devices']) ?></div>
              <div class="small text-muted">
                <?= $h(zhl_return_fmt_local((string)$it['startUtc'], 'd.m.')) ?> bis <?= $h(zhl_return_fmt_local((string)$it['endUtc'], 'd.m.Y')) ?>
                <?php if ($it['returnMode'] === 'ablage'): ?> · Rückgabe per Ablage<?= $it['returnPlace'] !== '' ? ': ' . $h($it['returnPlace']) : '' ?><?php endif; ?>
                · <a href="zhl-buchung-admin.php?ref=<?= $h($refEnc) ?>" target="_blank" rel="noopener">Buchungsakte</a>
              </div>
              <?php if ($it['note'] !== ''): ?><div class="small mt-1">Notiz: <?= $h($it['note']) ?></div><?php endif; ?>
              <form method="post" action="<?= $h($self) ?>" class="mt-2">
                <input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
                <input type="hidden" name="action" value="confirm">
                <input type="hidden" name="key" value="<?= $h((string)$it['key']) ?>">
                <div class="d-flex flex-wrap gap-1">
                  <?php foreach (ZhlTagesbestaetigung::OUTCOMES[$kind] as $val => $label):
                      if ($it['missing'] && $val === ZhlTagesbestaetigung::OUT_FEHLT) {
                          continue;
                      } ?>
                    <button class="btn btn-sm <?= $btnClass[$val] ?? 'btn-outline-secondary' ?>" type="submit" name="outcome" value="<?= $h($val) ?>"><?= $h($label) ?></button>
                  <?php endforeach; ?>
                </div>
                <input class="form-control form-control-sm mt-1" name="note" maxlength="500"
                       placeholder="Notiz (optional), z. B. was mitgenommen wurde oder was fehlt">
              </form>
            </div>
            <?php
        };
        ?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tagesbestätigung: ZHL Medienausleihe</title>
    <link rel="stylesheet" href="assets/vendor/bootstrap/5.3.3/css/bootstrap.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/1.11.3/css/bootstrap-icons.min.css">
    <link rel="stylesheet" href="css/zhl-theme.css">
    <style>
        body { background:#f6f8f7; }
        .zhl-wrap { max-width: 900px; }
        .item-card { border:1px solid #e3eae6; border-radius:10px; padding:12px 14px; margin-bottom:10px; background:#fff; }
        .chip { display:inline-block; padding:4px 10px; border-radius:999px; border:1px solid #cfd8d3; color:#234; text-decoration:none; margin:0 4px 4px 0; font-size:.9rem; }
        .chip.active { background:#009260; border-color:#009260; color:#fff; }
        .pre-box { border:2px solid #009260; border-radius:12px; padding:14px 16px; background:#f0faf5; }
    </style>
</head>
<body>
<div class="container zhl-wrap py-4">
  <div class="mb-3"><a href="zhl-medienmanager.php" class="text-decoration-none"><i class="bi bi-arrow-left"></i> Rückgaben</a></div>
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <h1 class="h4 mb-1"><i class="bi bi-clipboard-check text-success"></i> Tagesbestätigung</h1>
      <p class="text-muted mb-3">Was ist heute wirklich passiert? Jede Bestätigung zählt für Zertifikat und Erfahrung der ausleihenden Person.
        Offene Punkte bleiben stehen, bis jemand sie bestätigt.</p>

      <?php if ($cutoff === null): ?>
        <div class="alert alert-warning">Die Tagesbestätigung ist noch nicht eingerichtet (Migration 041 fehlt).</div>
      <?php else: ?>

      <?php if ($flash !== null): ?>
        <div class="alert alert-success"><i class="bi bi-check-circle"></i> <?= $h($flash) ?>
          <?php foreach ($links as [$href, $label]): ?>
            <div class="mt-2"><a class="btn btn-sm btn-outline-success" href="<?= $h($href) ?>" target="_blank" rel="noopener"><?= $h($label) ?></a></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($error !== null): ?><div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <?= $h($error) ?></div><?php endif; ?>
      <?php if ($preMsg !== null): ?><div class="alert alert-secondary"><?= $h($preMsg) ?></div><?php endif; ?>
      <?php if ($preItem !== null):
          $pk = (string)$preItem['kind'];
          $po = (string)$pre['outcome']; ?>
        <div class="pre-box mb-3">
          <div class="small text-muted mb-1">Aus der Mail gewählt</div>
          <div class="fs-5"><strong><?= $h(ZhlTagesbestaetigung::KIND_LABELS[$pk]) ?>: „<?= $h(ZhlTagesbestaetigung::OutcomeLabel($pk, $po)) ?>“</strong></div>
          <div><?= $h($preItem['ownerName'] !== '' ? $preItem['ownerName'] : 'unbekannt') ?> · <?= $h((string)$preItem['devices']) ?></div>
          <div class="small text-muted">
            <?= !empty($preItem['timed']) ? $h(zhl_return_fmt_local((string)$preItem['dueUtc'], 'd.m.Y, H:i')) . ' Uhr' : 'ohne Termin, ' . $h(zhl_return_fmt_local((string)$preItem['dueUtc'], 'd.m.Y')) ?>
            <?php if ($preItem['title'] !== ''): ?> · <?= $h($preItem['title']) ?><?php endif; ?>
          </div>
          <form method="post" action="<?= $h($self) ?>" class="mt-2">
            <input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
            <input type="hidden" name="action" value="confirm">
            <input type="hidden" name="key" value="<?= $h((string)$preItem['key']) ?>">
            <input type="hidden" name="outcome" value="<?= $h($po) ?>">
            <input class="form-control form-control-sm mb-2" name="note" maxlength="500"
                   placeholder="<?= $po === ZhlTagesbestaetigung::OUT_TEILWEISE ? 'Was wurde mitgenommen? (optional)' : ($po === ZhlTagesbestaetigung::OUT_FEHLT ? 'Was fehlt? (optional)' : 'Notiz (optional)') ?>">
            <button class="btn btn-success" type="submit"><i class="bi bi-check2"></i> Speichern</button>
            <a class="btn btn-link" href="<?= $h($self) ?>">Andere Antwort wählen</a>
          </form>
        </div>
      <?php endif; ?>

      <div class="mb-3">
        <a class="chip <?= $fuer === null ? 'active' : '' ?>" href="zhl-bestaetigung.php">Alle (<?= count($all) ?>)</a>
        <?php foreach ($members as $mid => $m): if (empty($counts[$mid])) { continue; } ?>
          <a class="chip <?= $fuer === $mid ? 'active' : '' ?>" href="zhl-bestaetigung.php?fuer=<?= (int)$mid ?>"><?= $h((string)$m['name']) ?> (<?= (int)$counts[$mid] ?>)</a>
        <?php endforeach; ?>
        <?php if (!empty($counts[0])): ?>
          <a class="chip <?= $fuer === 0 ? 'active' : '' ?>" href="zhl-bestaetigung.php?fuer=0">ohne Zuständige (<?= (int)$counts[0] ?>)</a>
        <?php endif; ?>
      </div>

      <?php if (!empty($missing)): ?>
        <h2 class="h6 mt-3 text-danger">Fehlt noch (<?= count($missing) ?>)</h2>
        <?php foreach ($missing as $it) { $card($it); } ?>
      <?php endif; ?>

      <h2 class="h6 mt-3">Offen (<?= count($open) ?>)</h2>
      <?php if (empty($open)): ?>
        <p class="text-muted">Nichts offen. Danke!</p>
      <?php endif; ?>
      <?php foreach ($byDay as $ymd => $dayItems): ?>
        <h3 class="h6 text-muted mt-3"><?= $h($dayLabel($ymd)) ?></h3>
        <?php foreach ($dayItems as $it) { $card($it); } ?>
      <?php endforeach; ?>

      <h2 class="h6 mt-4">Bestätigt in den letzten 7 Tagen (<?= count($recent) ?>)</h2>
      <?php if (empty($recent)): ?><p class="small text-muted">Noch nichts.</p><?php endif; ?>
      <ul class="list-unstyled small">
        <?php foreach ($recent as $r): $k = (string)$r['kind']; ?>
          <li class="py-1 border-bottom">
            <span class="badge <?= $kindBadge[$k] ?? 'text-bg-secondary' ?>"><?= $h(ZhlTagesbestaetigung::KIND_LABELS[$k] ?? $k) ?></span>
            <strong><?= $h(ZhlTagesbestaetigung::OutcomeLabel($k, (string)$r['outcome'])) ?></strong>
            · <?= $h(trim((string)($r['owner_name'] ?? '')) ?: 'unbekannt') ?>
            <?php if (($r['einf_device'] ?? '') !== ''): ?>· <?= $h((string)$r['einf_device']) ?><?php endif; ?>
            <?php if (($r['note'] ?? '') !== ''): ?>· <?= $h((string)$r['note']) ?><?php endif; ?>
            <span class="text-muted">· <?= $h(zhl_return_fmt_local((string)$r['confirmed_at'], 'd.m. H:i')) ?> <?= $h((string)$r['confirmed_by_name']) ?></span>
            · <a href="zhl-buchung-admin.php?ref=<?= $h(rawurlencode((string)$r['reference_number'])) ?>" target="_blank" rel="noopener">Akte</a>
          </li>
        <?php endforeach; ?>
      </ul>
      <p class="small text-muted">Stichtag: Alles vor dem <?= $h(zhl_return_fmt_local($cutoff, 'd.m.Y H:i')) ?> Uhr gilt als erfolgreich.
        Bestätigte Punkte verschwinden aus der Liste, nur „fehlt“ bleibt stehen, bis das Gerät zurück ist.
        Ein Versehen bitte in der Buchungsakte korrigieren.</p>

      <?php if ($session->IsAdmin): ?>
        <details class="mt-4">
          <summary>Wer bekommt die 16-Uhr-Mail? (Adressen der Terminplaner-Personen)</summary>
          <form method="post" action="<?= $h($self) ?>" class="mt-2">
            <input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
            <input type="hidden" name="action" value="emails">
            <?php foreach ($members as $mid => $m): ?>
              <div class="input-group input-group-sm mb-1">
                <span class="input-group-text" style="min-width:12rem"><?= $h((string)$m['name']) ?></span>
                <input class="form-control" type="email" name="email[<?= (int)$mid ?>]" value="<?= $h((string)$m['email']) ?>" placeholder="keine Adresse: Mail geht nur ans Team-Postfach">
              </div>
            <?php endforeach; ?>
            <button class="btn btn-sm btn-outline-success mt-1" type="submit">Adressen speichern</button>
            <div class="form-text">Der Terminplaner liefert keine Adressen. Die Mail geht an die Person des Termins, in CC an das Team-Postfach.</div>
          </form>
        </details>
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

$page = new ZhlBestaetigungPage();
$page->PageLoadWithChrome();
