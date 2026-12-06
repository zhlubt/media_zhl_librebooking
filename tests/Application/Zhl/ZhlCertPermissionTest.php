<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlCertPermission.php');

class ZhlCertPermissionTest extends TestBase
{
    public function testEnsureBookableForAllHoldersRaisesToFullPermission(): void
    {
        ZhlCertPermission::EnsureBookable($this->db);

        $this->assertCount(1, $this->db->_Commands);
        $cmd = $this->db->_Commands[0];
        $sql = $cmd->GetQuery();
        $this->assertStringStartsWith('INSERT INTO user_resource_permissions (user_id, resource_id, permission_type)', $sql);
        $this->assertStringContainsString('SELECT c.user_id, c.resource_id, ' . ResourcePermissionType::Full . ' FROM zhl_certificate c', $sql);
        $this->assertStringContainsString('c.expires_at IS NULL OR c.expires_at > UTC_TIMESTAMP()', $sql, 'nur gültige Zertifikate');
        $this->assertStringContainsString('JOIN users u ON u.user_id = c.user_id', $sql, 'verwaiste Zertifikatszeilen dürfen den INSERT nicht kippen');
        $this->assertStringContainsString('JOIN resources r ON r.resource_id = c.resource_id', $sql);
        $this->assertStringEndsWith('ON DUPLICATE KEY UPDATE permission_type = ' . ResourcePermissionType::Full, $sql, '„nur ansehen" wird angehoben');
        $this->assertStringNotContainsString('c.user_id =', $sql, 'ohne Nutzer: alle Inhaber');
        $this->assertSame(0, $cmd->Parameters->Count());
    }

    public function testEnsureBookableForOneUserBindsTheUserId(): void
    {
        ZhlCertPermission::EnsureBookable($this->db, 68);

        $cmd = $this->db->_Commands[0];
        $this->assertStringContainsString(' AND c.user_id = @certuid ON DUPLICATE KEY UPDATE', $cmd->GetQuery());
        $this->assertSame(1, $cmd->Parameters->Count());
        $this->assertSame('@certuid', $cmd->Parameters->Items(0)->Name);
        $this->assertSame(68, $cmd->Parameters->Items(0)->Value);
    }

    public function testPdoVariantUsesTheSameStatementWithPositionalParameter(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects($this->once())->method('execute')->with([68])->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('prepare')->with($this->callback(function (string $sql): bool {
            return str_starts_with($sql, 'INSERT INTO user_resource_permissions')
                && str_contains($sql, ' AND c.user_id = ? ON DUPLICATE KEY UPDATE permission_type = ' . ResourcePermissionType::Full);
        }))->willReturn($statement);

        ZhlCertPermission::EnsureBookablePdo($pdo, 68);
    }

    public function testPdoVariantForAllHoldersHasNoParameter(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects($this->once())->method('execute')->with([])->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('prepare')->with($this->callback(function (string $sql): bool {
            return !str_contains($sql, '?') && !str_contains($sql, 'c.user_id =');
        }))->willReturn($statement);

        ZhlCertPermission::EnsureBookablePdo($pdo);
    }
}
