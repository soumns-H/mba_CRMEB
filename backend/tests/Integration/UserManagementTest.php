<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\system\Service\UserService;
use app\support\ApiException;

#[CoversNothing]
final class UserManagementTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupTestData();
        $this->superRoleId();
    }

    protected function tearDown(): void
    {
        $this->cleanupTestData();
        parent::tearDown();
    }

    /** 只清理本测试类明确前缀的数据，不触碰规范超管角色。 */
    private function cleanupTestData(): void
    {
        $this->pdo->exec("DELETE FROM auth_pending_op WHERE user_id IN (SELECT id FROM sys_user WHERE LEFT(username, CHAR_LENGTH('tu_um_')) = 'tu_um_') OR session_id IN (SELECT id FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE LEFT(username, CHAR_LENGTH('tu_um_')) = 'tu_um_'))");
        $this->pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE LEFT(username, CHAR_LENGTH('tu_um_')) = 'tu_um_')");
        $this->pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE LEFT(username, CHAR_LENGTH('tu_um_')) = 'tu_um_')");
        $this->pdo->exec("DELETE FROM sys_user WHERE LEFT(username, CHAR_LENGTH('tu_um_')) = 'tu_um_'");
        $this->pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE LEFT(code, CHAR_LENGTH('um_role_')) = 'um_role_')");
        $this->pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN (SELECT id FROM sys_role WHERE LEFT(code, CHAR_LENGTH('um_role_')) = 'um_role_')");
        $this->pdo->exec("DELETE FROM sys_user_role WHERE role_id IN (SELECT id FROM sys_role WHERE LEFT(code, CHAR_LENGTH('um_role_')) = 'um_role_')");
        $this->pdo->exec("DELETE FROM sys_role WHERE LEFT(code, CHAR_LENGTH('um_role_')) = 'um_role_'");
    }

    private function svc(): UserService
    {
        return app(UserService::class);
    }

    private function actor(string $suffix = ''): int
    {
        return $this->createUser('tu_um_actor' . $suffix . '_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
    }

    private function superRoleId(): int
    {
        $row = $this->pdo->query("SELECT id,is_super,status FROM sys_role WHERE code='super_admin'")->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('super_admin 基线缺失，停止涉及超管的测试');
        }
        if ((int) $row['is_super'] !== 1 || (int) $row['status'] !== 1) {
            throw new RuntimeException('super_admin 基线异常（is_super/status），停止涉及超管的测试');
        }
        return (int) $row['id'];
    }

    /** @return array<int,int> user_id => status */
    private function snapshotSuperUserStatuses(int $roleId): array
    {
        $rows = $this->pdo->query(
            "SELECT u.id,u.status FROM sys_user u JOIN sys_user_role ur ON ur.user_id=u.id WHERE ur.role_id={$roleId}"
        )->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = (int) $row['status'];
        }
        return $map;
    }

    /** @param array<int,int> $statuses */
    private function restoreUserStatuses(array $statuses): void
    {
        $stmt = $this->pdo->prepare('UPDATE sys_user SET status=? WHERE id=?');
        foreach ($statuses as $id => $status) {
            $stmt->execute([$status, $id]);
        }
    }

    private function superActor(): int
    {
        $uid = $this->actor('_super');
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([$uid, $this->superRoleId()]);
        return $uid;
    }

    private function createUserVia(string $username, int $actor): array
    {
        return $this->svc()->create($actor, 'um-create-1', '127.0.0.1', 'phpunit', [
            'username' => $username,
            'nickname' => '测试用户',
            'password' => 'Init-26!',
        ]);
    }

    private function auditTotal(string $event): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='{$event}'")->fetchColumn();
    }

    public function testCreateWithoutRolesAndAudit(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);

        $this->assertTrue($user['must_change_password']);
        $this->assertSame([], $user['role_ids']);
        $this->assertArrayNotHasKey('password_hash', $user);
        $this->assertSame(1, $this->auditTotal('user_created'));

        // 即使请求带 role_ids 也不会绑定
        $user2 = $this->svc()->create($actor, 'um-create-2', '127.0.0.1', 'phpunit', [
            'username' => 'tu_um_' . bin2hex(random_bytes(4)),
            'nickname' => '',
            'password' => 'Init-26!',
            'role_ids' => [(string) $this->superRoleId()],
        ]);
        $this->assertSame([], $user2['role_ids']);
    }

    public function testDuplicateUsernameAndPasswordPolicy(): void
    {
        $actor = $this->actor();
        $name = 'tu_um_' . bin2hex(random_bytes(4));
        $this->createUserVia($name, $actor);

        try {
            $this->createUserVia($name, $actor);
            $this->fail('重复 username 必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }
        try {
            $this->svc()->create($actor, 'um-x', '127.0.0.1', 'phpunit', ['username' => 'ab', 'password' => 'Init-26!']);
            $this->fail('非法 username 必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
        try {
            $this->svc()->create($actor, 'um-y', '127.0.0.1', 'phpunit', ['username' => 'tu_um_' . bin2hex(random_bytes(4)), 'password' => 'short']);
            $this->fail('短密码必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function testUpdateNicknameAuditAndNoop(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);

        $this->svc()->update($actor, 'um-upd-1', '127.0.0.1', 'phpunit', $user['id'], ['nickname' => '新昵称']);
        $this->assertSame(1, $this->auditTotal('user_updated'));

        $this->svc()->update($actor, 'um-upd-2', '127.0.0.1', 'phpunit', $user['id'], ['nickname' => '新昵称']);
        $this->assertSame(1, $this->auditTotal('user_updated'), '无变化不写审计');
    }

    public function testDeleteRevokesSessionsAndRemovesRoles(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $id = $user['id'];
        $sid = $this->createSession((int) $id, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $this->pdo->exec("INSERT INTO sys_role(code,name) VALUES ('um_role_tmp','临时')");
        $role = $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sys_user_role(user_id,role_id) VALUES ($id,$role)");
        $this->svc()->delete($actor, 'user-delete', '127.0.0.1', 'phpunit', $id);
        $this->assertSame('user_deleted', $this->pdo->query("SELECT end_reason FROM auth_session WHERE id='$sid'")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE id=$id")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user_role WHERE user_id=$id")->fetchColumn());
        $this->assertSame(1, $this->auditTotal('user_deleted'));
    }

    public function testAdminProtectedEvenFromSuper(): void
    {
        $id = $this->pdo->query("SELECT id FROM sys_user WHERE username='admin'")->fetchColumn();
        $created = $id === false;
        if ($created) {
            $id = $this->createUser('admin', 'Qa-Test-Pass-2026!');
        }
        try {
            $actor = $this->superActor();
            try {
                $this->svc()->changeStatus($actor, 'admin-disable', '127.0.0.1', 'phpunit', (string) $id, 0);
                $this->fail('内置管理员不可停用');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
                $this->assertStringContainsString('admin 不可停用', $e->getMessage());
            }
            $this->expectExceptionMessage('admin 不可删除');
            $this->svc()->delete($actor, 'user-delete', '127.0.0.1', 'phpunit', (string) $id);
        } finally {
            if ($created) {
                $this->pdo->exec("DELETE FROM sys_user WHERE id=$id");
            }
        }
    }

    public function testDisableRevokesSessionsAndWritesSingleEvent(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $sid = $this->createSession((int) $user['id'], rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));

        $this->svc()->changeStatus($actor, 'um-dis-1', '127.0.0.1', 'phpunit', $user['id'], 0);

        $row = $this->pdo->query("SELECT status, end_reason FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('user_disabled', $row['end_reason']);
        $this->assertSame(1, $this->auditTotal('user_disabled'));
        $this->assertSame(0, $this->auditTotal('session_revoked'), '禁用不逐会话写 session_revoked');
        $this->assertSame(0, (int) $this->pdo->query("SELECT status FROM sys_user WHERE id={$user['id']}")->fetchColumn());
    }

    public function testEnableProtectsSuperAccounts(): void
    {
        $superRole = $this->superRoleId();
        $superActor = $this->superActor();
        $plainActor = $this->actor();

        $target = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $superActor);
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([(int) $target['id'], $superRole]);
        $this->svc()->changeStatus($superActor, 'um-en-1', '127.0.0.1', 'phpunit', $target['id'], 0);

        try {
            $this->svc()->changeStatus($plainActor, 'um-en-2', '127.0.0.1', 'phpunit', $target['id'], 1);
            $this->fail('普通管理员不能启用超管账号');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getHttpStatus());
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT status FROM sys_user WHERE id={$target['id']}")->fetchColumn());

        $this->svc()->changeStatus($superActor, 'um-en-3', '127.0.0.1', 'phpunit', $target['id'], 1);
        $this->assertSame(1, (int) $this->pdo->query("SELECT status FROM sys_user WHERE id={$target['id']}")->fetchColumn());
        $this->assertSame(1, $this->auditTotal('user_enabled'));
    }

    public function testLastSuperCannotBeDisabled(): void
    {
        $superRole = $this->superRoleId();
        $superActor = $this->superActor();
        $statuses = $this->snapshotSuperUserStatuses($superRole);
        try {
            $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id IN (SELECT user_id FROM sys_user_role WHERE role_id={$superRole} AND user_id <> {$superActor})");
            $this->svc()->changeStatus($superActor, 'um-last-1', '127.0.0.1', 'phpunit', (string) $superActor, 0);
            $this->fail('最后一个超管不可禁用');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        } finally {
            $this->restoreUserStatuses($statuses);
        }
    }

    public function testResetPasswordRevokesSessionsAndAuditsOnce(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $sid = $this->createSession((int) $user['id'], rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $before = (string) $this->pdo->query("SELECT password_hash FROM sys_user WHERE id={$user['id']}")->fetchColumn();

        $this->svc()->resetPassword($actor, 'um-rp-1', '127.0.0.1', 'phpunit', $user['id'], 'New-26!');

        $after = $this->pdo->query("SELECT password_hash, must_change_password FROM sys_user WHERE id={$user['id']}")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotSame($before, $after['password_hash']);
        $this->assertSame(1, (int) $after['must_change_password']);
        $row = $this->pdo->query("SELECT status, end_reason FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('password_changed', $row['end_reason']);
        $this->assertSame(1, $this->auditTotal('password_reset_by_admin'));
        $this->assertSame(0, $this->auditTotal('session_revoked'));

        try {
            $this->svc()->resetPassword($actor, 'um-rp-2', '127.0.0.1', 'phpunit', (string) $actor, 'New-26!');
            $this->fail('不能重置自己密码');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function testRoleAssignmentRules(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('um_role_a','A',0,1)");
        $roleA = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('um_role_off','Off',0,0)");
        $roleOff = (int) $this->pdo->lastInsertId();

        $this->svc()->updateRoles($actor, 'um-ro-1', '127.0.0.1', 'phpunit', $user['id'], [(string) $roleA]);
        $this->assertSame([(string) $roleA], $this->svc()->detail($user['id'])['role_ids']);
        $this->assertSame(1, $this->auditTotal('user_role_changed'));

        try {
            $this->svc()->updateRoles($actor, 'um-ro-2', '127.0.0.1', 'phpunit', $user['id'], [(string) $roleOff]);
            $this->fail('不能新绑定停用角色');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
        // 但已绑定的停用角色可以保留/移除
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([(int) $user['id'], $roleOff]);
        $this->svc()->updateRoles($actor, 'um-ro-3', '127.0.0.1', 'phpunit', $user['id'], []);
        $this->assertSame([], $this->svc()->detail($user['id'])['role_ids']);

        // 非超管不能授予超管角色
        try {
            $this->svc()->updateRoles($actor, 'um-ro-4', '127.0.0.1', 'phpunit', $user['id'], [(string) $this->superRoleId()]);
            $this->fail('非超管不能授予超管角色');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getHttpStatus());
        }
    }

    public function testIdBoundsAndStrictInputTypes(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);

        // 用户 ID 超出 PHP_INT_MAX → 404，不发生饱和转换
        foreach ([PHP_INT_MAX . '0', '18446744073709551615', '99999999999999999999'] as $bad) {
            try {
                $this->svc()->detail($bad);
                $this->fail('超范围用户 ID 必须拒绝：' . $bad);
            } catch (ApiException $e) {
                $this->assertSame(404, $e->getHttpStatus());
            }
        }
        $this->assertSame((string) $user['id'], $this->svc()->detail((string) $user['id'])['id']);
        try {
            $this->svc()->detail(' ' . $user['id'] . ' ');
            $this->fail('带空格的用户 ID 必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->getHttpStatus());
        }

        // 角色 ID 超范围 → 422
        foreach ([PHP_INT_MAX . '0', '18446744073709551615', '99999999999999999999'] as $bad) {
            try {
                $this->svc()->updateRoles($actor, 'um-id-1', '127.0.0.1', 'phpunit', (string) $user['id'], [$bad]);
                $this->fail('超范围角色 ID 必须拒绝：' . $bad);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }

        // 非法类型
        foreach ([['nickname' => ['x']], ['username' => ['x']], ['password' => 123]] as $bad) {
            try {
                $this->svc()->create($actor, 'um-type-1', '127.0.0.1', 'phpunit', array_merge([
                    'username' => 'tu_um_' . bin2hex(random_bytes(4)),
                    'nickname' => 'x',
                    'password' => 'Init-26!',
                ], $bad));
                $this->fail('非法字段类型必须 422');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }

        try {
            $this->svc()->list(null, null, '99999999999999999999', '20');
            $this->fail('page 超范围必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function testRemoveLastSuperRoleIsRejected(): void
    {
        $superRole = $this->superRoleId();
        $superActor = $this->superActor();
        $statuses = $this->snapshotSuperUserStatuses($superRole);
        try {
            $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id IN (SELECT user_id FROM sys_user_role WHERE role_id={$superRole} AND user_id <> {$superActor})");
            $this->svc()->updateRoles($superActor, 'um-last-role', '127.0.0.1', 'phpunit', (string) $superActor, []);
            $this->fail('不能移除最后一个有效超管的超管角色');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        } finally {
            $this->restoreUserStatuses($statuses);
        }
    }

    public function testNormalEnableWritesAuditAndKeepsSessionsRevoked(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $sid = $this->createSession((int) $user['id'], rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $this->svc()->changeStatus($actor, 'um-enable-a', '127.0.0.1', 'phpunit', $user['id'], 0);
        $this->svc()->changeStatus($actor, 'um-enable-b', '127.0.0.1', 'phpunit', $user['id'], 1);

        $this->assertSame(1, (int) $this->pdo->query("SELECT status FROM sys_user WHERE id={$user['id']}")->fetchColumn());
        $this->assertSame(1, $this->auditTotal('user_enabled'));
        $this->assertSame('revoked', (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn(), '启用不恢复历史 Session');
    }

    public function testAuditFailureRollsBackAllWritePaths(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);

        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('um_role_rb','RB',0,1)");
        $roleId = (string) $this->pdo->lastInsertId();
        $this->svc()->updateRoles($actor, 'um-af-0', '127.0.0.1', 'phpunit', $user['id'], [$roleId]);

        $this->pdo->exec("CREATE TRIGGER trg_um_audit_all BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            foreach ([
                fn () => $this->svc()->create($actor, 'um-af-1', '127.0.0.1', 'phpunit', ['username' => 'tu_um_' . bin2hex(random_bytes(4)), 'password' => 'Init-26!']),
                fn () => $this->svc()->update($actor, 'um-af-2', '127.0.0.1', 'phpunit', $user['id'], ['nickname' => 'X']),
                fn () => $this->svc()->resetPassword($actor, 'um-af-3', '127.0.0.1', 'phpunit', $user['id'], 'New-26!'),
                fn () => $this->svc()->updateRoles($actor, 'um-af-4', '127.0.0.1', 'phpunit', $user['id'], []),
                fn () => $this->svc()->delete($actor, 'um-af-5', '127.0.0.1', 'phpunit', $user['id']),
            ] as $call) {
                try {
                    $call();
                    $this->fail('审计失败必须 503');
                } catch (ApiException $e) {
                    $this->assertSame(503, $e->getHttpStatus());
                }
            }
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_um_audit_all');
        }

        $this->assertSame('测试用户', $this->svc()->detail($user['id'])['nickname'], '编辑必须回滚');
        $this->assertSame([$roleId], $this->svc()->detail($user['id'])['role_ids'], '角色必须回滚');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn());
    }

    public function testConcurrentRemoveLastSuperOnlyOneSucceeds(): void
    {
        $superRole = $this->superRoleId();
        $a = $this->actor('_conc_a');
        $b = $this->actor('_conc_b');
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([$a, $superRole]);
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([$b, $superRole]);
        // 只保留 A、B 两个有效超管，确保并发移除的是“最后两名”
        $initialStatuses = $this->snapshotSuperUserStatuses($superRole);
        $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id IN (SELECT user_id FROM sys_user_role WHERE role_id={$superRole} AND user_id NOT IN ({$a},{$b}))");

        $base = sys_get_temp_dir() . '/ms_um_conc_' . bin2hex(random_bytes(6));
        $readyA = $base . '_a.ready';
        $readyB = $base . '_b.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/user_role_worker.php';

        $spawn = function (string $ready, int $actor, int $target) use ($worker, $go): array {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, $worker, $ready, $go, (string) $actor, (string) $target],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            return [$proc, $pipes];
        };

        $procs = [];
        try {
            [$pa, $pipesA] = $spawn($readyA, $a, $a);
            [$pb, $pipesB] = $spawn($readyB, $b, $b);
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

            $statuses = array_map(fn (array $r): int => (int) ($r['status'] ?? 200), $results);
            sort($statuses);
            $this->assertSame([200, 409], $statuses, '并发移除最后超管：一个成功、一个 409');

            $remaining = $this->pdo->query("SELECT COUNT(*) FROM sys_user u JOIN sys_user_role ur ON ur.user_id=u.id JOIN sys_role r ON r.id=ur.role_id WHERE r.is_super=1 AND r.status=1 AND u.status=1")->fetchColumn();
            $this->assertGreaterThanOrEqual(1, (int) $remaining, '必须至少保留一个有效超管');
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
            $this->restoreUserStatuses($initialStatuses);
        }
    }

    public function testConcurrentRoleDisableBlocksNewBinding(): void
    {
        $actor = $this->actor();
        $target = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('um_role_race','Race',0,1)");
        $roleId = (int) $this->pdo->lastInsertId();

        // 主连接锁定角色行并准备停用（未提交）
        $this->pdo->beginTransaction();
        $stmt = $this->pdo->prepare('SELECT id FROM sys_role WHERE id=? FOR UPDATE');
        $stmt->execute([$roleId]);
        $this->pdo->prepare('UPDATE sys_role SET status=0 WHERE id=?')->execute([$roleId]);

        $base = sys_get_temp_dir() . '/ms_um_role_' . bin2hex(random_bytes(6));
        $ready = $base . '.ready';
        $go = $base . '.go';
        touch($go);
        $worker = dirname(__DIR__) . '/Support/user_role_worker.php';
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, $worker, $ready, $go, (string) $actor, (string) $target['id'], json_encode([$roleId])],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );

        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready);
            usleep(300000); // 让 Worker 阻塞在角色行锁上
            $this->pdo->commit();

            $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            $decoded = json_decode($out, true);
            $this->assertIsArray($decoded, 'Worker 输出非法：' . $out);
            $this->assertSame(422, (int) ($decoded['status'] ?? 0), '停用后的角色不得新增绑定');
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user_role WHERE user_id={$target['id']} AND role_id={$roleId}")->fetchColumn());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (is_resource($proc)) {
                @proc_terminate($proc, 9);
                @proc_close($proc);
            }
            @unlink($ready);
            @unlink($go);
        }
    }

    public function testListReturnsRoleCount(): void
    {
        $actor = $this->actor();
        $prefix = 'tu_um_rc_' . bin2hex(random_bytes(3));
        $u0 = $this->svc()->create($actor, 'um-rc-0', '127.0.0.1', 'phpunit', ['username' => $prefix . '_zero', 'password' => 'Init-26!']);
        $u1 = $this->svc()->create($actor, 'um-rc-1', '127.0.0.1', 'phpunit', ['username' => $prefix . '_one', 'password' => 'Init-26!']);
        $u2 = $this->svc()->create($actor, 'um-rc-2', '127.0.0.1', 'phpunit', ['username' => $prefix . '_two', 'password' => 'Init-26!']);

        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('um_role_rc1','RC1',0,1),('um_role_rc2','RC2',0,0)");
        $r1 = (int) $this->pdo->lastInsertId();
        $r2 = (int) $this->pdo->query("SELECT id FROM sys_role WHERE code='um_role_rc2'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([(int) $u1['id'], $r1]);
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([(int) $u2['id'], $r1]);
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([(int) $u2['id'], $r2]);

        $list = $this->svc()->list($prefix, null, '1', '20');
        $counts = [];
        foreach ($list['list'] as $row) {
            $counts[$row['username']] = $row['role_count'];
        }

        $this->assertSame(0, $counts[$prefix . '_zero']);
        $this->assertSame(1, $counts[$prefix . '_one']);
        $this->assertSame(2, $counts[$prefix . '_two'], 'role_count 必须包含停用角色');
    }

    public function testAuditFailureRollsBackUserChanges(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);

        $this->pdo->exec("CREATE TRIGGER trg_um_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->svc()->changeStatus($actor, 'um-fail-1', '127.0.0.1', 'phpunit', $user['id'], 0);
            $this->fail('审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_um_audit');
        }

        $this->assertSame(1, (int) $this->pdo->query("SELECT status FROM sys_user WHERE id={$user['id']}")->fetchColumn(), '状态必须回滚');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn());
    }

    public function testMissingSuperRoleFailsClosed(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);

        $superRoleId = $this->superRoleId();
        $original = $this->pdo->query('SELECT id,is_super FROM sys_role WHERE is_super=1')->fetchAll(PDO::FETCH_ASSOC);
        $this->pdo->exec('UPDATE sys_role SET is_super=0 WHERE is_super=1');
        try {
            $this->svc()->changeStatus($actor, 'um-fail-closed', '127.0.0.1', 'phpunit', $user['id'], 0);
            $this->fail('超管角色缺失必须 fail-closed');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $stmt = $this->pdo->prepare('UPDATE sys_role SET is_super=? WHERE id=?');
            foreach ($original as $row) {
                $stmt->execute([(int) $row['is_super'], (int) $row['id']]);
            }
            $this->assertSame(1, (int) $this->pdo->query("SELECT is_super FROM sys_role WHERE id={$superRoleId}")->fetchColumn());
        }
    }
}
