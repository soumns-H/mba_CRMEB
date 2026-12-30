<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\system\Service\MenuService;
use app\system\Service\RoleService;
use app\support\ApiException;

#[CoversNothing]
final class MenuManagementTest extends BaseTestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupT36();
        $this->prefix = '/t36/' . bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        $this->cleanupT36();
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE LEFT(username, CHAR_LENGTH('t36_actor_')) = 't36_actor_'")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_menu WHERE LEFT(path, CHAR_LENGTH('/t36/')) = '/t36/'")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_role WHERE LEFT(code, CHAR_LENGTH('t36_role_')) = 't36_role_'")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_permission WHERE LEFT(code, CHAR_LENGTH('t36.old_')) = 't36.old_'")->fetchColumn());
        parent::tearDown();
    }

    private function cleanupT36(): void
    {
        $menuIds = array_map('intval', $this->pdo->query("SELECT id FROM sys_menu WHERE LEFT(path, CHAR_LENGTH('/t36/')) = '/t36/'")->fetchAll(PDO::FETCH_COLUMN));
        $roleIds = array_map('intval', $this->pdo->query("SELECT id FROM sys_role WHERE LEFT(code, CHAR_LENGTH('t36_role_')) = 't36_role_'")->fetchAll(PDO::FETCH_COLUMN));
        $userIds = array_map('intval', $this->pdo->query("SELECT id FROM sys_user WHERE LEFT(username, CHAR_LENGTH('t36_actor_')) = 't36_actor_'")->fetchAll(PDO::FETCH_COLUMN));
        $menuIn = $menuIds === [] ? 'NULL' : implode(',', $menuIds);
        $roleIn = $roleIds === [] ? 'NULL' : implode(',', $roleIds);
        $userIn = $userIds === [] ? 'NULL' : implode(',', $userIds);

        if ($userIds !== []) {
            $this->pdo->exec("DELETE FROM auth_pending_op WHERE user_id IN ({$userIn}) OR session_id IN (SELECT id FROM auth_session WHERE user_id IN ({$userIn}))");
            $this->pdo->exec("DELETE FROM auth_session WHERE user_id IN ({$userIn})");
            $this->pdo->exec("DELETE FROM sys_user_role WHERE user_id IN ({$userIn})");
            $this->pdo->exec("DELETE FROM sys_user WHERE id IN ({$userIn})");
        }
        if ($menuIds !== []) {
            $this->pdo->exec("DELETE FROM sys_role_menu WHERE menu_id IN ({$menuIn})");
            $this->pdo->exec("DELETE FROM sys_menu WHERE id IN ({$menuIn})");
        }
        if ($roleIds !== []) {
            $this->pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN ({$roleIn})");
            $this->pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN ({$roleIn})");
            $this->pdo->exec("DELETE FROM sys_user_role WHERE role_id IN ({$roleIn})");
            $this->pdo->exec("DELETE FROM sys_role WHERE id IN ({$roleIn})");
        }
        $this->pdo->exec("DELETE FROM sys_permission WHERE LEFT(code, CHAR_LENGTH('t36.old_')) = 't36.old_'");
    }

    private function svc(): MenuService
    {
        return app(MenuService::class);
    }

    private function actor(): int
    {
        return $this->createUser('t36_actor_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
    }

    private function dir(string $name, string $path, string $parent = '0'): array
    {
        return $this->svc()->create($this->actor(), 't36-c', '127.0.0.1', 'phpunit', [
            'type' => 'directory', 'name' => $name, 'path' => $path, 'parent_id' => $parent,
            'icon' => '', 'sort' => 1, 'visible' => 1, 'status' => 1,
        ]);
    }

    private function registerComponent(string $path): void
    {
        $cfg = (array) config('menu_components');
        $cfg['components'] = array_merge((array) ($cfg['components'] ?? []), [
            't36/page' => ['path' => $path, 'label' => 'T36 测试组件'],
        ]);
        app('config')->set(['menu_components' => $cfg]);
    }

    private function menu(string $name, string $path, string $parent, ?string $permission = null, string $component = 't36/page'): array
    {
        $this->registerComponent($path);
        return $this->svc()->create($this->actor(), 't36-c', '127.0.0.1', 'phpunit', [
            'type' => 'menu', 'name' => $name, 'path' => $path, 'parent_id' => $parent,
            'component' => $component, 'icon' => '', 'sort' => 1, 'visible' => 1, 'status' => 1,
            'permission_code' => $permission,
        ]);
    }

    private function auditTotal(string $event): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='{$event}'")->fetchColumn();
    }

    public function testTreeSortAndDetailCounts(): void
    {
        $rootB = $this->dir('B目录', $this->prefix . '/b');
        $rootA = $this->dir('A目录', $this->prefix . '/a');
        $child = $this->menu('子菜单', $this->prefix . '/a/child', $rootA['id']);
        $this->pdo->exec("UPDATE sys_menu SET sort=2 WHERE id={$rootB['id']}");
        $this->pdo->exec("UPDATE sys_menu SET sort=1 WHERE id={$rootA['id']}");

        $tree = $this->svc()->tree();
        $titles = array_column($tree, 'name');
        $this->assertContains('A目录', $titles);
        $this->assertLessThan(array_search('B目录', $titles, true), array_search('A目录', $titles, true));

        $detail = $this->svc()->detail($rootA['id']);
        $this->assertSame(1, $detail['children_count']);
        $this->assertSame(0, $detail['role_count']);

        $leaf = $this->svc()->detail($child['id']);
        $this->assertSame(0, $leaf['children_count']);
    }

    public function testCreateDirectoryAndMenuAudit(): void
    {
        $dir = $this->dir('目录', $this->prefix . '/dir');
        $menu = $this->menu('用户页', $this->prefix . '/dir/users', $dir['id']);
        $this->assertSame('directory', $dir['type']);
        $this->assertSame('menu', $menu['type']);
        $this->assertSame(2, $this->auditTotal('menu_created'));
    }

    public function testDuplicatePathAndInvalidComponent(): void
    {
        $dir = $this->dir('目录', $this->prefix . '/dup');
        try {
            $this->dir('重复', $this->prefix . '/dup');
            $this->fail('重复 path 必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }

        foreach ([
            ['component' => 'system/unknown', 'path' => $this->prefix . '/x1'],
            ['component' => 'system/users', 'path' => $this->prefix . '/x2'],
        ] as $bad) {
            try {
                $this->aside($dir['id'], $bad);
                $this->fail('非法组件或路径不匹配必须 422');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }

    private function aside(string $parent, array $overrides): void
    {
        $path = $overrides['path'] ?? ($this->prefix . '/x');
        $this->registerComponent($path);
        $this->svc()->create($this->actor(), 't36-c', '127.0.0.1', 'phpunit', array_merge([
            'type' => 'menu', 'name' => 'X', 'path' => $path,
            'parent_id' => $parent, 'component' => 't36/page', 'sort' => 1, 'visible' => 1, 'status' => 1,
        ], $overrides));
    }

    public function testDirectoryPermissionAndDeprecatedMenuPermissionRejected(): void
    {
        $dir = $this->dir('目录', $this->prefix . '/perm');
        try {
            $this->svc()->create($this->actor(), 't36-c', '127.0.0.1', 'phpunit', [
                'type' => 'directory', 'name' => '目录2', 'path' => $this->prefix . '/perm2',
                'parent_id' => '0', 'permission_code' => 'sys.user.read', 'sort' => 1,
            ]);
            $this->fail('目录带权限码必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        $legacyCode = 't36.old_' . bin2hex(random_bytes(3));
        $this->pdo->exec("INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES ('{$legacyCode}','旧','t36',1)");
        try {
            $this->menu('废弃权限', $this->prefix . '/perm/dep', $dir['id'], $legacyCode);
            $this->fail('废弃权限码必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function testHierarchyRules(): void
    {
        // 根 menu 拒绝
        try {
            $this->menu('根菜单', $this->prefix . '/rootmenu', '0');
            $this->fail('根节点 menu 必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        $dir = $this->dir('L1', $this->prefix . '/l1');
        // 父为 menu 拒绝
        $m = $this->menu('M1', $this->prefix . '/l1/m1', $dir['id']);
        try {
            $this->dir('挂在菜单下', $this->prefix . '/l1/m1/dir', $m['id']);
            $this->fail('menu 不能有子节点');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        // 第 4 层拒绝
        $d2 = $this->dir('L2', $this->prefix . '/l1/l2', $dir['id']);
        $d3 = $this->dir('L3', $this->prefix . '/l1/l2/l3', $d2['id']);
        try {
            $this->dir('L4', $this->prefix . '/l1/l2/l3/l4', $d3['id']);
            $this->fail('超过三层必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        // 移动形成环
        try {
            $this->svc()->update($this->actor(), 't36-u', '127.0.0.1', 'phpunit', $dir['id'], ['parent_id' => $d3['id']]);
            $this->fail('移动形成环必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function testImmutableFieldsRejected(): void
    {
        $dir = $this->dir('目录', $this->prefix . '/imm');
        $m = $this->menu('菜单', $this->prefix . '/imm/m', $dir['id']);
        foreach ([
            ['type' => 'directory'],
            ['path' => $this->prefix . '/changed'],
            ['component' => 'system/roles'],
        ] as $bad) {
            try {
                $this->svc()->update($this->actor(), 't36-u', '127.0.0.1', 'phpunit', $m['id'], $bad);
                $this->fail('不可变字段必须拒绝：' . json_encode($bad));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }

    public function testStatusAndNoopAudit(): void
    {
        $dir = $this->dir('目录', $this->prefix . '/st');
        $this->svc()->changeStatus($this->actor(), 't36-s', '127.0.0.1', 'phpunit', $dir['id'], 0);
        $this->assertSame(1, $this->auditTotal('menu_status_changed'));

        $this->svc()->changeStatus($this->actor(), 't36-s2', '127.0.0.1', 'phpunit', $dir['id'], 0);
        $this->assertSame(1, $this->auditTotal('menu_status_changed'), '重复状态不写审计');

        $before = $this->auditTotal('menu_updated');
        $this->svc()->update($this->actor(), 't36-u', '127.0.0.1', 'phpunit', $dir['id'], ['name' => '目录']);
        $this->assertSame($before, $this->auditTotal('menu_updated'), '无变化不写审计');
    }

    public function testDeleteProtections(): void
    {
        $dir = $this->dir('目录', $this->prefix . '/del');
        $this->menu('子菜单', $this->prefix . '/del/m', $dir['id']);
        try {
            $this->svc()->delete($this->actor(), 't36-d', '127.0.0.1', 'phpunit', $dir['id']);
            $this->fail('有子节点必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }

        $leaf = $this->dir('叶子', $this->prefix . '/leaf');
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('t36_role_bind','R',0,1)");
        $rid = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$rid, (int) $leaf['id']]);
        try {
            $this->svc()->delete($this->actor(), 't36-d2', '127.0.0.1', 'phpunit', $leaf['id']);
            $this->fail('被角色绑定必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }

        // 受保护系统菜单
        $protected = (int) $this->pdo->query("SELECT id FROM sys_menu WHERE path='/system/users' LIMIT 1")->fetchColumn();
        if ($protected > 0) {
            $this->assertTrue($this->svc()->detail((string) $protected)['is_protected']);
            try {
                $this->svc()->delete($this->actor(), 't36-d3', '127.0.0.1', 'phpunit', (string) $protected);
                $this->fail('受保护菜单必须 409');
            } catch (ApiException $e) {
                $this->assertSame(409, $e->getHttpStatus());
            }
        }

        $free = $this->dir('自由', $this->prefix . '/free');
        $this->assertFalse($this->svc()->detail($free['id'])['is_protected']);
        $this->svc()->delete($this->actor(), 't36-d4', '127.0.0.1', 'phpunit', $free['id']);
        $this->assertSame(1, $this->auditTotal('menu_deleted'));
    }

    public function testConcurrentRoleBindAndMenuDeleteStayConsistent(): void
    {
        $dir = $this->dir('并发目录', $this->prefix . '/conc');
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('t36_role_conc','RC',0,1)");
        $roleId = (int) $this->pdo->lastInsertId();

        $base = sys_get_temp_dir() . '/ms_menu_conc_' . bin2hex(random_bytes(6));
        $readyA = $base . '_a.ready';
        $readyB = $base . '_b.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/menu_role_worker.php';

        $spawn = function (string $ready, string $action) use ($worker, $go, $dir, $roleId): array {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, $worker, $ready, $go, $action, (string) $dir['id'], (string) $roleId],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            return [$proc, $pipes];
        };

        $procs = [];
        try {
            [$pa, $pipesA] = $spawn($readyA, 'delete');
            [$pb, $pipesB] = $spawn($readyB, 'bind');
            $procs = [[$pa, $pipesA], [$pb, $pipesB]];

            $deadline = microtime(true) + 5;
            while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyA);
            $this->assertFileExists($readyB);
            file_put_contents($go, '1');

            $results = [];
            foreach ($procs as [$proc, $pipes]) {
                $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                $decoded = json_decode($out, true);
                $results[] = is_array($decoded) ? $decoded : ['ok' => false, 'status' => 'invalid', 'raw' => $out];
            }

            $menuExists = (int) $this->pdo->query("SELECT COUNT(*) FROM sys_menu WHERE id={$dir['id']}")->fetchColumn();
            $binding = (int) $this->pdo->query("SELECT COUNT(*) FROM sys_role_menu WHERE menu_id={$dir['id']}")->fetchColumn();

            if ($menuExists === 0) {
                $this->assertSame(0, $binding, '菜单已删除时不得残留角色绑定');
            } else {
                $this->assertSame(1, $binding, '菜单保留时必须存在绑定（绑定先完成）');
            }
        } finally {
            foreach ($procs as [$proc, $pipes]) {
                if (is_resource($proc)) {
                    @proc_terminate($proc, 9);
                    @proc_close($proc);
                }
            }
            @unlink($readyA);
            @unlink($readyB);
            @unlink($go);
        }
    }

    private function spawnHierarchyWorker(string $ready, string $go, string $action, array $args): array
    {
        $worker = dirname(__DIR__) . '/Support/menu_hierarchy_worker.php';
        $cmd = array_merge([PHP_BINARY, $worker, $ready, $go, $action], array_map('strval', $args));
        $pipes = [];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
        return [$proc, $pipes];
    }

    private function finishWorker(array $handle): array
    {
        [$proc, $pipes] = $handle;
        $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $decoded = json_decode($out, true);
        return is_array($decoded) ? $decoded : ['ok' => false, 'status' => 'invalid', 'raw' => $out];
    }

    public function testConcurrentCreateChildVsDeleteParent(): void
    {
        $p = $this->dir('父目录', $this->prefix . '/racep');
        $childPath = $this->prefix . '/racep/child';
        $base = sys_get_temp_dir() . '/ms_hier_' . bin2hex(random_bytes(5));
        $ready = $base . '.ready';
        $go = $base . '.go';

        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM sys_menu WHERE id=? FOR UPDATE')->execute([(int) $p['id']]);
        $handle = $this->spawnHierarchyWorker($ready, $go, 'create', [$p['id'], $childPath, '子']);
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready);
            file_put_contents($go, '1');
            $this->assertTrue($this->waitForLockWait(), 'Worker 未进入父行锁等待');
            $this->pdo->exec("DELETE FROM sys_menu WHERE id={$p['id']}");
            $this->pdo->commit();
            $result = $this->finishWorker($handle);
            $this->assertSame(422, (int) ($result['status'] ?? 0), '父目录删除后创建必须拒绝');
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_menu WHERE path='{$childPath}'")->fetchColumn());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            @unlink($ready);
            @unlink($go);
        }

        // 反向：先建子菜单，再删父目录 → 409
        $p2 = $this->dir('父目录2', $this->prefix . '/racep2');
        $this->dir('子目录', $this->prefix . '/racep2/child', $p2['id']);
        try {
            $this->svc()->delete($this->actor(), 't36-d', '127.0.0.1', 'phpunit', $p2['id']);
            $this->fail('已有子菜单删除父目录必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }
    }

    public function testConcurrentMoveIntoDeletedParent(): void
    {
        $m = $this->dir('待移动', $this->prefix . '/movable');
        $p = $this->dir('目标父', $this->prefix . '/targetp');
        $base = sys_get_temp_dir() . '/ms_hier_' . bin2hex(random_bytes(5));
        $ready = $base . '.ready';
        $go = $base . '.go';

        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM sys_menu WHERE id=? FOR UPDATE')->execute([(int) $p['id']]);
        $handle = $this->spawnHierarchyWorker($ready, $go, 'move', [$m['id'], $p['id']]);
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready);
            file_put_contents($go, '1');
            $this->assertTrue($this->waitForLockWait(), 'Worker 未进入目标父行锁等待');
            $this->pdo->exec("DELETE FROM sys_menu WHERE id={$p['id']}");
            $this->pdo->commit();
            $result = $this->finishWorker($handle);
            $this->assertSame(422, (int) ($result['status'] ?? 0), '目标父目录删除后移动必须拒绝');
            $parent = (string) $this->pdo->query("SELECT parent_id FROM sys_menu WHERE id={$m['id']}")->fetchColumn();
            $this->assertSame('0', $parent);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            @unlink($ready);
            @unlink($go);
        }

        // 反向：移动成功后再删目标父 → 409
        $m2 = $this->dir('待移动2', $this->prefix . '/movable2');
        $p2 = $this->dir('目标父2', $this->prefix . '/targetp2');
        $this->svc()->update($this->actor(), 't36-u', '127.0.0.1', 'phpunit', $m2['id'], ['parent_id' => $p2['id']]);
        try {
            $this->svc()->delete($this->actor(), 't36-d', '127.0.0.1', 'phpunit', $p2['id']);
            $this->fail('移动后的父目录删除必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }
    }

    public function testConcurrentMoveNearDepthLimit(): void
    {
        $r1 = $this->dir('R1', $this->prefix . '/r1');
        $r2 = $this->dir('R2', $this->prefix . '/r1/r2', $r1['id']);
        $x = $this->dir('X', $this->prefix . '/x');
        $this->dir('Y', $this->prefix . '/x/y', $x['id']);

        $base = sys_get_temp_dir() . '/ms_hier_' . bin2hex(random_bytes(5));
        $ready = $base . '.ready';
        $go = $base . '.go';

        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM sys_menu WHERE id=? FOR UPDATE')->execute([(int) $r2['id']]);
        $handle = $this->spawnHierarchyWorker($ready, $go, 'move', [$x['id'], $r2['id']]);
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready);
            file_put_contents($go, '1');
            $this->assertTrue($this->waitForLockWait(), 'Worker 未进入目标父行锁等待');
            $this->pdo->commit();
            $result = $this->finishWorker($handle);
            $this->assertSame(422, (int) ($result['status'] ?? 0), '移动后深度超过 3 层必须拒绝');
            $this->assertSame('0', (string) $this->pdo->query("SELECT parent_id FROM sys_menu WHERE id={$x['id']}")->fetchColumn());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            @unlink($ready);
            @unlink($go);
        }
    }

    /**
     * 证明 Worker 已执行到 sys_menu 的锁定读并持续等待（主连接持锁）。
     * 使用 processlist 观察其 SQL；同一 SQL 持续存在 >200ms 即处于锁等待。
     */
    private function waitForLockWait(int $timeoutMs = 5000): bool
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        $seenAt = null;
        do {
            try {
                $active = (int) $this->pdo->query(
                    "SELECT COUNT(*) FROM information_schema.processlist WHERE id <> CONNECTION_ID() AND info LIKE '%sys_menu%' AND info LIKE '%FOR UPDATE%'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                return false;
            }
            if ($active > 0) {
                $seenAt ??= microtime(true);
                if (microtime(true) - $seenAt >= 0.2) {
                    return true;
                }
            } else {
                $seenAt = null;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        return false;
    }

    private function maxMenuDepth(): int
    {
        $rows = $this->pdo->query('SELECT id,parent_id FROM sys_menu')->fetchAll(PDO::FETCH_KEY_PAIR);
        $max = 0;
        foreach (array_keys($rows) as $id) {
            $depth = 0;
            $cur = (int) $id;
            $seen = [];
            while ($cur !== 0 && isset($rows[$cur]) && !isset($seen[$cur])) {
                $seen[$cur] = true;
                $depth++;
                $cur = (int) $rows[$cur];
            }
            $max = max($max, $depth);
        }
        return $max;
    }

    public function testConcurrentMoveVsCreateChildUnderNode(): void
    {
        $r1 = $this->dir('CR1', $this->prefix . '/cr1');
        $r2 = $this->dir('CR2', $this->prefix . '/cr1/cr2', $r1['id']);
        $x = $this->dir('CX', $this->prefix . '/cx');
        $childPath = $this->prefix . '/cx/child';

        $base = sys_get_temp_dir() . '/ms_hier_' . bin2hex(random_bytes(5));
        $readyA = $base . '_a.ready';
        $readyB = $base . '_b.ready';
        $go = $base . '.go';

        $move = $this->spawnHierarchyWorker($readyA, $go, 'move', [$x['id'], $r2['id']]);
        $create = $this->spawnHierarchyWorker($readyB, $go, 'create', [$x['id'], $childPath, '子']);
        try {
            $deadline = microtime(true) + 5;
            while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyA);
            $this->assertFileExists($readyB);
            file_put_contents($go, '1');

            $moveResult = $this->finishWorker($move);
            $createResult = $this->finishWorker($create);

            $parent = (int) $this->pdo->query("SELECT parent_id FROM sys_menu WHERE id={$x['id']}")->fetchColumn();
            $childCount = (int) $this->pdo->query("SELECT COUNT(*) FROM sys_menu WHERE parent_id={$x['id']} AND path='{$childPath}'")->fetchColumn();
            $depth = $this->maxMenuDepth();

            $this->assertLessThanOrEqual(3, $depth, '并发后菜单深度不得超过 3 层');
            if ($parent === (int) $r2['id']) {
                $this->assertTrue((bool) ($moveResult['ok'] ?? false), '移动应先成功');
                $this->assertSame(422, (int) ($createResult['status'] ?? 0), '移动成功后创建子节点必须 422');
                $this->assertSame(0, $childCount, 'X 已到第三层，不得再创建第四层子节点');
            } elseif ($parent === 0) {
                $this->assertTrue((bool) ($createResult['ok'] ?? false), '创建应先成功');
                $this->assertSame(1, $childCount, '创建成功后子节点必须存在');
                $this->assertSame(422, (int) ($moveResult['status'] ?? 0), '创建成功后移动 X 必须 422');
                $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_menu WHERE id={$x['id']}")->fetchColumn(), 'X 必须仍存在');
            } else {
                $this->fail('并发结果异常：X 的 parent_id=' . $parent);
            }
        } finally {
            foreach ([$move, $create] as [$proc, $pipes]) {
                if (is_resource($proc)) {
                    @proc_terminate($proc, 9);
                    @proc_close($proc);
                }
            }
            @unlink($readyA);
            @unlink($readyB);
            @unlink($go);
        }
    }

    public function testIdBoundsAndFormats(): void
    {
        $bad = ['9223372036854775808', '18446744073709551615', '01', '-1', '1.5', [], 'abc', '0.0'];
        foreach ($bad as $value) {
            try {
                $this->svc()->create($this->actor(), 't36-c', '127.0.0.1', 'phpunit', [
                    'type' => 'directory', 'name' => 'X', 'path' => $this->prefix . '/bad', 'parent_id' => $value,
                ]);
                $this->fail('非法 parent_id 必须 422：' . json_encode($value));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }

        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('t36_role_bounds','RB',0,1)");
        $rid = (int) $this->pdo->lastInsertId();
        foreach ($bad as $value) {
            try {
                app(RoleService::class)->updateMenus($this->actor(), 't36-rb', '127.0.0.1', 'phpunit', (string) $rid, [$value]);
                $this->fail('非法 menu_id 必须 422：' . json_encode($value));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }

    public function testAuditFailureRollsBackCreate(): void
    {
        $this->pdo->exec("CREATE TRIGGER trg_t36_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->dir('失败', $this->prefix . '/fail');
            $this->fail('审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_t36_audit');
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_menu WHERE path='{$this->prefix}/fail'")->fetchColumn());
    }
}
