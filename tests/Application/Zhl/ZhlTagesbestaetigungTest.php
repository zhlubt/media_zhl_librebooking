<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTagesbestaetigung.php');

class ZhlTagesbestaetigungTest extends TestBase
{
    /** Paul 08.12.2026: genau diese Antworten je Art. */
    public function testAntwortenJeArt(): void
    {
        $this->assertSame(['persoenlich', 'vor_tuer', 'teilweise', 'nicht_abgeholt'],
            array_keys(ZhlTagesbestaetigung::OUTCOMES['pickup']));
        $this->assertSame(['zurueck', 'fehlt'], array_keys(ZhlTagesbestaetigung::OUTCOMES['return']));
        $this->assertSame(['gemacht', 'ausgefallen', 'nicht_noetig'], array_keys(ZhlTagesbestaetigung::OUTCOMES['einf']));
    }

    public function testAntwortPasstNurZurEigenenArt(): void
    {
        $this->assertTrue(ZhlTagesbestaetigung::IsValidOutcome('return', 'zurueck'));
        $this->assertFalse(ZhlTagesbestaetigung::IsValidOutcome('return', 'gemacht'));
        $this->assertFalse(ZhlTagesbestaetigung::IsValidOutcome('pickup', 'zurueck'));
        $this->assertFalse(ZhlTagesbestaetigung::IsValidOutcome('storno', 'zurueck'));
    }

    /** Abholtermin vor Einführungstermin vor Reservierungsbeginn. */
    public function testFaelligkeitNimmtDenErstenGesetztenZeitpunkt(): void
    {
        $this->assertSame('2026-12-09 09:00:00', ZhlTagesbestaetigung::DueAt(['2026-12-09 09:00:00', '2026-12-09 10:00:00', '2026-12-09 07:00:00']));
        $this->assertSame('2026-12-09 07:00:00', ZhlTagesbestaetigung::DueAt([null, '', '2026-12-09 07:00:00']));
        $this->assertNull(ZhlTagesbestaetigung::DueAt([null, null]));
    }

    /** Rückgabe ohne eigenen Termin geht an die Person der Ausgabe. */
    public function testZustaendigkeitFaelltAufAusgabeZurueck(): void
    {
        $this->assertSame(12, ZhlTagesbestaetigung::StaffFor([null, '12', 13]));
        $this->assertSame(13, ZhlTagesbestaetigung::StaffFor([0, null, 13]));
        $this->assertSame(0, ZhlTagesbestaetigung::StaffFor([null, 0]));
    }

    public function testFensterVomStichtagBisJetzt(): void
    {
        $cut = '2026-12-08 16:00:00';
        $now = '2026-12-09 15:00:00';
        $this->assertTrue(ZhlTagesbestaetigung::InWindow('2026-12-08 16:00:00', $cut, $now));
        $this->assertTrue(ZhlTagesbestaetigung::InWindow('2026-12-09 15:00:00', $cut, $now));
        $this->assertFalse(ZhlTagesbestaetigung::InWindow('2026-12-08 15:59:59', $cut, $now), 'vor dem Stichtag = Altbestand');
        $this->assertFalse(ZhlTagesbestaetigung::InWindow('2026-12-09 15:00:01', $cut, $now), 'noch nicht fällig');
        $this->assertFalse(ZhlTagesbestaetigung::InWindow(null, $cut, $now));
    }

    /** Je Person eine Mail; ohne (gültige) Adresse ans Team-Postfach (Schlüssel ''). */
    public function testGruppierungNachEmpfaenger(): void
    {
        $members = [
            12 => ['name' => 'Ashqi Ahmed', 'email' => 'Ashqi.Ahmed@uni-bayreuth.de'],
            2 => ['name' => 'Paul Dölle', 'email' => null],
            3 => ['name' => 'Kaputt', 'email' => 'keine-adresse'],
        ];
        $items = [
            ['key' => 'a', 'staffId' => 12],
            ['key' => 'b', 'staffId' => 2],
            ['key' => 'c', 'staffId' => 0],
            ['key' => 'd', 'staffId' => 12],
            ['key' => 'e', 'staffId' => 3],
            ['key' => 'f', 'staffId' => 99],
        ];

        $g = ZhlTagesbestaetigung::GroupByRecipient($items, $members);

        $this->assertSame(['ashqi.ahmed@uni-bayreuth.de', ''], array_keys($g));
        $this->assertSame(['a', 'd'], array_column($g['ashqi.ahmed@uni-bayreuth.de']['items'], 'key'));
        $this->assertSame('Ashqi Ahmed', $g['ashqi.ahmed@uni-bayreuth.de']['name']);
        $this->assertSame(['b', 'c', 'e', 'f'], array_column($g['']['items'], 'key'));
    }

    public function testFormularSchluesselRundreiseUndAbwehr(): void
    {
        $key = ZhlTagesbestaetigung::ItemKey('einf', '6b17f2930e810776235762', 51);
        $this->assertSame(['einf', '6b17f2930e810776235762', 51], ZhlTagesbestaetigung::ParseItemKey($key));
        $this->assertNull(ZhlTagesbestaetigung::ParseItemKey("pickup|x' OR 1=1|0"));
        $this->assertNull(ZhlTagesbestaetigung::ParseItemKey('storno|abc|0'));
        $this->assertNull(ZhlTagesbestaetigung::ParseItemKey('pickup|abc|-1'));
        $this->assertNull(ZhlTagesbestaetigung::ParseItemKey('pickup|abc'));
    }

    /** „fehlt" hält den Punkt offen; nur gemacht/nicht nötig bringen das Zertifikat. */
    public function testFolgenDerAntworten(): void
    {
        $this->assertSame(['fehlt'], ZhlTagesbestaetigung::STILL_OPEN);
        $this->assertSame(['gemacht', 'nicht_noetig'], ZhlTagesbestaetigung::EINF_GRANTS);
        $this->assertNotContains('nicht_abgeholt', ZhlTagesbestaetigung::PICKUP_SUCCESS);
    }
}
