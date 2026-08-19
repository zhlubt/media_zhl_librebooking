<?php

require_once(ROOT_DIR . 'lib/Email/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlEmailLayout.php');

/**
 * ZHL — Benachrichtigung, wenn das Medien-Team eine Buchung in der Buchungsakte ändert
 * (verlängert, genehmigt, storniert/abgelehnt).
 *
 * Empfänger: Ausleihende:r (To), Medien-Team + handelnde:r Admin (CC) — „alle Beteiligten".
 * Die für die Übergabe zuständige Hilfskraft steckt im Terminplaner und hat im
 * Buchungssystem keine E-Mail-Adresse; sie erfährt Änderungen über den Terminplaner.
 *
 * EmailMessage-Subklassen-Falle: ausschließlich zhl-präfixierte Properties (vgl. ZhlHauspostEmail).
 */
class ZhlBuchungAenderungEmail extends EmailMessage
{
    public const KIND_EXTENDED = 'verlaengert';
    public const KIND_APPROVED = 'genehmigt';
    public const KIND_CANCELLED = 'storniert';

    private $zhlTo;      // EmailAddress[]
    private $zhlCc;      // EmailAddress[]
    private $zhlKind;
    private $zhlTitel;
    private $zhlRef;
    private $zhlBody;

    /**
     * @param EmailAddress[] $to
     * @param EmailAddress[] $cc
     * @param string $kind eine der KIND_*-Konstanten
     * @param string $titel Titel/Vorhaben der Buchung
     * @param string $ref Buchungsnummer
     * @param string $body fertiger Klartext-Body
     */
    public function __construct(array $to, array $cc, string $kind, string $titel, string $ref, string $body, $language = null)
    {
        $this->zhlTo = $to;
        $this->zhlCc = $cc;
        $this->zhlKind = $kind;
        $this->zhlTitel = $titel;
        $this->zhlRef = $ref;
        $this->zhlBody = $body;
        parent::__construct($language);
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
        $t = $this->zhlTitel !== '' ? ': ' . $this->zhlTitel : '';
        switch ($this->zhlKind) {
            case self::KIND_APPROVED:
                return 'ZHL Medienausleihe — Buchung bestätigt' . $t;
            case self::KIND_CANCELLED:
                return 'ZHL Medienausleihe — Buchung storniert' . $t;
            default:
                return 'ZHL Medienausleihe — Ausleihe verlängert' . $t;
        }
    }

    public function Body()
    {
        return ZhlEmailLayout::WrapText([
            'eyebrow' => 'ZHL Medienausleihe',
            'title' => $this->Subject(),
            'subtitle' => 'Buchungsnummer ' . $this->zhlRef,
            'text' => $this->zhlBody,
        ]);
    }
}
