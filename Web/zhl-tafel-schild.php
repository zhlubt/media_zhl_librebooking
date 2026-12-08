<?php
/**
 * ZHL iPad-Übersicht: druckfertiges A4-Schild mit QR-Code zur Übersicht (zhl-tafel.php), Paul 2026-12-08.
 *
 * Aufruf: zhl-tafel-schild.php (aus „Ablageorte und iPad“, Karte iPad-Übersicht).
 * Der QR-Code entsteht beim Aufruf aus dem aktuellen Link. Wird dort ein neuer Link erzeugt oder die
 * Übersicht abgeschaltet, gilt ein gedrucktes Schild nicht mehr und muss neu gedruckt werden.
 *
 * Nur IsAdmin: Den Link sehen und ändern nur Admins (wie in zhl-return-locations-admin.php).
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(__DIR__ . '/zhl-tafel-lib.php');

class ZhlTafelSchildPage extends SecurePage
{
    /** Kantenlänge des QR-Codes in Pixeln beim Rendern; gedruckt wird er per CSS auf 100 mm skaliert. */
    private const QR_SIZE_PX = 600;
    private const QR_MARGIN_MODULES = 1;

    public function __construct()
    {
        parent::__construct('');
    }

    public function PageLoad()
    {
        // Die Seite enthält den Link mit Token: nicht zwischenspeichern, nicht weiterreichen.
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex');

        $session = $this->server->GetUserSession();
        if (!$session->IsAdmin) {
            http_response_code(403);
            echo 'Nur für Admins: Den Link zur iPad-Übersicht sehen nur Admins.';
            return;
        }
        $token = zhl_tafel_token();
        if ($token === '') {
            http_response_code(404);
            echo 'Die iPad-Übersicht ist nicht eingerichtet. Bitte zuerst unter „Ablageorte und iPad“ einen Link erzeugen.';
            return;
        }
        $url = rtrim((string)Configuration::Instance()->GetScriptUrl(), '/') . '/zhl-tafel.php?k=' . $token;
        try {
            $writer = new \BaconQrCode\Writer(new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(self::QR_SIZE_PX, self::QR_MARGIN_MODULES),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            ));
            $qr = preg_replace('/^<\?xml[^>]*>\s*/', '', $writer->writeString($url)) ?? '';
        } catch (Throwable $e) {
            Log::Error('ZHL-TafelSchild: QR-Code nicht erzeugt: %s', $e);
            $qr = '';
        }
        if ($qr === '') {
            http_response_code(500);
            echo 'Der QR-Code konnte nicht erzeugt werden.';
            return;
        }
        $stand = (new DateTimeImmutable('now', zhl_tafel_tz()))->format('d.m.Y');
        ?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex">
<title>Schild: Was ist gerade ausgeliehen?</title>
<style>
  @page { size: A4 portrait; margin: 14mm; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "Myriad Pro", "Source Sans 3", system-ui, -apple-system, Arial, sans-serif; color: #1a1a1a;
         -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .sheet { width: 182mm; min-height: 265mm; margin: 0 auto; display: flex; flex-direction: column; }
  .bar { background: #009260; color: #fff; border-radius: 6mm; padding: 7mm 9mm; }
  .bar .ort { font-size: 15pt; opacity: .9; margin: 0 0 1mm; }
  .bar h1 { font-size: 34pt; line-height: 1.05; margin: 0; }
  .must { margin: 10mm 0 0; font-size: 20pt; line-height: 1.3; font-weight: 600; }
  .must span { color: #009260; }
  .why { margin: 3mm 0 0; font-size: 14pt; color: #444; }
  .main { display: flex; gap: 9mm; align-items: center; margin-top: 12mm; }
  .qr { flex: none; width: 100mm; text-align: center; }
  .qr .box { width: 100mm; height: 100mm; border: 1.2mm solid #009260; border-radius: 4mm; padding: 2mm; background: #fff; }
  .qr .box svg { width: 100%; height: 100%; display: block; }
  .qr .scan { font-size: 13pt; font-weight: 600; margin-top: 2mm; }
  ol { list-style: none; counter-reset: s; padding: 0; margin: 0; flex: 1; }
  ol li { counter-increment: s; position: relative; padding-left: 13mm; margin-bottom: 7mm; font-size: 15pt; line-height: 1.3; }
  ol li::before { content: counter(s); position: absolute; left: 0; top: -1mm; width: 9mm; height: 9mm; border-radius: 50%;
                  background: #009260; color: #fff; font-weight: 700; display: flex; align-items: center; justify-content: center; font-size: 13pt; }
  ol li small { display: block; font-size: 11.5pt; color: #555; }
  .after { margin-top: auto; border-top: .4mm solid #cfd8d3; padding-top: 4mm; font-size: 11pt; color: #444; line-height: 1.4; }
  .after .stand { font-size: 9.5pt; color: #777; margin-top: 2mm; }
  .foot { display: flex; justify-content: space-between; align-items: center; margin-top: 3mm; font-size: 10pt; color: #555; }
  .foot img { height: 10mm; }
  .noprint { text-align: center; margin: 6mm 0; font-family: system-ui, sans-serif; }
  @media print { .noprint { display: none; } }
</style>
</head>
<body>
<div class="noprint"><button onclick="window.print()">Drucken</button> · Tipp: im Druckdialog „Hintergrundgrafiken“ einschalten.</div>
<div class="sheet">
  <div class="bar">
    <p class="ort">Medienausleihe des ZHL · für das Team</p>
    <h1>Was ist gerade ausgeliehen?</h1>
  </div>

  <p class="must">QR-Code scannen und <span>sofort sehen</span>, welche Geräte unterwegs sind.</p>
  <p class="why">Dieselbe Übersicht wie auf dem iPad. Kein Konto und kein Passwort nötig.</p>

  <div class="main">
    <div class="qr">
      <div class="box"><?= $qr ?></div>
      <div class="scan">Mit dem Smartphone scannen</div>
    </div>
    <ol>
      <li>Verliehen<small>Welches Gerät bei wem ist und wann es zurückkommt.</small></li>
      <li>Ablageorte<small>Was im Cateringwagen und im Videostudio abgegeben wurde.</small></li>
      <li>Übergaben<small>Wer ausgegeben hat und wer die Rückgabe annimmt.</small></li>
      <li>Nächste Ausgaben<small>Was in den kommenden Tagen rausgeht.</small></li>
    </ol>
  </div>

  <div class="after">
    Die Übersicht zeigt Namen von Ausleihenden. Bitte das Schild nur dort aufhängen, wo das Team arbeitet.<br>
    Fragen: zhlmedien@uni-bayreuth.de
    <div class="stand">Gedruckt am <?= htmlspecialchars($stand, ENT_QUOTES, 'UTF-8') ?>. Wird unter „Ablageorte und iPad“ ein neuer Link erzeugt, gilt dieses Schild nicht mehr.</div>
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

$page = new ZhlTafelSchildPage();
$page->PageLoad();
