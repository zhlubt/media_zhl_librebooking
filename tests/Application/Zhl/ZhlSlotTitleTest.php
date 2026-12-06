<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlSlotTitle.php');

/**
 * Kalendertitel für Terminplaner-Buchungen (Paul, 2026-11-24): Vorgang und Gerät müssen im
 * Titel stehen, weil Kalender-Übersichten den Termintext nicht zeigen.
 */
class ZhlSlotTitleTest extends TestBase
{
    public function testEinGeraet()
    {
        $this->assertSame('Rückgabe Insta360 X4', ZhlSlotTitle::Build('Rückgabe', ['Insta360 X4']));
    }

    public function testZweiGeraeteStehenBeide()
    {
        $this->assertSame(
            'Abholung Insta360 X4, Rode Wireless GO II',
            ZhlSlotTitle::Build('Abholung', ['Insta360 X4', 'Rode Wireless GO II'])
        );
    }

    public function testAbDreiGeraetenNurDasErsteUndDieAnzahl()
    {
        $this->assertSame(
            'Abholung Insta360 X4 und 3 weitere',
            ZhlSlotTitle::Build('Abholung', ['Insta360 X4', 'Stativ', 'Gimbal', 'Mikrofon'])
        );
    }

    public function testLeereNamenUndUmbruecheFallenWeg()
    {
        $this->assertSame('Einführung Pocket Cam', ZhlSlotTitle::Build('Einführung', ['', "Pocket\n Cam", '  ']));
        $this->assertSame('Einführung', ZhlSlotTitle::Build('Einführung', []));
    }

    public function testZuLangeTitelWerdenGekuerzt()
    {
        $title = ZhlSlotTitle::Build('Abholung', [str_repeat('Ä', 300)]);
        $this->assertSame(ZhlSlotTitle::MAX_LENGTH, mb_strlen($title));
        $this->assertStringEndsWith('…', $title);
    }

    public function testAktenlinkNurMitHttpsBasis()
    {
        $this->assertSame(
            'https://media.zhl-ubt.de/Web/zhl-buchung-admin.php?ref=abc%2B1',
            ZhlSlotTitle::OwnerLink('https://media.zhl-ubt.de/Web/', 'abc+1')
        );
        $this->assertSame('', ZhlSlotTitle::OwnerLink('', 'abc'));
        $this->assertSame('', ZhlSlotTitle::OwnerLink('http://media.zhl-ubt.de/Web', 'abc'));
        $this->assertSame('', ZhlSlotTitle::OwnerLink('https://media.zhl-ubt.de/Web', ''));
    }
}
