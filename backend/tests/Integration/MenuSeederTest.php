<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\MenuResolver;

#[CoversNothing]
final class MenuSeederTest extends BaseTestCase
{
    use AuthTableSnapshot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->snapshotAuthTables();
        $this->clearAuthTables();
        require_once dirname(__DIR__, 2) . '/database/seeds/SysMenuSeeder.php';
    }

    protected function tearDown(): void
    {
        $this->restoreAuthTables();
        parent::tearDown();
    }

    private function seed(): void
    {
        (new SysMenuSeeder())->run();
    }

    private function menus(): array
    {
        return $this->pdo->query('SELECT * FROM sys_menu ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testFreshSuperAdminCanOpenMarketingPages(): void
    {
        $seeds = dirname(__DIR__, 2) . '/database/seeds/';
        require_once $seeds . 'SysRoleSeeder.php';
        require_once $seeds . 'SysPermissionSeeder.php';
        require_once $seeds . 'SysRolePermissionSeeder.php';
        (new SysRoleSeeder())->run();
        (new SysPermissionSeeder())->run();
        (new SysRolePermissionSeeder())->run();
        $codes = $this->pdo->query("SELECT p.code FROM sys_permission p
            JOIN sys_role_permission rp ON rp.permission_id=p.id
            JOIN sys_role r ON r.id=rp.role_id WHERE r.code='super_admin'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('marketing.product.read', $codes);
        $this->assertContains('marketing.product.publish', $codes);
        $this->assertContains('marketing.coupon.read', $codes);
    }

    public function testFreshSeedUsesSystemAndMarketingDirectories(): void
    {
        $this->seed();

        $rows = $this->menus();
        $this->assertCount(11, $rows);
        $byPath = array_column($rows, null, 'path');
        $this->assertSame(0, (int) $byPath['/marketing']['parent_id']);
        $this->assertSame($byPath['/marketing']['id'], $byPath['/marketing/coupons']['parent_id']);
        $this->assertSame('marketing.coupon.read', $byPath['/marketing/coupons']['permission_code']);

        $root = array_values(array_filter($rows, fn (array $r): bool => $r['path'] === '/system'))[0];
        $this->assertSame(0, (int) $root['parent_id'], '根目录 parent_id 必须为 0');

        $children = array_values(array_filter($rows, fn (array $r): bool => str_starts_with($r['path'], '/system/')));
        $this->assertCount(6, $children);
        foreach ($children as $child) {
            $this->assertSame((int) $root['id'], (int) $child['parent_id'], $child['path']);
        }
        $audit = array_values(array_filter($rows, fn (array $r): bool => $r['path'] === '/system/audit'))[0];
        $this->assertSame('system/audit', $audit['component']);
        $this->assertSame('sys.audit.read', $audit['permission_code']);
        $this->assertSame((int) $root['id'], (int) $audit['parent_id']);

        $sessions = array_values(array_filter($rows, fn (array $r): bool => $r['path'] === '/system/sessions'))[0];
        $this->assertSame('system/sessions', $sessions['component']);
        $this->assertSame('sys.session.read', $sessions['permission_code']);
        $this->assertSame((int) $root['id'], (int) $sessions['parent_id']);
    }

    public function testRepeatSeedIsIdempotent(): void
    {
        $this->seed();
        $first = $this->menus();
        $this->seed();

        $this->assertSame(count($first), count($this->menus()), '重复执行不得产生重复菜单');
        $root = array_values(array_filter($this->menus(), fn (array $r): bool => $r['path'] === '/system'))[0];
        $this->assertSame(0, (int) $root['parent_id']);
    }

    public function testExistingParentIdAndOperationsPreservedWhileSystemFieldsSync(): void
    {
        $this->seed();
        $before = [];
        foreach ($this->menus() as $row) {
            $before[$row['path']] = (int) $row['id'];
        }
        $rootId = $before['/system'];
        $usersId = $before['/system/users'];

        $this->pdo->exec("INSERT INTO sys_menu (parent_id,type,name,path,component,icon,sort,status,visible) VALUES (0,'directory','运营目录','/operations','','',1,1,1)");
        $opsId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$opsId} WHERE path='/system'");
        $this->pdo->exec(
            "UPDATE sys_menu SET parent_id={$opsId}, name='运营用户', icon='op-icon', sort=99, visible=0, status=0, component='legacy/component', permission_code='legacy.code' WHERE id={$usersId}"
        );

        $this->seed();

        $rows = [];
        foreach ($this->menus() as $row) {
            $rows[$row['path']] = $row;
        }
        $this->assertSame($before['/system'], (int) $rows['/system']['id'], '菜单 ID 不得变化');
        $this->assertSame($before['/system/users'], (int) $rows['/system/users']['id'], '菜单 ID 不得变化');
        $this->assertSame($opsId, (int) $rows['/system']['parent_id'], '已有根节点 parent_id 必须保留运营值');
        $this->assertSame($opsId, (int) $rows['/system/users']['parent_id'], '已有页面 parent_id 必须保留运营值');

        $this->assertSame('运营用户', $rows['/system/users']['name'], '不得覆盖运营字段 name');
        $this->assertSame('op-icon', $rows['/system/users']['icon'], '不得覆盖运营字段 icon');
        $this->assertSame(99, (int) $rows['/system/users']['sort'], '不得覆盖运营字段 sort');
        $this->assertSame(0, (int) $rows['/system/users']['visible'], '不得覆盖运营字段 visible');
        $this->assertSame(0, (int) $rows['/system/users']['status'], '不得覆盖运营字段 status');
        $this->assertSame('system/users', $rows['/system/users']['component'], '系统字段 component 应恢复');
        $this->assertSame('sys.user.read', $rows['/system/users']['permission_code'], '系统字段 permission_code 应恢复');

        $this->assertCount(12, $rows, '不得产生重复菜单');
        foreach (['/system/roles', '/system/menus'] as $path) {
            $this->assertSame($before[$path], (int) $rows[$path]['id']);
        }
        $this->assertSame($rootId, (int) $rows['/system']['id']);
    }

    public function testTypeConflictStillThrows(): void
    {
        $this->seed();
        $this->pdo->exec("UPDATE sys_menu SET type='directory' WHERE path='/system/users'");
        $this->expectException(RuntimeException::class);
        $this->seed();
    }

    public function testSuperMenuTreeReturnsSystemAndMarketing(): void
    {
        $this->seed();
        $rows = $this->menus();
        $rootId = 0;
        foreach ($rows as $row) {
            if ($row['path'] === '/system') {
                $rootId = (int) $row['id'];
            }
        }

        $roleId = (int) $this->pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
        if ($roleId === 0) {
            $roleCode = 'menu_seed_super_' . bin2hex(random_bytes(4));
            $this->pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,1,1)')->execute([$roleCode, $roleCode]);
            $roleId = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('DELETE FROM sys_role_permission WHERE role_id=?')->execute([$roleId]);
        foreach (['sys.user.read', 'sys.role.read', 'sys.menu.read', 'sys.permission.read', 'sys.audit.read', 'sys.session.read', 'sys.member.read', 'marketing.coupon.read', 'marketing.product.read', 'marketing.exchange.read'] as $code) {
            $stmt = $this->pdo->prepare('SELECT id FROM sys_permission WHERE code=?');
            $stmt->execute([$code]);
            $permId = (int) ($stmt->fetchColumn() ?: 0);
            if ($permId === 0) {
                $this->pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')
                    ->execute([$code, $code, explode('.', $code)[0]]);
                $permId = (int) $this->pdo->lastInsertId();
            }
            $this->pdo->prepare('INSERT INTO sys_role_permission (role_id, permission_id) VALUES (?,?)')->execute([$roleId, $permId]);
        }
        foreach ($rows as $row) {
            $this->pdo->prepare('INSERT INTO sys_role_menu (role_id, menu_id) VALUES (?,?)')->execute([$roleId, (int) $row['id']]);
        }

        $userId = $this->createUser('tu_menu_seed', 'Qa-Test-Pass-2026!');
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([$userId, $roleId]);

        $tree = app(MenuResolver::class)->treeFor($userId);

        $this->assertCount(2, $tree);
        $this->assertSame('/marketing', $tree[1]['path']);
        $this->assertSame('/marketing/coupons', $tree[1]['children'][0]['path']);
        $this->assertSame('/marketing/points-products', $tree[1]['children'][1]['path']);
        $this->assertSame('/marketing/points-orders', $tree[1]['children'][2]['path']);
        $this->assertSame((string) $rootId, $tree[0]['id']);
        $this->assertSame('directory', $tree[0]['type']);
        $this->assertCount(6, $tree[0]['children'], '根目录下应有 6 个菜单');
        $this->assertSame(
            ['/system/users', '/system/roles', '/system/menus', '/system/audit', '/system/sessions', '/system/members'],
            array_column($tree[0]['children'], 'path')
        );
    }
}
