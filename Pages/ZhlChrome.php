<?php

/**
 * Grünes Menü (globalheader.tpl / globalfooter.tpl) für ZHL-Seiten mit eigenem HTML.
 *
 * Viele ZHL-Admin-Seiten geben ein komplettes eigenes HTML-Dokument aus (eigener <head>, eigenes
 * Bootstrap). Ihnen fehlte das Menü oben; wer dort landete, kam teils nicht mehr zurück (Paul,
 * 08.12.2026). Statt jede Seite auf ein Smarty-Template umzubauen, bettet dieser Baustein die fertige
 * Ausgabe der Seite in Kopf und Fuß ein:
 *   - <title> wird zum Seitentitel („Medienausleihe ZHL - <Seite>“, wie bei den Template-Seiten),
 *   - <style>, <script> und weitere <link> aus dem eigenen <head> bleiben erhalten,
 *   - Meta-Tags, Bootstrap, Bootstrap-Icons und zhl-theme.css entfallen (lädt der Kopf schon),
 *   - der <body>-Inhalt kommt unverändert in den Hauptbereich.
 * Reine Textmeldungen („Buchung nicht gefunden.“, „Nur für das ZHL-Team“) erscheinen als Hinweis im
 * selben Layout, damit man auch von dort über das Menü weiterkommt.
 * Unverändert bleiben: Ausgaben, die das Menü schon haben (Template-Seiten), Weiterleitungen,
 * Downloads und alles, was kein HTML ist.
 *
 * Nutzung: in der Seitenklasse (extends SecurePage) `use ZhlChrome;` und im Web-Einstieg
 * `$page->PageLoadWithChrome();` statt `$page->PageLoad();`.
 */
trait ZhlChrome
{
    public function PageLoadWithChrome(): void
    {
        ob_start();
        try {
            $this->PageLoad();
        } finally {
            $out = (string)ob_get_clean();
        }
        echo $this->ZhlChromeWrap($out, headers_list());
    }

    /**
     * @param string[] $headers gesendete Header (headers_list()), für Weiterleitung/Content-Type
     */
    public function ZhlChromeWrap(string $html, array $headers = []): string
    {
        if (str_contains($html, 'zhl-navbar') || !self::zhlChromeIsHtmlResponse($headers)) {
            return $html;
        }
        $hasDoc = preg_match('~<head\b[^>]*>(.*?)</head>~is', $html, $head)
            && preg_match('~<body\b[^>]*>(.*)</body>~is', $html, $body);

        if ($hasDoc) {
            $title = '';
            if (preg_match('~<title\b[^>]*>(.*?)</title>~is', $head[1], $t)) {
                $title = trim(html_entity_decode(strip_tags($t[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            $extraHead = trim((string)preg_replace([
                '~<meta\b[^>]*>~i',
                '~<title\b[^>]*>.*?</title>~is',
                '~<link\b[^>]*(bootstrap|zhl-theme)[^>]*>~i',
            ], '', $head[1]));
            $content = $body[1];
        } else {
            $text = trim($html);
            // Nur kurze Klartext-Meldungen einbetten, nichts Unbekanntes (JSON, Fragmente).
            if ($text === '' || strlen($text) > 2000 || $text[0] === '{' || $text[0] === '[' || str_contains($text, '<')) {
                return $html;
            }
            $title = mb_substr($text, 0, 80);
            $extraHead = '';
            $content = '<div class="container py-4" style="max-width:860px">'
                . '<div class="alert alert-warning">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>'
                . '<a class="btn btn-outline-secondary" href="javascript:history.back()">Zurück</a>'
                . '</div>';
        }

        // Einheitlich wie die Template-Seiten: „<App-Titel> - <Seite>“; alte Zusätze „— ZHL Medienausleihe“ weg.
        $title = trim((string)preg_replace('~\s*(—|–|:|-)\s*ZHL Medienausleihe\s*$~u', '', $title));
        $appTitle = (string)Configuration::Instance()->GetKey(ConfigKeys::APP_TITLE);
        $appTitle = $appTitle !== '' ? $appTitle : 'LibreBooking';
        // Smarty maskiert hier nicht automatisch, globalheader.tpl gibt {$Title} roh aus.
        $this->smarty->assign('Title', htmlspecialchars($appTitle . ($title !== '' ? ' - ' . $title : ''), ENT_QUOTES, 'UTF-8'));
        $this->smarty->assign('TitleKey', '');
        $this->smarty->assign('HideNavBar', false);

        return $this->smarty->fetch('globalheader.tpl')
            . ($extraHead !== '' ? $extraHead . "\n" : '')
            . '<div class="zhl-addon-page">' . $content . '</div>'
            . $this->smarty->fetch('globalfooter.tpl');
    }

    /** @param string[] $headers */
    private static function zhlChromeIsHtmlResponse(array $headers): bool
    {
        foreach ($headers as $h) {
            if (stripos($h, 'Location:') === 0) {
                return false;
            }
            if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'text/html') === false) {
                return false;
            }
        }
        return true;
    }
}
