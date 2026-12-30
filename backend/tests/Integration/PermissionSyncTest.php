<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\PermissionSynchronizer;
use app\auth\Support\PermissionCatalog;

#[CoversNothing]
final class PermissionSyncTest extends BaseTestCase
{
    use AuthTableSnapshot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->snapshotAuthTables();
        $this->clearAuthTables();
    }

    protected function tearDown(): void
    {
        $this->restoreAuthTables();
        parent::tearDown();
    }

    private function codes(): array
    {
        return [
            ['code' => 'sys.alpha.read', 'name' => 'A', 'module' => 'sys'],
            ['code' => 'sys.alpha.write', 'name' => 'B', 'module' => 'sys'],
            ['code' => 'auth.alpha.read', 'name' => 'C', 'module' => 'auth'],
        ];
    }

    private function permCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM sys_permission')->fetchColumn();
    }

    public function testFirstSyncInsertsAll(): void
    {
        $stats = (new PermissionSynchronizer())->sync($this->codes());

        $this->assertSame(3, $stats['inserted']);
        $this->assertSame(3, $this->permCount());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM sys_permission WHERE is_deprecated=1')->fetchColumn());
    }

    public function testRepeatIsIdempotent(): void
    {
        $s = new PermissionSynchronizer();
        $s->sync($this->codes());
        $stats = $s->sync($this->codes());

        $this->assertSame(0, $stats['inserted']);
        $this->assertSame(3, $stats['unchanged']);
        $this->assertSame(3, $this->permCount());
    }

    public function testUpdatesNameAndModule(): void
    {
        $s = new PermissionSynchronizer();
        $s->sync($this->codes());
        $codes = $this->codes();
        $codes[0]['name'] = 'A-new';

        $stats = $s->sync($codes);

        $this->assertSame(1, $stats['updated']);
        $this->assertSame(
            'A-new',
            $this->pdo->query("SELECT name FROM sys_permission WHERE code='sys.alpha.read'")->fetchColumn()
        );
    }

    public function testRestoresDeprecatedWhenRedeclared(): void
    {
        $s = new PermissionSynchronizer();
        $s->sync($this->codes());
        $this->pdo->exec("UPDATE sys_permission SET is_deprecated=1 WHERE code='sys.alpha.write'");

        $stats = $s->sync($this->codes());

        $this->assertSame(1, $stats['restored']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT is_deprecated FROM sys_permission WHERE code='sys.alpha.write'")->fetchColumn());
    }

    public function testRemovedDeclarationIsDeprecatedNotDeleted(): void
    {
        $s = new PermissionSynchronizer();
        $s->sync($this->codes());
        $codes = array_slice($this->codes(), 0, 2);

        $stats = $s->sync($codes);

        $this->assertSame(1, $stats['deprecated']);
        $this->assertSame(3, $this->permCount(), '不得物理删除');
        $this->assertSame(1, (int) $this->pdo->query("SELECT is_deprecated FROM sys_permission WHERE code='auth.alpha.read'")->fetchColumn());
    }

    public function testEmptyCatalogRejectedWithoutDbChange(): void
    {
        $s = new PermissionSynchronizer();
        $s->sync($this->codes());
        $before = $this->permCount();

        try {
            $s->sync([]);
            $this->fail('空权限目录必须拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('为空', $e->getMessage());
        }

        $this->assertSame($before, $this->permCount());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM sys_permission WHERE is_deprecated=1')->fetchColumn());
    }

    public function testInvalidAndDuplicateCodesRejected(): void
    {
        $s = new PermissionSynchronizer();
        foreach ([
            [['code' => 'Bad.Code', 'name' => 'x', 'module' => 'Bad']],
            [['code' => 'sys.a.read', 'name' => 'x', 'module' => 'sys'], ['code' => 'sys.a.read', 'name' => 'y', 'module' => 'sys']],
        ] as $bad) {
            try {
                $s->sync($bad);
                $this->fail('非法/重复权限码必须拒绝');
            } catch (RuntimeException $e) {
                $this->assertInstanceOf(RuntimeException::class, $e);
            }
        }
        $this->assertSame(0, $this->permCount());
    }

    public function testRoleBindingsUntouched(): void
    {
        $s = new PermissionSynchronizer();
        $s->sync($this->codes());
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('r','r',0,1)");
        $rid = (int) $this->pdo->lastInsertId();
        $pid = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='sys.alpha.read'")->fetchColumn();
        $this->pdo->exec("INSERT INTO sys_role_permission (role_id, permission_id) VALUES ({$rid},{$pid})");

        $s->sync($this->codes());

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sys_role_permission')->fetchColumn());
    }

    public function testCatalogContainsBaselineCodes(): void
    {
        $codes = array_column(PermissionCatalog::all(), 'code');
        $this->assertCount(44, $codes);
        $this->assertContains('marketing.exchange.read', $codes);
        $this->assertContains('marketing.exchange.verify', $codes);
        foreach (['read','create','update','delete','publish'] as $action) {
            $this->assertContains('marketing.product.' . $action, $codes);
        }
        $this->assertContains('sys.member.level_manage', $codes);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $this->assertContains('sys.member.' . $action, $codes);
        }
        $this->assertContains('sys.user.delete', $codes);
        $this->assertContains('sys.audit.read', $codes);
        $this->assertContains('sys.user.reset_password', $codes);
        $this->assertContains('auth.session.revoke', $codes);
    }
}
