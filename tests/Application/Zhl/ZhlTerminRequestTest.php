<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTerminRequest.php');

class ZhlTerminRequestTest extends TestBase
{
    /** Terminzusage „sofort buchbar": nach Grant + Projektion muss das native Buchungsrecht für genau diesen Nutzer folgen. */
    public function testGrantCertificateForResourceAlsoEnsuresBookingPermission(): void
    {
        $this->db->SetRow(0, [['cert_type_id' => 1]]);

        $granted = ZhlTerminRequest::GrantCertificateForResource($this->db, 324, 21, 29);

        $this->assertTrue($granted);
        $queries = array_map(static fn ($cmd) => $cmd->GetQuery(), $this->db->_Commands);
        $this->assertCount(4, $queries);
        $this->assertStringContainsString('INSERT INTO zhl_cert_grant', $queries[1]);
        $this->assertStringContainsString('INSERT INTO zhl_certificate', $queries[2]);
        $this->assertStringStartsWith('INSERT INTO user_resource_permissions', $queries[3]);
        $this->assertStringContainsString('c.user_id = @certuid', $queries[3], 'nur der betroffene Nutzer, wie die Projektion');
        $this->assertSame(324, $this->db->_Commands[3]->Parameters->Items(0)->Value);
    }

    public function testNoCertificateTypeMeansNoPermissionChange(): void
    {
        $this->db->SetRow(0, []);

        $granted = ZhlTerminRequest::GrantCertificateForResource($this->db, 324, 72, 29);

        $this->assertFalse($granted);
        $this->assertCount(1, $this->db->_Commands, 'Gerät ohne Zertifikats-Einführung: nur die Typ-Abfrage');
    }
}
