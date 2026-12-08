<?php
/**
 * ZHL Übergabe-Checkliste (Phase B, F10/F30).
 *
 * QR-verifizierte Aus-/Rückgabe: Das ZHL-Team (Admin) scannt einen ZHL-eigenen
 * QR-Code (Web/zhl-handover-qr.php) und landet hier. Die Seite lädt das Ressourcen-
 * Zubehör, erfasst je Position ok/fehlt/beschädigt + Notiz, dazu Gesamtzustand,
 * Zustandsnotiz und Unterschrift, und schreibt das Protokoll nach
 * zhl_handover_check (+ _item). Danach wird die Übergabe auf 'done' gesetzt.
 *
 * Bewusst eigene Seite (NICHT der native QR-Router, der auf die Reservierung zeigt) —
 * mit eigener Auth/CSRF/Permission. Nur fürs ZHL-Team (Admin-Rollen), nicht für User
 * (ZHL-Entscheidung). SecurePage + Admin-Check.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(ROOT_DIR . 'Pages/ZhlChrome.php');
require_once(__DIR__ . '/zhl-handover-lib.php');
require_once(__DIR__ . '/zhl-audit-lib.php');
require_once(__DIR__ . '/zhl-return-lib.php');

class ZhlHandoverCheckPage extends SecurePage
{
    use ZhlChrome;

    public function __construct()
    {
        parent::__construct('');
    }

    public function PageLoad()
    {
        $session = $this->server->GetUserSession();
        if (!$this->isStaff($session)) {
            http_response_code(403);
            echo 'Übergabe-Protokolle sind nur für das ZHL-Team (Admin) zugänglich.';
            return;
        }

        $pdo = zhl_handover_db();
        $ref = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$this->GetQuerystring('ref'));
        $token = (string)$this->GetQuerystring('token');
        if (!zhl_handover_valid_token($token)) {
            $token = '';
        }
        $type = $this->GetQuerystring('type') === 'return' ? 'return' : 'pickup';
        $resourceId = (int)$this->GetQuerystring('resource');

        // Übergabe-Kontext auflösen (optional; Protokoll geht auch ohne).
        $handover = null;
        if ($ref !== '' || $token !== '') {
            $stmt = $pdo->prepare(
                'SELECT * FROM zhl_booking_handover
                 WHERE type = ? AND (reference_number = ? OR handover_token = ?)
                 ORDER BY id DESC LIMIT 1'
            );
            $stmt->execute([$type, $ref, $token]);
            $handover = $stmt->fetch() ?: null;
        }
        // Alt-Token ohne Vorgang: Migration 023 hat je Buchung EINE Zeile behalten, die übrigen
        // Tokens zeigen seither ins Leere. `zhl_handover_token` kennt aber noch die Buchung —
        // darüber die überlebende Zeile finden, damit alte QR-Codes und Links weiter funktionieren.
        if ($handover === null && $token !== '') {
            $lookup = $pdo->prepare('SELECT reference_number FROM zhl_handover_token WHERE handover_token = ?');
            $lookup->execute([$token]);
            $altRef = (string)($lookup->fetchColumn() ?: '');
            if ($altRef !== '') {
                $stmt = $pdo->prepare(
                    "SELECT * FROM zhl_booking_handover WHERE type = ? AND reference_number = ? ORDER BY id DESC LIMIT 1"
                );
                $stmt->execute([$type, $altRef]);
                $handover = $stmt->fetch() ?: null;
            }
        }
        if ($resourceId === 0 && $handover && $handover['resource_id']) {
            $resourceId = (int)$handover['resource_id'];
        }
        // Kontext auf die GEFUNDENE Zeile normalisieren. Die Suche akzeptiert „ref ODER token";
        // blieben danach die rohen Eingaben in Gebrauch, könnte ein inkonsistentes Paar die Geräte
        // von Buchung B protokollieren, Vorgang A abschließen und Reservierung B verkürzen.
        if ($handover) {
            $ref = (string)($handover['reference_number'] ?? '');
            $token = (string)($handover['handover_token'] ?? '');
        }

        $resourceName = '';
        if ($resourceId) {
            $s = $pdo->prepare('SELECT name FROM resources WHERE resource_id = ?');
            $s->execute([$resourceId]);
            $resourceName = (string)$s->fetchColumn();
        }
        $accessories = $resourceId ? zhl_handover_resource_accessories($resourceId) : [];

        // Alle Geräte der BUCHUNG (nicht nur das Repräsentativgerät der Handover-Zeile). Bei einer
        // Mehrgeräte-Buchung wurde bisher genau ein Gerät protokolliert — die übrigen fünf tauchten
        // in keinem Protokoll auf. Fällt die Auflösung leer aus (kein ref, Altbestand), bleibt es
        // beim bisherigen Ein-Geräte-Verhalten.
        $devices = $ref !== '' ? zhl_booking_device_list($pdo, $ref) : [];
        if (empty($devices) && $resourceId) {
            $devices = [['id' => $resourceId, 'name' => $resourceName]];
        }
        // Zubehör je Gerät (heute meist leer — accessories/resource_accessories sind ungepflegt).
        $accessoriesByDevice = [];
        foreach ($devices as $d) {
            $accessoriesByDevice[$d['id']] = zhl_handover_resource_accessories($d['id']);
        }

        $saved = false;
        $error = '';
        if ($this->IsPost() && $this->GetForm('action') === 'save') {
            $this->EnforceCSRFCheck();
            // Kontext-Pflicht (Codex): kein zuordnungsloses Protokoll zulassen. Ein Token oder eine
            // Buchungsnummer allein reicht NICHT — es muss auch wirklich ein Vorgang dahinterstehen,
            // sonst meldete die Seite Erfolg, ohne dass irgendeine Übergabe auf 'done' ginge.
            if ($handover === null && $resourceId === 0) {
                $this->Render($session, $ref, $token, $type, $resourceId, $resourceName, $devices, $accessoriesByDevice, false,
                    'Zu diesem Link gibt es keine offene ' . ($type === 'return' ? 'Rückgabe' : 'Übergabe')
                    . ' — bitte den Vorgang in der Übersicht öffnen.');
                return;
            }
            if ($token === '' && $ref === '' && $resourceId === 0) {
                $this->Render($session, $ref, $token, $type, $resourceId, $resourceName, $devices, $accessoriesByDevice, false,
                    'Kein Übergabe-Kontext (Vorgang oder Gerät) erkannt — Protokoll nicht gespeichert.');
                return;
            }
            try {
                $this->Save($pdo, $session, (int)$session->UserId, $ref, $token, $type, $resourceId, $devices, $accessoriesByDevice);
                $saved = true;
            } catch (Throwable $e) {
                if ($e->getMessage() === 'ZHL_DUPLICATE_CHECK') {
                    $error = 'Für diesen Vorgang wurde bereits ein Protokoll gespeichert — '
                        . 'es wurde nichts doppelt angelegt.';
                } else {
                    Log::Error('ZhlHandoverCheck: %s', $e->getMessage());
                    $error = 'Speichern fehlgeschlagen. Bitte erneut versuchen.';
                }
            }
        }

        $this->Render($session, $ref, $token, $type, $resourceId, $resourceName, $devices, $accessoriesByDevice, $saved, $error);
    }

    private function isStaff($session): bool
    {
        return $session->IsAdmin || $session->IsResourceAdmin
            || $session->IsScheduleAdmin || $session->IsGroupAdmin;
    }

    /**
     * Protokoll speichern — je Gerät der Buchung EINE zhl_handover_check-Zeile.
     *
     * Vorher entstand genau ein Protokoll für das Repräsentativgerät der Handover-Zeile; bei einer
     * Buchung über sechs VR-Brillen war der Zustand von fünf Geräten nirgends erfasst. Das Schema
     * bleibt unverändert (resource_id steht bereits auf zhl_handover_check) — es entstehen nur
     * mehrere Zeilen, die über reference_number/handover_token zusammengehören.
     *
     * @param array<int,array{id:int,name:string}> $devices
     * @param array<int,array[]>                   $accessoriesByDevice resource_id => Zubehör
     */
    private function Save($pdo, $session, int $userId, string $ref, string $token, string $type, int $resourceId, array $devices, array $accessoriesByDevice): void
    {
        $conditionNote = mb_substr(trim((string)$this->GetForm('condition_note')), 0, 60000);
        $signature = mb_substr(trim((string)$this->GetForm('signature_name')), 0, 255);
        $now = gmdate('Y-m-d H:i:s');
        $allowed = ['ok', 'minor', 'damaged'];

        // Zustand je Gerät; ohne Geräteliste (Altbestand) das bisherige Einzelfeld verwenden.
        $devConditions = (array)$this->GetForm('dev_condition');
        $fallback = in_array($this->GetForm('overall_condition'), $allowed, true)
            ? (string)$this->GetForm('overall_condition') : null;
        $devNotes = (array)$this->GetForm('dev_note');

        if (empty($devices)) {
            $devices = [['id' => $resourceId, 'name' => '']];
        }

        $pdo->beginTransaction();
        try {
            // Doppel-Submit-Schutz: ein zweiter Klick (oder ein Browser-Resubmit) hätte sonst einen
            // KOMPLETTEN zweiten Satz Protokolle geschrieben — bei sechs Geräten also zwölf Zeilen.
            // Unter Sperre prüfen, ob für diesen Vorgang und Typ schon eines existiert.
            if ($token !== '' || $ref !== '') {
                $dup = $pdo->prepare(
                    'SELECT id FROM zhl_handover_check
                      WHERE type = ?
                        AND ((? <> \'\' AND handover_token = ?) OR (? <> \'\' AND reference_number = ?))
                      LIMIT 1 FOR UPDATE'
                );
                $dup->execute([$type, $token, $token, $ref, $ref]);
                if ($dup->fetch()) {
                    $dup->closeCursor();
                    // Kein rollBack hier — das erledigt der catch-Block unten (sonst zweimal).
                    throw new RuntimeException('ZHL_DUPLICATE_CHECK');
                }
                $dup->closeCursor();
            }

            $stmt = $pdo->prepare(
                'INSERT INTO zhl_handover_check
                    (handover_token, reference_number, resource_id, type, overall_condition,
                     checked_by_user_id, condition_note, signature_name, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $itemStmt = $pdo->prepare(
                'INSERT INTO zhl_handover_check_item (check_id, accessory_id, label, state, note)
                 VALUES (?, ?, ?, ?, ?)'
            );

            $states = (array)$this->GetForm('state');
            $notes = (array)$this->GetForm('note');
            $adLabels = (array)$this->GetForm('adhoc_label');
            $adStates = (array)$this->GetForm('adhoc_state');
            $adNotes = (array)$this->GetForm('adhoc_note');
            $adDevices = (array)$this->GetForm('adhoc_resource');
            $firstCheckId = 0;
            $checkIdByResource = [];
            // Aggregat fürs Audit-Log: schlechtester Zustand über alle Geräte (nicht nur minor/damaged —
            // sonst stand bei „alles einwandfrei" nichts im Log).
            $worstOverall = null;
            $rank = ['ok' => 1, 'minor' => 2, 'damaged' => 3];

            foreach ($devices as $d) {
                $rid = (int)$d['id'];
                $overall = in_array($devConditions[$rid] ?? '', $allowed, true)
                    ? (string)$devConditions[$rid] : $fallback;
                $devNote = mb_substr(trim((string)($devNotes[$rid] ?? '')), 0, 60000);
                // Die freie Gesamtnotiz hängt am ersten Gerät, damit sie nicht vervielfacht wird.
                $noteForRow = $rid === (int)$devices[0]['id']
                    ? trim($conditionNote . ($devNote !== '' ? "\n" . $devNote : ''))
                    : $devNote;

                $stmt->execute([
                    $token !== '' ? $token : null,
                    $ref !== '' ? $ref : null,
                    $rid ?: null,
                    $type,
                    $overall,
                    $userId,
                    $noteForRow !== '' ? $noteForRow : null,
                    $signature !== '' ? $signature : null,
                    $now,
                ]);
                $checkId = (int)$pdo->lastInsertId();
                if ($firstCheckId === 0) {
                    $firstCheckId = $checkId;
                }
                $checkIdByResource[$rid] = $checkId;
                if ($overall !== null && ($rank[$overall] ?? 0) > ($rank[$worstOverall] ?? 0)) {
                    $worstOverall = $overall;
                }

                // Strukturierte Zubehör-Positionen dieses Geräts.
                foreach (($accessoriesByDevice[$rid] ?? []) as $a) {
                    $aid = (int)$a['accessory_id'];
                    $rawState = $states[$rid][$aid] ?? ($states[$aid] ?? 'ok');
                    $state = in_array($rawState, ['ok', 'missing', 'damaged'], true) ? $rawState : 'ok';
                    $note = mb_substr(trim((string)($notes[$rid][$aid] ?? ($notes[$aid] ?? ''))), 0, 500);
                    $itemStmt->execute([$checkId, $aid, mb_substr((string)$a['accessory_name'], 0, 255), $state, $note !== '' ? $note : null]);
                }

                // Ad-hoc-Positionen: jede Zeile trägt das Gerät, zu dem sie gehört.
                foreach ($adLabels as $i => $label) {
                    $label = mb_substr(trim((string)$label), 0, 255);
                    if ($label === '') {
                        continue;
                    }
                    $target = (int)($adDevices[$i] ?? 0);
                    // Ohne Zuordnung (Altformular, eine Position) an das erste Gerät hängen.
                    if ($target === 0 ? $rid !== (int)$devices[0]['id'] : $target !== $rid) {
                        continue;
                    }
                    $rawState = $adStates[$i] ?? 'ok';
                    $state = in_array($rawState, ['ok', 'missing', 'damaged'], true) ? $rawState : 'ok';
                    $note = mb_substr(trim((string)($adNotes[$i] ?? '')), 0, 500);
                    $itemStmt->execute([$checkId, null, $label, $state, $note !== '' ? $note : null]);
                }
            }
            $checkId = $firstCheckId;
            $overall = $worstOverall ?? $fallback;

            // Übergabe als erledigt markieren — möglichst eindeutig (Codex):
            // Token ist via uq_token_type eindeutig je Typ → bevorzugt. Sonst Referenz
            // PLUS Ressource, um nicht versehentlich mehrere Zeilen zu treffen.
            if ($token !== '') {
                $upd = $pdo->prepare(
                    "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
                     WHERE handover_token = ? AND type = ?"
                );
                $upd->execute([$now, $token, $type]);
            } elseif ($ref !== '') {
                // Der frühere Zwischenzweig „ref + resource_id" ist seit Migration 023 tot: Abhol-
                // und Rückgabe-Zeilen tragen kein Gerät mehr (eine Zeile je Buchung). Er hätte die
                // Buchungs-Variante darunter verdeckt und NICHTS auf 'done' gesetzt.
                $upd = $pdo->prepare(
                    "UPDATE zhl_booking_handover SET status = 'done', updated_at = ?
                     WHERE reference_number = ? AND type = ?"
                );
                $upd->execute([$now, $ref, $type]);
            }

            // Wenn Rückgabe bestätigt: Reservierung verkürzen auf den tatsächlichen Rückgabetermin.
            // Verhindert, dass das Medium gesperrt bleibt, obwohl es physisch zurück ist.
            if ($type === 'return' && $ref !== '') {
                zhl_handover_shorten_reservation_on_return($ref);
            }

            $pdo->commit();

            // Selbst-Rückgabe-Meldungen (SPEC-SELBSTRUECKGABE) zu dieser Rückgabe als bestätigt
            // markieren — best effort, nur bei type='return'. Kippt den Abschluss nie.
            if ($type === 'return') {
                // Je Gerät auf SEIN Protokoll zeigen — vorher trugen alle Selbst-Rückgaben die
                // check_id des ersten Geräts, die Rückgabe von Brille 6 verwies also auf Brille 1.
                if (!empty($checkIdByResource)) {
                    foreach ($checkIdByResource as $rid => $cid) {
                        zhl_return_confirm_for_handover_keys($token, $ref, $rid ?: null, $cid);
                    }
                } else {
                    zhl_return_confirm_for_handover_keys($token, $ref, $resourceId ?: null, $checkId);
                }
            }

            zhl_audit_log(array_merge(zhl_audit_actor($session), [
                'action' => 'handover.checked',
                'entity_type' => 'handover',
                'entity_id' => $resourceId ? (string)$resourceId : null,
                'reference_number' => $ref !== '' ? $ref : null,
                'detail' => [
                    'type' => $type,
                    'condition' => $overall,
                    'token' => $token !== '' ? $token : null,
                    'devices' => array_map(static fn (array $d): string => $d['name'], $devices),
                ],
            ]));
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function Render($session, string $ref, string $token, string $type, int $resourceId, string $resourceName, array $devices, array $accessoriesByDevice, bool $saved, string $error): void
    {
        $csrf = (string)$session->CSRFToken;
        $h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $typeLabel = $type === 'return' ? 'Rückgabe' : 'Abholung';
        $qs = 'ref=' . urlencode($ref) . '&token=' . urlencode($token) . '&type=' . urlencode($type) . '&resource=' . $resourceId;
        ?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Übergabe-Protokoll — ZHL Medienausleihe</title>
    <link rel="stylesheet" href="assets/vendor/bootstrap/5.3.3/css/bootstrap.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/1.11.3/css/bootstrap-icons.min.css">
    <link rel="stylesheet" href="css/zhl-theme.css">
    <style>
        body { background:#f6f8f7; }
        .zhl-wrap { max-width: 800px; }
        .btn-zhl { background:#009260; border-color:#009260; color:#fff; }
        .btn-zhl:hover { background:#007a50; border-color:#007a50; color:#fff; }
        .state-damaged { color:#b02a37; } .state-missing { color:#b8860b; }
    </style>
</head>
<body>
<div class="container zhl-wrap py-4">
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <div class="d-flex justify-content-between align-items-start">
        <h1 class="h4 mb-1"><i class="bi bi-clipboard-check text-success"></i> Übergabe-Protokoll</h1>
        <span class="badge text-bg-secondary fs-6"><?= $h($typeLabel) ?></span>
      </div>
      <p class="text-muted mb-3">
        <?php if (count($devices) > 1): ?>
          <strong><?= count($devices) ?> Geräte</strong>
        <?php elseif ($resourceName !== ''): ?><strong><?= $h($resourceName) ?></strong>
        <?php else: ?>Gerät unbekannt<?php endif; ?>
        <?php if ($ref !== ''): ?> · Vorgang <?= $h($ref) ?><?php endif; ?>
      </p>

      <?php if ($saved): ?>
        <div class="alert alert-success"><i class="bi bi-check-circle"></i>
          Protokoll gespeichert. Die Übergabe ist als <strong>erledigt</strong> markiert.</div>
        <a class="btn btn-outline-secondary" href="zhl-handover-admin.php"><i class="bi bi-arrow-left"></i> Zur Übersicht</a>
      <?php else: ?>
        <?php if ($error !== ''): ?><div class="alert alert-danger"><?= $h($error) ?></div><?php endif; ?>

        <form method="POST" action="zhl-handover-check.php?<?= $h($qs) ?>">
          <input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="save">

          <?php if (count($devices) > 1): ?>
            <div class="alert alert-secondary py-2 small mb-3">
              <i class="bi bi-info-circle"></i> Diese Buchung umfasst <strong><?= count($devices) ?> Geräte</strong>.
              Bitte jedes Gerät einzeln beurteilen — für jedes wird ein eigenes Protokoll gespeichert.
            </div>
          <?php endif; ?>

          <?php foreach ($devices as $di => $dev): $rid = (int)$dev['id']; $acc = $accessoriesByDevice[$rid] ?? []; ?>
            <div class="border rounded p-3 mb-3">
              <h2 class="h6 mb-2"><i class="bi bi-box-seam text-success"></i> <?= $h((string)$dev['name']) ?></h2>

              <?php if (!empty($acc)): ?>
                <div class="table-responsive">
                  <table class="table table-sm align-middle">
                    <thead><tr><th>Zubehör</th><th style="width:170px">Zustand</th><th>Notiz</th></tr></thead>
                    <tbody>
                    <?php foreach ($acc as $a): $aid = (int)$a['accessory_id']; ?>
                      <tr>
                        <td><?= $h((string)$a['accessory_name']) ?></td>
                        <td>
                          <select name="state[<?= $rid ?>][<?= $aid ?>]" class="form-select form-select-sm">
                            <option value="ok">✓ ok</option>
                            <option value="missing">fehlt</option>
                            <option value="damaged">beschädigt</option>
                          </select>
                        </td>
                        <td><input type="text" name="note[<?= $rid ?>][<?= $aid ?>]" class="form-control form-control-sm" maxlength="500" placeholder="optional"></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>

              <div class="mb-2">
                <div class="btn-group btn-group-sm" role="group">
                  <input type="radio" class="btn-check" name="dev_condition[<?= $rid ?>]" id="dc-ok-<?= $rid ?>" value="ok" checked>
                  <label class="btn btn-outline-success" for="dc-ok-<?= $rid ?>">✓ Einwandfrei</label>
                  <input type="radio" class="btn-check" name="dev_condition[<?= $rid ?>]" id="dc-min-<?= $rid ?>" value="minor">
                  <label class="btn btn-outline-warning" for="dc-min-<?= $rid ?>">Gebrauchsspuren</label>
                  <input type="radio" class="btn-check" name="dev_condition[<?= $rid ?>]" id="dc-dmg-<?= $rid ?>" value="damaged">
                  <label class="btn btn-outline-danger" for="dc-dmg-<?= $rid ?>">Beschädigt / unvollständig</label>
                </div>
              </div>
              <input type="text" name="dev_note[<?= $rid ?>]" class="form-control form-control-sm" maxlength="500"
                     placeholder="Notiz zu <?= $h((string)$dev['name']) ?> (optional)">
            </div>
          <?php endforeach; ?>

          <h2 class="h6 mt-3">Weitere Positionen (manuell)</h2>
          <div id="adhoc-rows" class="table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr><th>Bezeichnung</th><?php if (count($devices) > 1): ?><th style="width:200px">Gerät</th><?php endif; ?><th style="width:170px">Zustand</th><th>Notiz</th></tr></thead>
              <tbody id="adhoc-body"></tbody>
            </table>
          </div>
          <button type="button" class="btn btn-outline-secondary btn-sm mb-3" onclick="addAdhoc()"><i class="bi bi-plus"></i> Position hinzufügen</button>

          <?php if (empty($devices)): ?>
            <?php /* Rückfallebene: ohne aufgelöste Geräteliste bleibt es beim einen Gesamtzustand. */ ?>
            <h2 class="h6">Gesamtzustand</h2>
            <div class="mb-3">
              <div class="d-flex flex-wrap gap-2" role="group" aria-label="Gesamtzustand">
                <input type="radio" class="btn-check" name="overall_condition" id="oc-ok" value="ok" checked>
                <label class="btn btn-outline-success" for="oc-ok">✓ Einwandfrei</label>
                <input type="radio" class="btn-check" name="overall_condition" id="oc-minor" value="minor">
                <label class="btn btn-outline-warning" for="oc-minor">Gebrauchsspuren</label>
                <input type="radio" class="btn-check" name="overall_condition" id="oc-damaged" value="damaged">
                <label class="btn btn-outline-danger" for="oc-damaged">Beschädigt</label>
              </div>
            </div>
          <?php endif; ?>

          <div class="mb-3">
            <label class="form-label">Zustandsnotiz</label>
            <textarea name="condition_note" class="form-control" rows="2" placeholder="z.B. Kratzer am Gehäuse, Akku bei 80 %"></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label">Unterschrift / Name (Übergabe durch)</label>
            <input type="text" name="signature_name" class="form-control" maxlength="255" value="<?= $h(trim(($session->FirstName ?? '') . ' ' . ($session->LastName ?? ''))) ?>">
          </div>

          <button type="submit" class="btn btn-zhl"><i class="bi bi-check-lg"></i> Protokoll speichern &amp; Übergabe abschließen</button>
        </form>

        <script>
        // Bei Mehrgeräte-Buchungen trägt jede manuelle Position das Gerät, zu dem sie gehört —
        // sonst landet ein fehlendes Ladekabel im Protokoll irgendeines Geräts.
        const adhocDevices = <?= json_encode(array_map(static fn (array $d): array => ['id' => $d['id'], 'name' => $d['name']], $devices), JSON_UNESCAPED_UNICODE) ?>;
        function addAdhoc() {
          const b = document.getElementById('adhoc-body');
          const tr = document.createElement('tr');
          let devCell = '';
          if (adhocDevices.length > 1) {
            const opts = adhocDevices.map(function (d) {
              const n = document.createElement('option');
              n.value = d.id; n.textContent = d.name;
              return n.outerHTML;
            }).join('');
            devCell = `<td><select name="adhoc_resource[]" class="form-select form-select-sm">${opts}</select></td>`;
          } else if (adhocDevices.length === 1) {
            devCell = `<input type="hidden" name="adhoc_resource[]" value="${adhocDevices[0].id}">`;
          }
          tr.innerHTML = `<td><input type="text" name="adhoc_label[]" class="form-control form-control-sm" maxlength="255" placeholder="z.B. Ladekabel">${adhocDevices.length === 1 ? devCell : ''}</td>`
            + (adhocDevices.length > 1 ? devCell : '')
            + `<td><select name="adhoc_state[]" class="form-select form-select-sm"><option value="ok">✓ ok</option><option value="missing">fehlt</option><option value="damaged">beschädigt</option></select></td>`
            + `<td><input type="text" name="adhoc_note[]" class="form-control form-control-sm" maxlength="500" placeholder="optional"></td>`;
          b.appendChild(tr);
        }
        addAdhoc();
        </script>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
        <?php
    }
}

$page = new ZhlHandoverCheckPage();
$page->PageLoadWithChrome();
