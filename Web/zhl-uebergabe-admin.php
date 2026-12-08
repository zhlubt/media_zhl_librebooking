<?php
/**
 * ZHL Übergabe-Matrix — Admin-Editor (2026-06-26).
 *
 * Pflegt pro Gerät die Bereitstellungs-/Einweisungs-Regeln (Tabelle zhl_uebergabe):
 *   - Übergabe-Modus: persönliche Abholung (Termin Pflicht) | am Ablageort abholen | nicht nötig
 *   - Einweisung: keine | möglich | notwendig
 *   - Hauspost-Versand erlaubt (eigenständiges Flag, unabhängig vom Übergabe-Modus)
 *   - Hausdienst erlaubt (große Teile, einzeln beauftragter Transport; 2026-10-21)
 *   - Abhol- und Rückgabeort (Freitext)
 *
 * Steuert direkt den Buchungspfad: „persönliche Abholung" erzwingt einen Abholtermin
 * (ZhlBookPresenter/ZhlBundleBookPresenter::pickupApplies). SICHERE VORGABE: Geräte ohne
 * Konfiguration gelten als Abholung-Pflicht (ZHL-Entscheidung 2026-06-26).
 *
 * Nur fürs ZHL-Team (Admin). SecurePage + Admin-Check + CSRF. Additive ZHL-Datei, kein Core.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(ROOT_DIR . 'Pages/ZhlChrome.php');
require_once(__DIR__ . '/zhl-handover-lib.php');
require_once(__DIR__ . '/zhl-audit-lib.php');

class ZhlUebergabeAdminPage extends SecurePage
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
        $h = fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

        $ABHOLUNG = [
            'abholen_persoenlich' => 'Persönliche Abholung (Termin Pflicht)',
            'ablageort' => 'Am Ablageort abholen',
            'nicht_noetig' => 'Nicht nötig',
        ];
        $RUECKGABE = [
            'abgeben_persoenlich' => 'Persönliche Rückgabe (Termin Pflicht)',
            'abgeben' => 'Am Rückgabeort abgeben',
            'nicht_noetig' => 'Nicht nötig',
        ];
        $EINF = [
            'keine' => 'Keine',
            'moeglich' => 'Möglich (optional)',
            'notwendig' => 'Notwendig (Pflicht)',
        ];

        // Ablageorte für die Selbst-Rückgabe (Migration 030) — je Gerät freigebbar (Migration 038).
        // Große Geräte gehören nur ins Videostudio, kleine dürfen auch in den Cateringwagen.
        $ORTE = $pdo->query('SELECT id, label FROM zhl_return_location WHERE active = 1 ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);

        $flash = null;
        $flashErr = null;
        if ($this->IsPost() && $this->GetForm('action') === 'save') {
            $this->EnforceCSRFCheck();
            $abh = is_array($_POST['abholung'] ?? null) ? $_POST['abholung'] : [];
            $rueck = is_array($_POST['rueckgabe'] ?? null) ? $_POST['rueckgabe'] : [];
            $einf = is_array($_POST['einfuehrung'] ?? null) ? $_POST['einfuehrung'] : [];
            $hp = is_array($_POST['hauspost'] ?? null) ? $_POST['hauspost'] : [];
            $hd = is_array($_POST['hausdienst'] ?? null) ? $_POST['hausdienst'] : [];
            $aort = is_array($_POST['abholort'] ?? null) ? $_POST['abholort'] : [];
            $rort = is_array($_POST['rueckgabeort'] ?? null) ? $_POST['rueckgabeort'] : [];
            $nut = is_array($_POST['max_nutzung'] ?? null) ? $_POST['max_nutzung'] : [];
            $puf = is_array($_POST['max_puffer'] ?? null) ? $_POST['max_puffer'] : [];
            $ablage = is_array($_POST['ablageort'] ?? null) ? $_POST['ablageort'] : [];
            $ortIds = [];
            foreach ($ORTE as $o) {
                $ortIds[(int)$o['id']] = true;
            }

            // Nur echte, aktive Geräte zulassen (gegen DB gegengeprüft).
            $valid = [];
            foreach ($pdo->query('SELECT resource_id FROM resources WHERE status_id = 1') as $r) {
                $valid[(int)$r['resource_id']] = true;
            }
            $up = $pdo->prepare(
                'INSERT INTO zhl_uebergabe (resource_id, abholung, rueckgabe, einfuehrung, hauspost_allowed, hausdienst_allowed, abholort, rueckgabeort, max_nutzung_tage, max_puffer_tage, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE abholung = VALUES(abholung), rueckgabe = VALUES(rueckgabe),
                     einfuehrung = VALUES(einfuehrung), hauspost_allowed = VALUES(hauspost_allowed), hausdienst_allowed = VALUES(hausdienst_allowed),
                     abholort = VALUES(abholort), rueckgabeort = VALUES(rueckgabeort),
                     max_nutzung_tage = VALUES(max_nutzung_tage), max_puffer_tage = VALUES(max_puffer_tage), updated_at = NOW()'
            );
            $n = 0;
            $pdo->beginTransaction();
            try {
                foreach (array_map('intval', array_keys($abh)) as $rid) {
                    if (empty($valid[$rid])) {
                        continue;
                    }
                    $a = isset($ABHOLUNG[$abh[$rid] ?? '']) ? (string)$abh[$rid] : 'abholen_persoenlich';
                    $rg = isset($RUECKGABE[$rueck[$rid] ?? '']) ? (string)$rueck[$rid] : 'abgeben';
                    $e = isset($EINF[$einf[$rid] ?? '']) ? (string)$einf[$rid] : 'keine';
                    $hpv = !empty($hp[$rid]) ? 1 : 0;
                    $hdv = !empty($hd[$rid]) ? 1 : 0;
                    $ao = trim((string)($aort[$rid] ?? ''));
                    $ro = trim((string)($rort[$rid] ?? ''));
                    $mn = trim((string)($nut[$rid] ?? ''));
                    $mp = trim((string)($puf[$rid] ?? ''));
                    $mnv = ($mn === '' || !ctype_digit($mn)) ? null : max(1, min(3650, (int)$mn));
                    $mpv = ($mp === '' || !ctype_digit($mp)) ? null : max(0, min(365, (int)$mp));
                    $up->execute([$rid, $a, $rg, $e, $hpv, $hdv, $ao === '' ? null : mb_substr($ao, 0, 200), $ro === '' ? null : mb_substr($ro, 0, 200), $mnv, $mpv]);

                    // Ablageorte je Gerät neu setzen: erst leeren, dann die angehakten schreiben.
                    // Keine Zeile = keine Selbst-Ablage, dann bleibt nur der persönliche Termin.
                    $pdo->prepare('DELETE FROM zhl_uebergabe_ablageort WHERE resource_id = ?')->execute([$rid]);
                    $gewaehlt = is_array($ablage[$rid] ?? null) ? $ablage[$rid] : [];
                    $insOrt = $pdo->prepare('INSERT INTO zhl_uebergabe_ablageort (resource_id, location_id, created_at) VALUES (?,?,NOW())');
                    foreach (array_map('intval', $gewaehlt) as $lid) {
                        if (!empty($ortIds[$lid])) {
                            $insOrt->execute([$rid, $lid]);
                        }
                    }
                    $n++;
                }
                $pdo->commit();
                $flash = $n . ' Geräte gespeichert.';
                zhl_audit_log(array_merge(zhl_audit_actor($session), [
                    'action' => 'uebergabe.save',
                    'entity_type' => 'config',
                    'detail' => ['devices' => $n],
                ]));
            } catch (Throwable $ex) {
                $pdo->rollBack();
                $flashErr = 'Speichern fehlgeschlagen: ' . $ex->getMessage();
            }
        }

        // Fehlt das Attribut, landen unten ALLE Geräte in der Sammelgruppe „(ohne Geräte-Typ)". Das
        // sah früher wie ein Datenfehler aus — deshalb sagen wir jetzt, woran es liegt.
        $typAttrId = zhl_geraete_typ_attr_id($pdo);
        if ($typAttrId <= 0 && $flashErr === null) {
            $flashErr = 'Das Ressourcen-Attribut „Geräte-Typ" existiert in dieser Installation nicht — '
                . 'deshalb steht unten jedes Gerät unter „(ohne Geräte-Typ)". Die Einstellungen je Gerät '
                . 'funktionieren trotzdem.';
        }
        $rows = $pdo->query(
            "SELECT r.resource_id AS rid, r.name AS name,
                    COALESCE(cav.attribute_value, '(ohne Geräte-Typ)') AS typ,
                    u.abholung, u.rueckgabe, u.einfuehrung, u.hauspost_allowed, u.hausdienst_allowed, u.abholort, u.rueckgabeort,
                    u.max_nutzung_tage, u.max_puffer_tage
             FROM resources r
             LEFT JOIN custom_attribute_values cav
                    ON cav.entity_id = r.resource_id AND cav.custom_attribute_id = " . $typAttrId . "
             LEFT JOIN zhl_uebergabe u ON u.resource_id = r.resource_id
             WHERE r.status_id = 1
             ORDER BY typ, r.name"
        )->fetchAll(PDO::FETCH_ASSOC);

        $byType = [];
        foreach ($rows as $r) {
            $byType[$r['typ']][] = $r;
        }

        // resource_id => [location_id => true]
        $ablageByRid = [];
        foreach ($pdo->query('SELECT resource_id, location_id FROM zhl_uebergabe_ablageort') as $a) {
            $ablageByRid[(int)$a['resource_id']][(int)$a['location_id']] = true;
        }

        // Legacy 'abholen' (und NULL/unbekannt) → im Editor als „persönlich" anzeigen, da der
        // Buchungspfad genau das jetzt erzwingt. Nur 'ablageort'/'nicht_noetig' sind entspannt.
        $normAbh = static fn(?string $v): string => in_array($v, ['ablageort', 'nicht_noetig'], true) ? $v : 'abholen_persoenlich';
        // Rückgabe-Default = 'abgeben' (am Rückgabeort); nur die 3 bekannten Werte zulassen.
        $normRueck = static fn(?string $v): string => in_array($v, ['abgeben_persoenlich', 'nicht_noetig'], true) ? $v : 'abgeben';
        $normEinf = static fn(?string $v): string => in_array($v, ['moeglich', 'notwendig'], true) ? $v : 'keine';

        $csrf = (string)$session->CSRFToken;
        $configured = count(array_filter($rows, static fn($r) => $r['abholung'] !== null));
        $total = count($rows);
        ?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Übergabe-Matrix — ZHL Medienausleihe</title>
    <link rel="stylesheet" href="assets/vendor/bootstrap/5.3.3/css/bootstrap.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/1.11.3/css/bootstrap-icons.min.css">
    <link rel="stylesheet" href="css/zhl-theme.css">
    <style>
        body { background:#f6f8f7; }
        .savebar { position:sticky; top:0; z-index:20; background:#fff; border-bottom:1px solid #e3eae6; }
        .typ-head { background:#eef3f0; }
        table.matrix td { vertical-align:middle; }
        table.matrix .form-select-sm, table.matrix .form-control-sm { min-width:130px; }
        .legend code { background:#eef3f0; padding:1px 5px; border-radius:4px; }
    </style>
</head>
<body>
<form method="post" action="zhl-uebergabe-admin.php">
<input type="hidden" name="<?= FormKeys::CSRF_TOKEN ?>" value="<?= $h($csrf) ?>">
<input type="hidden" name="action" value="save">

<div class="savebar py-2 mb-3">
  <div class="container d-flex justify-content-between align-items-center" style="max-width:1200px">
    <h1 class="h5 mb-0"><i class="bi bi-truck text-success"></i> Übergabe-Matrix
      <span class="text-muted fs-6 fw-normal">· <?= $configured ?>/<?= $total ?> Geräte konfiguriert</span>
    </h1>
    <div class="d-flex gap-2">
      <a class="btn btn-outline-secondary btn-sm" href="zhl-typeinfo-admin.php"><i class="bi bi-info-circle"></i> Info-Material</a>
      <a class="btn btn-outline-secondary btn-sm" href="zhl-audit.php"><i class="bi bi-journal-text"></i> Audit-Log</a>
      <button class="btn btn-success btn-sm" type="submit"><i class="bi bi-save"></i> Alle Änderungen speichern</button>
    </div>
  </div>
</div>

<div class="container pb-5" style="max-width:1200px">

  <?php if ($flash !== null): ?>
    <div class="alert alert-success py-2"><i class="bi bi-check-circle"></i> <?= $h($flash) ?></div>
  <?php endif; ?>
  <?php if ($flashErr !== null): ?>
    <div class="alert alert-danger py-2"><i class="bi bi-exclamation-triangle"></i> <?= $h($flashErr) ?></div>
  <?php endif; ?>

  <div class="alert alert-light border legend small">
    <b>So wirkt die Matrix auf die Buchung:</b>
    <ul class="mb-0 mt-1">
      <li><b>Übergabe-Modus</b> <code>Persönliche Abholung</code> = beim Buchen ist ein <b>Abholtermin Pflicht</b> (Terminplaner). <code>Am Ablageort</code> / <code>Nicht nötig</code> = kein Termin.</li>
      <li><b>Rückgabe-Modus</b> <code>Persönliche Rückgabe</code> = beim Buchen ist ein <b>Rückgabetermin Pflicht</b> (Terminplaner-Typ „Übergabe Medien"); die Reservierung läuft bis zum Rückgabetag. <code>Am Rückgabeort</code> / <code>Nicht nötig</code> = kein Termin (Rückgabe = Ausleihende).</li>
      <li><b>Sichere Vorgabe:</b> Geräte ohne Eintrag gelten als <b>Abholung Pflicht</b>, bis Sie sie hier bewusst lockern.</li>
      <li><b>Einweisung</b> <code>Notwendig</code> = ohne Zertifikat/Einführungstermin keine Buchung möglich.</li>
      <li><b>Hauspost-Versand</b> = dieses Gerät darf per Hauspost verschickt werden. Der Haken entscheidet allein, <b>unabhängig vom Übergabe-Modus</b> (auch bei „Am Ablageort" oder „Nicht nötig").</li>
      <li><b>Hausdienst</b> = große Teile (Flipchart, Pinnwand), die der Hausdienst einzeln anliefert und wieder abholt. Gleiches Formular wie Hauspost, eigener Haken.</li>
    </ul>
  </div>

  <?php foreach ($byType as $typ => $devices): ?>
    <div class="card shadow-sm mb-3">
      <div class="card-header typ-head fw-semibold py-2">
        <i class="bi bi-tag text-success"></i> <?= $h($typ) ?>
        <span class="text-muted fw-normal">· <?= count($devices) ?> Gerät<?= count($devices) === 1 ? '' : 'e' ?></span>
      </div>
      <div class="table-responsive">
        <table class="table table-sm table-hover matrix mb-0">
          <thead class="table-light">
            <tr>
              <th style="min-width:200px">Gerät</th>
              <th>Übergabe-Modus</th>
              <th>Rückgabe-Modus</th>
              <th>Einweisung</th>
              <th class="text-center" title="Kleine Geräte (z. B. Mikrofon) per Hauspost verschicken">Hauspost</th>
              <th class="text-center" title="Große Teile (Flipchart, Pinnwand) vom Hausdienst bringen lassen">Hausdienst</th>
              <th>Abholort</th>
              <th>Rückgabeort</th>
              <th title="Wo darf der Nutzer das Gerät selbst ablegen? Nichts angehakt = nur persönliche Rückgabe">Selbst ablegen</th>
              <th class="text-center" title="Max. Nutzungsdauer in Tagen — leer = globaler Standard">Max&nbsp;Tage</th>
              <th class="text-center" title="Max. Versatz Abholung/Rückgabe je Seite in Tagen — leer = globaler Standard">Puffer</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($devices as $d): $rid = (int)$d['rid']; $curAbh = $normAbh($d['abholung']); $curRueck = $normRueck($d['rueckgabe']); $curEinf = $normEinf($d['einfuehrung']); ?>
            <tr>
              <td>
                <?= $h($d['name']) ?>
                <?php if ($d['abholung'] === null): ?><span class="badge text-bg-warning ms-1" title="Noch nicht konfiguriert — gilt als Abholung Pflicht">neu</span><?php endif; ?>
              </td>
              <td>
                <select class="form-select form-select-sm" name="abholung[<?= $rid ?>]">
                  <?php foreach ($ABHOLUNG as $val => $label): ?>
                    <option value="<?= $h($val) ?>" <?= $curAbh === $val ? 'selected' : '' ?>><?= $h($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td>
                <select class="form-select form-select-sm" name="rueckgabe[<?= $rid ?>]">
                  <?php foreach ($RUECKGABE as $val => $label): ?>
                    <option value="<?= $h($val) ?>" <?= $curRueck === $val ? 'selected' : '' ?>><?= $h($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td>
                <select class="form-select form-select-sm" name="einfuehrung[<?= $rid ?>]">
                  <?php foreach ($EINF as $val => $label): ?>
                    <option value="<?= $h($val) ?>" <?= $curEinf === $val ? 'selected' : '' ?>><?= $h($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td class="text-center">
                <input class="form-check-input" type="checkbox" name="hauspost[<?= $rid ?>]" value="1" <?= !empty($d['hauspost_allowed']) ? 'checked' : '' ?>>
              </td>
              <td class="text-center">
                <input class="form-check-input" type="checkbox" name="hausdienst[<?= $rid ?>]" value="1" <?= !empty($d['hausdienst_allowed']) ? 'checked' : '' ?>>
              </td>
              <td><input class="form-control form-control-sm" type="text" name="abholort[<?= $rid ?>]" maxlength="200" value="<?= $h($d['abholort']) ?>" placeholder="z. B. Raum 4.2.38"></td>
              <td><input class="form-control form-control-sm" type="text" name="rueckgabeort[<?= $rid ?>]" maxlength="200" value="<?= $h($d['rueckgabeort']) ?>" placeholder="z. B. Rückgaberegal"></td>
              <td style="white-space:nowrap">
                <?php foreach ($ORTE as $o): $lid = (int)$o['id']; ?>
                  <label class="form-check form-check-inline me-2 mb-0">
                    <input class="form-check-input" type="checkbox" name="ablageort[<?= $rid ?>][]" value="<?= $lid ?>" <?= !empty($ablageByRid[$rid][$lid]) ? 'checked' : '' ?>>
                    <span class="form-check-label small"><?= $h($o['label']) ?></span>
                  </label>
                <?php endforeach; ?>
              </td>
              <td><input class="form-control form-control-sm text-center" type="number" min="1" max="3650" name="max_nutzung[<?= $rid ?>]" value="<?= $d['max_nutzung_tage'] !== null ? (int)$d['max_nutzung_tage'] : '' ?>" placeholder="Std" style="width:72px"></td>
              <td><input class="form-control form-control-sm text-center" type="number" min="0" max="365" name="max_puffer[<?= $rid ?>]" value="<?= $d['max_puffer_tage'] !== null ? (int)$d['max_puffer_tage'] : '' ?>" placeholder="Std" style="width:64px"></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endforeach; ?>

  <div class="d-flex justify-content-end">
    <button class="btn btn-success" type="submit"><i class="bi bi-save"></i> Alle Änderungen speichern</button>
  </div>
</div>
</form>
<script src="assets/vendor/bootstrap/5.3.3/js/bootstrap.bundle.min.js"></script>
</body>
</html>
        <?php
    }
}

$page = new ZhlUebergabeAdminPage();
$page->PageLoadWithChrome();
