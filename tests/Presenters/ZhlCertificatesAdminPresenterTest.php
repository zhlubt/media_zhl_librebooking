<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'Presenters/ZhlCertificatesAdminPresenter.php');

class ZhlCertificatesAdminPresenterTest extends TestBase
{
    private array $postBackup = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->postBackup = $_POST;
    }

    public function tearDown(): void
    {
        $_POST = $this->postBackup;
        parent::tearDown();
    }

    /** @return string[] */
    private function queries(): array
    {
        return array_map(static fn ($cmd) => $cmd->GetQuery(), $this->db->_Commands);
    }

    /** Fall 02.12.2026: Zertifikat vergeben, Buchung scheiterte am fehlenden nativen Buchungsrecht. */
    public function testGrantRebuildsProjectionAndThenEnsuresBookingPermission(): void
    {
        $_POST = ['action' => 'grant', 'type_id' => '1', 'user_ref' => 'person@uni-bayreuth.de'];
        $this->db->SetRow(0, [['user_id' => 68]]);

        $message = (new ZhlCertificatesAdminPresenter(null))->HandlePost();

        $this->assertSame('Zertifikat zugewiesen.', $message);
        $queries = $this->queries();
        $this->assertCount(5, $queries);
        $this->assertStringContainsString('INSERT INTO zhl_cert_grant', $queries[1]);
        $this->assertSame('DELETE FROM zhl_certificate', $queries[2]);
        $this->assertStringStartsWith('INSERT INTO zhl_certificate', $queries[3]);
        $this->assertStringStartsWith('INSERT INTO user_resource_permissions', $queries[4], 'Buchungsrecht erst NACH der Projektion');
        $this->assertStringNotContainsString('c.user_id =', $queries[4], 'globaler Neuaufbau, also alle Inhaber');
    }

    /** Neues Gerät an einem Zertifikat: alle bisherigen Inhaber müssen es buchen können. */
    public function testAddResourceEnsuresBookingPermissionForExistingHolders(): void
    {
        $_POST = ['action' => 'add_resource', 'type_id' => '6', 'resource_id' => '53'];

        (new ZhlCertificatesAdminPresenter(null))->HandlePost();

        $queries = $this->queries();
        $this->assertStringStartsWith('INSERT INTO user_resource_permissions', end($queries));
    }

    public function testUnknownUserGrantsNothing(): void
    {
        $_POST = ['action' => 'grant', 'type_id' => '1', 'user_ref' => 'unbekannt@uni-bayreuth.de'];
        $this->db->SetRow(0, []);

        $message = (new ZhlCertificatesAdminPresenter(null))->HandlePost();

        $this->assertStringContainsString('nicht gefunden', $message);
        $this->assertCount(1, $this->db->_Commands);
    }
}
