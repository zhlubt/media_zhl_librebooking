<?php

/**
 * Grünes Menü (globalheader.tpl / globalfooter.tpl) für ZHL-Seiten mit eigenem HTML.
 *
 * Viele ZHL-Admin-Seiten geben ein komplettes eigenes HTML-Dokument aus (eigener <head>, eigenes
 * Bootstrap). Ihnen fehlte das Menü oben; wer dort landete, kam teils nicht mehr zurück (Paul,
 * 08.12.2026). Statt jede Seite auf ein Smarty-Template umzubauen, bettet dieser Baustein die fertige
 * Ausgabe der Seite in Kopf und Fuß ein:
 *   - <title> wird zum Seitentitel,
 *   - <style>, <script> und weitere <link> aus dem eigenen <head> bleiben erhalten,
 *   - Meta-Tags, Bootstrap, Bootstrap-Icons und zhl-theme.css entfallen (lädt der Kopf schon),
 *   - der <body>-Inhalt kommt unverändert in den Hauptbereich.
 * Ausgaben ohne <head>/<body> (Fehlertext, Weiterleitung, Download, JSON) bleiben unverändert.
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
        echo $this->ZhlChromeWrap($out);
    }

    public function ZhlChromeWrap(string $html): string
    {
        if (!preg_match('~<head\b[^>]*>(.*?)</head>~is', $html, $head)
            || !preg_match('~<body\b[^>]*>(.*)</body>~is', $html, $body)) {
            return $html;
        }
        $title = '';
        if (preg_match('~<title\b[^>]*>(.*?)</title>~is', $head[1], $t)) {
            $title = trim(html_entity_decode(strip_tags($t[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $extraHead = preg_replace([
            '~<meta\b[^>]*>~i',
            '~<title\b[^>]*>.*?</title>~is',
            '~<link\b[^>]*(bootstrap|zhl-theme)[^>]*>~i',
        ], '', $head[1]);

        // Smarty maskiert hier nicht automatisch, globalheader.tpl gibt {$Title} roh aus.
        $this->smarty->assign('Title', htmlspecialchars($title, ENT_QUOTES, 'UTF-8'));
        $this->smarty->assign('TitleKey', '');
        $this->smarty->assign('HideNavBar', false);

        return $this->smarty->fetch('globalheader.tpl')
            . trim((string)$extraHead) . "\n"
            . '<div class="zhl-addon-page">' . $body[1] . '</div>'
            . $this->smarty->fetch('globalfooter.tpl');
    }
}
