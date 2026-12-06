<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'Domain/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Reservation/namespace.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlVorlauf.php');
require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlResourceMinimumNoticeRuleAdd.php');

/**
 * Vorlauf-Toleranz (Nutzer-Entscheidung 2026-09-30): Die 7-Tage-Frist darf nicht auf die Minute
 * greifen, weil die Reservierung auf den Abholtag vorgezogen wird. 24 h Toleranz sind erlaubt.
 *
 * Die Reihenfolge der gefakten Reader ist die Aufrufreihenfolge von ZhlVorlauf::ToleranzSekunden():
 * zuerst zhl_uebergabe (Geräte-Override), danach zhl_settings (globaler Default).
 */
class ZhlVorlaufTest extends TestBase
{
    private const SIEBEN_TAGE = 604800;

    public function setUp(): void
    {
        parent::setup();
        ZhlVorlauf::CacheLeeren();
    }

    public function teardown(): void
    {
        ZhlVorlauf::CacheLeeren();
        parent::teardown();
    }

    private function gibToleranz(int $geraetStunden, string $globalStunden): void
    {
        $this->db->SetRow(0, [['vorlauf_toleranz_h' => $geraetStunden]]);
        $this->db->SetRow(1, [['v' => $globalStunden]]);
    }

    public function testGlobalerDefaultZiehtWennDasGeraetNullTraegt()
    {
        $this->gibToleranz(0, '24');

        $this->assertEquals(24 * 3600, ZhlVorlauf::ToleranzSekunden(48));
        $this->assertEquals(self::SIEBEN_TAGE - 24 * 3600, ZhlVorlauf::EffektiverVorlauf(48, self::SIEBEN_TAGE));
    }

    public function testGeraeteWertUeberschreibtDenGlobalenDefault()
    {
        $this->gibToleranz(48, '24');

        $this->assertEquals(48 * 3600, ZhlVorlauf::ToleranzSekunden(22));
        $this->assertEquals(5 * 86400, ZhlVorlauf::EffektiverVorlauf(22, self::SIEBEN_TAGE));
    }

    public function testOhneFristBleibtEsOhneFrist()
    {
        $this->gibToleranz(0, '24');

        $this->assertEquals(0, ZhlVorlauf::EffektiverVorlauf(29, 0));
    }

    public function testToleranzGroesserAlsFristLaeuftAufNullUndNichtInsNegative()
    {
        $this->gibToleranz(0, '240');

        $this->assertEquals(0, ZhlVorlauf::EffektiverVorlauf(56, 5 * 86400));
    }

    /** Der Fall aus dem Fehlerbericht: Abholung am siebten Tag morgens, Frist 7 Tage. */
    public function testAbholungAmSiebtenTagMorgensWirdAngenommen()
    {
        $this->gibToleranz(0, '24');

        $resource = new FakeBookableResource(48, 'All-in-One Video Kit');
        $resource->SetMinNoticeAdd((string)self::SIEBEN_TAGE);

        $reservation = new TestReservationSeries();
        $reservation->WithResource($resource);
        // Tagesbuchung am siebten Tag: Start am Tagesanfang, also ~16 h vor der rohen Frist.
        $start = Date::Now()->AddDays(7)->SetTime(new Time(0, 0, 0));
        $reservation->WithDuration(new DateRange($start, $start->AddDays(1)));

        $this->assertFalse(
            (new ResourceMinimumNoticeRuleAdd($this->fakeUser))->Validate($reservation, null)->IsValid(),
            'Vorbedingung: ohne Toleranz lehnt die native Regel genau diesen Fall ab'
        );
        $this->assertTrue(
            (new ZhlResourceMinimumNoticeRuleAdd($this->fakeUser))->Validate($reservation, null)->IsValid()
        );
    }

    /** Fünf Tage bleiben zu knapp — die Toleranz dehnt, sie schafft die Frist nicht ab. */
    public function testFuenfTageBleibenAbgelehnt()
    {
        $this->gibToleranz(0, '24');

        $resource = new FakeBookableResource(48, 'All-in-One Video Kit');
        $resource->SetMinNoticeAdd((string)self::SIEBEN_TAGE);

        $reservation = new TestReservationSeries();
        $reservation->WithResource($resource);
        $start = Date::Now()->AddDays(5)->SetTime(new Time(0, 0, 0));
        $reservation->WithDuration(new DateRange($start, $start->AddDays(1)));

        $this->assertFalse(
            (new ZhlResourceMinimumNoticeRuleAdd($this->fakeUser))->Validate($reservation, null)->IsValid()
        );
    }
}
