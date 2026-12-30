<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\MeService;
use app\auth\Service\MenuResolver;
use app\auth\Service\PermissionResolver;

#[CoversNothing]
final class AuthMeTest extends BaseTestCase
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

    private function user(string $name): int
    {
        return $this->createUser('tu_me_' . $name . '_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
    }

    private function role(string $code, int $status = 1): int
    {
        $this->pdo->prepare('INSERT INTO sys_role (code, name, is_super, status) VALUES (?,?,0,?)')->execute([$code, $code, $status]);
        return (int) $this->pdo->lastInsertId();
    }

    private function perm(string $code, int $deprecated = 0): int
    {
        $this->pdo->prepare('INSERT INTO sys_permission (code, name, module, is_deprecated) VALUES (?,?,?,?)')
            ->execute([$code, $code, 'sys', $deprecated]);
        return (int) $this->pdo->lastInsertId();
    }

    private function menu(array $o): int
    {
        $row = array_merge([
            'parent_id' => 0, 'type' => 'menu', 'name' => 'm', 'path' => '/m',
            'component' => 'm', 'icon' => '', 'sort' => 1, 'status' => 1, 'visible' => 1,
            'permission_code' => null,
        ], $o);
        $cols = implode(',', array_keys($row));
        $marks = implode(',', array_fill(0, count($row), '?'));
        $this->pdo->prepare("INSERT INTO sys_menu ({$cols}) VALUES ({$marks})")->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    private function bindUserRole(int $userId, int $roleId): void
    {
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([$userId, $roleId]);
    }

    private function bindRolePerm(int $roleId, int $permId): void
    {
        $this->pdo->prepare('INSERT INTO sys_role_permission (role_id, permission_id) VALUES (?,?)')->execute([$roleId, $permId]);
    }

    private function bindRoleMenu(int $roleId, int $menuId): void
    {
        $this->pdo->prepare('INSERT INTO sys_role_menu (role_id, menu_id) VALUES (?,?)')->execute([$roleId, $menuId]);
    }

    private function menus(int $userId): array
    {
        return app(MenuResolver::class)->treeFor($userId);
    }

    public function testUserFieldsAreContractCompliant(): void
    {
        $u = $this->user('fields');
        $me = app(MeService::class)->me($u);

        $this->assertSame(['id', 'username', 'nickname', 'must_change_password'], array_keys($me['user']));
        $this->assertIsString($me['user']['id']);
        $this->assertIsString($me['user']['username']);
        $this->assertIsString($me['user']['nickname']);
        $this->assertIsBool($me['user']['must_change_password']);
        $this->assertArrayNotHasKey('password_hash', $me['user']);
        $this->assertArrayNotHasKey('email', $me['user']);
        $this->assertSame([], $me['permissions']);
        $this->assertSame([], $me['menus']);
    }

    public function testMenuAndPermissionsShareActiveRolesOnlyWithinOneRequest(): void
    {
        $user = $this->user('shared');
        $reader = $this->role('me_reader');
        $navigation = $this->role('me_nav');
        $this->bindUserRole($user, $reader);
        $this->bindUserRole($user, $navigation);
        $this->bindRolePerm($reader, $this->perm('me.shared'));
        $menu = $this->menu(['permission_code' => 'me.shared']);
        $this->bindRoleMenu($navigation, $menu);

        $service = app(MeService::class);
        $first = $service->me($user);
        $this->assertSame(['me.shared'], $first['permissions']);
        $this->assertSame([(string) $menu], array_column($first['menus'], 'id'));
        $this->assertSame($this->menus($user), $first['menus']);

        $this->pdo->exec("UPDATE sys_role SET status=0 WHERE id={$reader}");
        $next = $service->me($user);
        $this->assertSame([], $next['permissions']);
        $this->assertSame([], $next['menus']);
    }

    public function testPermissionsUnionAndDisabledRoleExcluded(): void
    {
        $u = $this->user('perm');
        $r1 = $this->role('me_a');
        $r2 = $this->role('me_b');
        $r3 = $this->role('me_off', 0);
        $p1 = $this->perm('me.read');
        $p2 = $this->perm('me.write');
        $p3 = $this->perm('me.old', 1);
        $this->bindUserRole($u, $r1);
        $this->bindUserRole($u, $r2);
        $this->bindUserRole($u, $r3);
        $this->bindRolePerm($r1, $p1);
        $this->bindRolePerm($r2, $p2);
        $this->bindRolePerm($r2, $p3);
        $this->bindRolePerm($r3, $this->perm('me.disabled'));

        $this->assertSame(['me.read', 'me.write'], app(PermissionResolver::class)->permissionsFor($u));
    }

    public function testMenuDedupeAndUnionAcrossRoles(): void
    {
        $u = $this->user('menu');
        $r1 = $this->role('me_r1');
        $r2 = $this->role('me_r2');
        $this->bindUserRole($u, $r1);
        $this->bindUserRole($u, $r2);
        $m = $this->menu(['name' => '共享', 'path' => '/shared']);
        $this->bindRoleMenu($r1, $m);
        $this->bindRoleMenu($r2, $m);

        $this->assertCount(1, $this->menus($u), '同一菜单只返回一次');
    }

    public function testParentChainCompletedAndParentPermissionEnforced(): void
    {
        $u = $this->user('tree');
        $r = $this->role('me_tree');
        $this->bindUserRole($u, $r);

        $perm = $this->perm('me.parent');
        $this->bindRolePerm($r, $perm);

        $parent = $this->menu(['type' => 'directory', 'name' => '目录', 'path' => '/dir', 'permission_code' => 'me.parent']);
        $child = $this->menu(['parent_id' => $parent, 'name' => '子', 'path' => '/dir/c']);
        $this->bindRoleMenu($r, $child);

        $tree = $this->menus($u);
        $this->assertCount(1, $tree);
        $this->assertSame((string) $parent, $tree[0]['id'], '父链应被补齐');
        $this->assertSame((string) $child, $tree[0]['children'][0]['id']);

        // 移除父级权限 → 整棵子树不下发
        $this->pdo->exec("DELETE FROM sys_role_permission WHERE permission_id={$perm}");
        $this->assertSame([], $this->menus($u));
    }

    public function testHiddenDisabledAndMissingParentExcluded(): void
    {
        $u = $this->user('filters');
        $r = $this->role('me_filter');
        $this->bindUserRole($u, $r);

        $hidden = $this->menu(['name' => '隐藏', 'path' => '/hidden', 'visible' => 0]);
        $disabled = $this->menu(['name' => '禁用', 'path' => '/disabled', 'status' => 0]);
        $orphan = $this->menu(['parent_id' => 999999, 'name' => '孤儿', 'path' => '/orphan']);
        foreach ([$hidden, $disabled, $orphan] as $id) {
            $this->bindRoleMenu($r, $id);
        }

        $this->assertSame([], $this->menus($u));
    }

    public function testCycleIsDroppedWithoutHanging(): void
    {
        $u = $this->user('cycle');
        $r = $this->role('me_cycle');
        $this->bindUserRole($u, $r);

        $a = $this->menu(['name' => 'A', 'path' => '/a']);
        $b = $this->menu(['parent_id' => $a, 'name' => 'B', 'path' => '/b']);
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$b} WHERE id={$a}");

        $this->bindRoleMenu($r, $b);
        $this->assertSame([], $this->menus($u), '环上节点应被丢弃');
    }

    public function testDepthLimitAndSorting(): void
    {
        $u = $this->user('depth');
        $r = $this->role('me_depth');
        $this->bindUserRole($u, $r);

        $l1 = $this->menu(['type' => 'directory', 'name' => 'L1', 'path' => '/l1', 'sort' => 2]);
        $l2 = $this->menu(['type' => 'directory', 'parent_id' => $l1, 'name' => 'L2', 'path' => '/l1/l2', 'sort' => 1]);
        $l3 = $this->menu(['parent_id' => $l2, 'name' => 'L3', 'path' => '/l1/l2/l3', 'sort' => 1]);
        $l4 = $this->menu(['parent_id' => $l3, 'name' => 'L4', 'path' => '/l4', 'sort' => 1]);
        $other = $this->menu(['type' => 'directory', 'name' => 'Other', 'path' => '/other', 'sort' => 1]);

        foreach ([$l4, $l3, $other] as $id) {
            $this->bindRoleMenu($r, $id);
        }

        $tree = $this->menus($u);
        $this->assertSame(['Other', 'L1'], array_column($tree, 'name'), '按 sort 升序');
        $this->assertSame('L2', $tree[1]['children'][0]['name']);
        $this->assertSame('L3', $tree[1]['children'][0]['children'][0]['name']);
        $this->assertSame([], $tree[1]['children'][0]['children'][0]['children'], '超出三层不下发');
        $this->assertSame([], $tree[0]['children'], '叶子 children 为 []');
    }

    public function testMenuNodesExposeOnlyContractFields(): void
    {
        $u = $this->user('shape');
        $r = $this->role('me_shape');
        $this->bindUserRole($u, $r);
        $m = $this->menu(['name' => '节点', 'path' => '/node', 'icon' => 'x', 'sort' => 5]);
        $this->bindRoleMenu($r, $m);

        $node = $this->menus($u)[0];
        $this->assertSame(
            ['id', 'parent_id', 'type', 'name', 'path', 'component', 'icon', 'sort', 'visible', 'children'],
            array_keys($node)
        );
        $this->assertIsString($node['id']);
        $this->assertIsString($node['parent_id']);
        $this->assertIsInt($node['sort']);
        $this->assertTrue($node['visible']);
        $this->assertArrayNotHasKey('permission_code', $node);
        $this->assertArrayNotHasKey('status', $node);
    }
}
