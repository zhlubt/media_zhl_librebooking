<?php

require_once(ROOT_DIR . 'lib/Email/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlEmailLayout.php');

/**
 * ZHL Tagesbestätigung: 16-Uhr-Mail an die Person des Übergabetermins (CC Team-Postfach).
 * Fertiges HTML (ZhlTagesbestaetigung::MailHtml) im gemeinsamen ZHL-Layout.
 *
 * EmailMessage-Subklassen-Falle: KEINE Props mit Basisklassen-Namen, deshalb zhl-präfixiert.
 */
class ZhlTagesbestaetigungEmail extends EmailMessage
{
    private $zhlTo;
    private $zhlCc;
    private $zhlSubject;
    private $zhlBodyHtml;
    private $zhlSubtitle;
    private $zhlPersonal;

    /**
     * @param EmailAddress[] $to
     * @param EmailAddress[] $cc
     */
    public function __construct(array $to, array $cc, string $subject, string $subtitle, string $bodyHtml, bool $personal)
    {
        $this->zhlPersonal = $personal;
        $this->zhlTo = $to;
        $this->zhlCc = $cc;
        $this->zhlSubject = $subject;
        $this->zhlSubtitle = $subtitle;
        $this->zhlBodyHtml = $bodyHtml;
        parent::__construct(null);
    }

    public function To()
    {
        return $this->zhlTo;
    }

    public function CC()
    {
        return $this->zhlCc;
    }

    public function Subject()
    {
        return $this->zhlSubject;
    }

    public function Body()
    {
        return self::Render($this->zhlSubject, $this->zhlSubtitle, $this->zhlBodyHtml, $this->zhlPersonal);
    }

    /** Ganze Mail als HTML (auch für die Vorschau im Job). */
    public static function Render(string $subject, string $subtitle, string $bodyHtml, bool $personal): string
    {
        return ZhlEmailLayout::Wrap([
            'title' => $subject,
            'subtitle' => $subtitle,
            'bodyHtml' => $bodyHtml,
            'footer' => 'Automatische Nachricht der ZHL-Medienausleihe · Universität Bayreuth. '
                . ($personal
                    ? 'Du bekommst sie, weil du diese Übergabetermine im Terminplaner hattest; das Team-Postfach steht in CC.'
                    : 'Diese Übergaben haben keine zuständige Person mit hinterlegter Adresse.'),
        ]);
    }
}
