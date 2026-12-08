<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlEinfuehrungErfahrung.php');

class ZhlEinfuehrungErfahrungTest extends TestBase
{
    public function setUp(): void
    {
        parent::setUp();
        ZhlEinfuehrungErfahrung::ResetCache();
    }

    /** Fall 01.12.2026: DJI mic 2 und 4 ausgeliehen, jetzt DJI mic 1 und 3 → keine Einführung. */
    public function testFruehereAusleiheDesselbenModellsZaehlt(): void
    {
        $keys = [45 => 'modell:dji mic', 46 => 'modell:dji mic', 47 => 'modell:dji mic', 57 => 'modell:dji mic'];

        $out = ZhlEinfuehrungErfahrung::Entscheide([45, 47], [], [46, 57], $keys);

        $this->assertSame([45 => true, 47 => true], $out);
    }

    public function testAnderesModellZaehltNicht(): void
    {
        $keys = [15 => 'modell:insta360 x3', 51 => 'modell:insta360 x4'];

        $this->assertSame([], ZhlEinfuehrungErfahrung::Entscheide([51], [], [15], $keys));
    }

    public function testOhneMediumSchluesselZaehltNurDasGeraetSelbst(): void
    {
        $this->assertSame([7 => true], ZhlEinfuehrungErfahrung::Entscheide([7, 8], [], [7], []));
    }

    public function testZertifikatZaehltWieBisher(): void
    {
        $this->assertSame([21 => true], ZhlEinfuehrungErfahrung::Entscheide([21, 22], [21], [], []));
    }

    public function testMediumKeyModellVorTyp(): void
    {
        $this->assertSame('modell:dji mic', ZhlEinfuehrungErfahrung::MediumKey(' DJI Mic ', 'Funkmikrofon'));
        $this->assertSame('typ:funkmikrofon', ZhlEinfuehrungErfahrung::MediumKey('', 'Funkmikrofon'));
        $this->assertNull(ZhlEinfuehrungErfahrung::MediumKey(null, '  '));
    }

    /** Datenbankpfad: Zertifikat fehlt, frühere Ausleihe eines anderen DJI Mic → erfahren. */
    public function testErfahreneGeraeteAusDatenbank(): void
    {
        $this->db->SetRow(0, []);
        $this->db->SetRow(1, [['resource_id' => 57]]);
        $this->db->SetRow(2, [
            ['entity_id' => 47, 'display_label' => 'Modell', 'attribute_value' => 'DJI Mic'],
            ['entity_id' => 57, 'display_label' => 'Modell', 'attribute_value' => 'DJI Mic'],
        ]);

        $out = ZhlEinfuehrungErfahrung::ErfahreneGeraete($this->db, 193, [47], '6b0ecf69ee7e4807479855');

        $this->assertSame([47 => true], $out);
        $queries = array_map(static fn ($cmd) => $cmd->GetQuery(), $this->db->_Commands);
        $this->assertStringContainsString('zhl_certificate', $queries[0]);
        // Angelegt oder wartend (Tagesbestätigung 08.12.2026), „nicht abgeholt" zählt nicht.
        $this->assertStringContainsString('s.status_id IN (1, 3)', $queries[1]);
        $this->assertStringContainsString("b.outcome = 'nicht_abgeholt'", $queries[1]);
        $this->assertStringContainsString('i.end_date < UTC_TIMESTAMP()', $queries[1]);
        $this->assertStringContainsString('i.reference_number <> @ref', $queries[1]);
    }

    /** Ohne frühere Ausleihe und ohne Zertifikat bleibt die Einführung, die Attribute werden gar nicht geladen. */
    public function testOhneAusleiheKeineErfahrung(): void
    {
        $this->db->SetRow(0, []);
        $this->db->SetRow(1, []);

        $this->assertFalse(ZhlEinfuehrungErfahrung::IstErfahren($this->db, 193, 47));
        $this->assertCount(2, $this->db->_Commands);
    }

    /** Pool-/Paketlogik prüft je Kandidat: Verlauf und Modelle nur einmal laden, Zertifikat je Prüfung. */
    public function testVerlaufUndModelleWerdenProRequestNurEinmalGeladen(): void
    {
        $this->db->SetRow(0, []);
        $this->db->SetRow(1, [['resource_id' => 57]]);
        $this->db->SetRow(2, [
            ['entity_id' => 45, 'display_label' => 'Modell', 'attribute_value' => 'DJI Mic'],
            ['entity_id' => 57, 'display_label' => 'Modell', 'attribute_value' => 'DJI Mic'],
        ]);
        $this->db->SetRow(3, []);

        $this->assertTrue(ZhlEinfuehrungErfahrung::IstErfahren($this->db, 193, 45));
        $this->assertTrue(ZhlEinfuehrungErfahrung::IstErfahren($this->db, 193, 57));

        $queries = array_map(static fn ($cmd) => $cmd->GetQuery(), $this->db->_Commands);
        $this->assertCount(4, $queries);
        $this->assertStringContainsString('zhl_certificate', $queries[3]);
    }
}
