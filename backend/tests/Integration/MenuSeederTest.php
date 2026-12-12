<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\MenuResolver;

#[CoversNothing]
final class MenuSeederTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('DELETE FROM sys_role_menu');
        $this->pdo->exec('DELETE FROM sys_menu');
        require_once dirname(__DIR__, 2) . '/database/seeds/SysMenuSeeder.php';
    }

    private function seed(): void
    {
        (new SysMenuSeeder())->run();
    }

    private function menus(): array
    {
        return $this->pdo->query('SELECT * FROM sys_menu ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testFreshSeedUsesZeroRootAndFourChildren(): void
    {
        $this->seed();

        $rows = $this->menus();
        $this->assertCount(5, $rows);

        $root = array_values(array_filter($rows, fn (array $r): bool => $r['path'] === '/system'))[0];
        $this->assertSame(0, (int) $root['parent_id'], '根目录 parent_id 必须为 0');

        $children = array_values(array_filter($rows, fn (array $r): bool => $r['path'] !== '/system'));
        $this->assertCount(4, $children);
        foreach ($children as $child) {
            $this->assertSame((int) $root['id'], (int) $child['parent_id'], $child['path']);
        }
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

    public function testExistingWrongRootIsCorrectedWithoutTouchingOperations(): void
    {
        $this->seed();
        $this->pdo->exec("UPDATE sys_menu SET parent_id=1, name='系统管理-运营改名', sort=9, visible=0 WHERE path='/system'");

        $this->seed();

        $root = array_values(array_filter($this->menus(), fn (array $r): bool => $r['path'] === '/system'))[0];
        $this->assertSame(0, (int) $root['parent_id'], '应幂等校正错误根节点');
        $this->assertSame('系统管理-运营改名', $root['name'], '不得覆盖运营字段 name');
        $this->assertSame(9, (int) $root['sort'], '不得覆盖运营字段 sort');
        $this->assertSame(0, (int) $root['visible'], '不得覆盖运营字段 visible');
    }

    public function testSuperMenuTreeReturnsRootAndFourChildren(): void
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
        foreach (['sys.user.read', 'sys.role.read', 'sys.menu.read', 'sys.permission.read'] as $code) {
            $stmt = $this->pdo->prepare('SELECT id FROM sys_permission WHERE code=?');
            $stmt->execute([$code]);
            $permId = (int) ($stmt->fetchColumn() ?: 0);
            if ($permId === 0) {
                $this->pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')
                    ->execute([$code, $code, 'sys']);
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

        $this->assertCount(1, $tree);
        $this->assertSame((string) $rootId, $tree[0]['id']);
        $this->assertSame('directory', $tree[0]['type']);
        $this->assertCount(4, $tree[0]['children'], '根目录下应有 4 个菜单');
        $this->assertSame(
            ['/system/users', '/system/roles', '/system/menus', '/system/permissions'],
            array_column($tree[0]['children'], 'path')
        );
    }
}
