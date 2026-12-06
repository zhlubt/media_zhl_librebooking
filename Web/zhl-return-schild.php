<?php
/**
 * ZHL Rückgabe am Ablageort: druckfertiges A4-Schild je Ort (Migration 040, Paul 2026-12-06).
 *
 * Aufruf: zhl-return-schild.php?loc=<location_id> (aus der Ablageort-Verwaltung).
 * Der QR kommt live aus zhl-return-qr.php, passt also immer zum aktuellen Token. Wird das Token
 * neu erzeugt, muss das Schild neu gedruckt werden.
 *
 * Nur fürs ZHL-Team (Admin-Rollen). SecurePage.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(__DIR__ . '/zhl-return-lib.php');

class ZhlReturnSchildPage extends SecurePage
{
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
        $locId = (int)$this->GetQuerystring('loc');
        $location = zhl_return_location_by_id($locId);
        if ($location === null) {
            http_response_code(404);
            echo 'Unbekannter Ablageort.';
            return;
        }
        $h = fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $dropUrl = zhl_return_base_url() . 'zhl-return-drop.php?loc=' . rawurlencode((string)$location['qr_token']);
        ?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<title>Schild <?= $h((string)$location['label']) ?>: Medien zurückgeben</title>
<style>
  @page { size: A4 portrait; margin: 14mm; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "Myriad Pro", "Source Sans 3", system-ui, -apple-system, Arial, sans-serif; color: #1a1a1a; }
  .sheet { width: 182mm; min-height: 265mm; margin: 0 auto; display: flex; flex-direction: column; }
  .bar { background: #009260; color: #fff; border-radius: 6mm; padding: 7mm 9mm; }
  .bar .ort { font-size: 15pt; opacity: .9; margin: 0 0 1mm; }
  .bar h1 { font-size: 34pt; line-height: 1.05; margin: 0; }
  .must { margin: 10mm 0 0; font-size: 20pt; line-height: 1.3; font-weight: 600; }
  .must span { color: #009260; }
  .why { margin: 3mm 0 0; font-size: 14pt; color: #444; }
  .main { display: flex; gap: 9mm; align-items: center; margin-top: 14mm; }
  .qr { flex: none; width: 96mm; text-align: center; }
  .qr img { width: 96mm; height: 96mm; border: 1.2mm solid #009260; border-radius: 4mm; padding: 2mm; background: #fff; }
  .qr .scan { font-size: 13pt; font-weight: 600; margin-top: 2mm; }
  ol { list-style: none; counter-reset: s; padding: 0; margin: 0; flex: 1; }
  ol li { counter-increment: s; position: relative; padding-left: 13mm; margin-bottom: 8mm; font-size: 16pt; line-height: 1.3; }
  ol li::before { content: counter(s); position: absolute; left: 0; top: -1mm; width: 9mm; height: 9mm; border-radius: 50%;
                  background: #009260; color: #fff; font-weight: 700; display: flex; align-items: center; justify-content: center; font-size: 13pt; }
  ol li small { display: block; font-size: 12pt; color: #555; }
  .after { margin-top: auto; border-top: .4mm solid #cfd8d3; padding-top: 4mm; font-size: 11pt; color: #444; }
  .after .url { font-family: ui-monospace, Menlo, monospace; font-size: 8pt; color: #777; word-break: break-all; margin-top: 2mm; }
  .foot { display: flex; justify-content: space-between; align-items: center; margin-top: 3mm; font-size: 10pt; color: #555; }
  .foot img { height: 10mm; }
  .noprint { text-align: center; margin: 6mm 0; font-family: system-ui, sans-serif; }
  @media print { .noprint { display: none; } }
</style>
</head>
<body>
<div class="noprint"><button onclick="window.print()">Drucken</button> · Tipp: im Druckdialog „Ränder: Standard" und „Hintergrundgrafiken" einschalten.</div>
<div class="sheet">
  <div class="bar">
    <p class="ort"><?= $h((string)$location['label']) ?> · Rückgabe ohne Konto</p>
    <h1>Medien hier zurückgeben</h1>
  </div>

  <p class="must">Bitte <span>immer</span> den QR-Code scannen, wenn Sie hier etwas ablegen.</p>
  <p class="why">Nur so weiß das ZHL-Medienteam, dass hier etwas liegt, und kann es an die nächste Person ausgeben.</p>

  <div class="main">
    <div class="qr">
      <img src="zhl-return-qr.php?loc=<?= (int)$location['id'] ?>" alt="QR-Code">
      <div class="scan">Mit dem Smartphone scannen</div>
    </div>
    <ol>
      <li>QR-Code scannen<small>Kein Konto und kein Passwort nötig.</small></li>
      <li>Medien ablegen und Fotos machen<small>Ein oder mehrere Fotos, auf denen alles zu sehen ist.</small></li>
      <li>Abgelegte Geräte ankreuzen und hochladen<small>Gerät nicht in der Liste? Kurz beschreiben.</small></li>
      <li>Optional: Uni-E-Mail angeben<small>Dann kommt der Abgabe-Beleg mit Foto per Mail.</small></li>
    </ol>
  </div>

  <div class="after">
    Das Team prüft die Abgabe und räumt alles zurück. Danach bekommt das Konto, das ausgeliehen hat,
    eine Bestätigung, und die Ausleihe ist abgeschlossen. Fragen: zhlmedien@uni-bayreuth.de
    <div class="url"><?= $h($dropUrl) ?></div>
  </div>
  <div class="foot">
    <span>Medienausleihe des ZHL · Universität Bayreuth</span>
    <img src="img/ZHL-Logo-Text_Side-Green-Background.png" alt="ZHL">
  </div>
</div>
</body>
</html>
        <?php
    }
}

$page = new ZhlReturnSchildPage();
$page->PageLoad();
