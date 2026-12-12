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
        $this->pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'tu_um_%')");
        $this->pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'tu_um_%')");
        $this->pdo->exec("DELETE FROM sys_user WHERE username LIKE 'tu_um_%'");
        $this->pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code LIKE 'um_role_%')");
        $this->pdo->exec("DELETE FROM sys_user_role WHERE role_id IN (SELECT id FROM sys_role WHERE code LIKE 'um_role_%')");
        $this->pdo->exec("DELETE FROM sys_role WHERE code LIKE 'um_role_%'");
        $this->superRoleId();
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
        $id = (int) $this->pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
        if ($id === 0) {
            $code = 'um_role_super_' . bin2hex(random_bytes(4));
            $this->pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,1,1)')->execute([$code, $code]);
            $id = (int) $this->pdo->lastInsertId();
        }
        return $id;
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
            'password' => 'Init-Pass-2026!',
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
            'password' => 'Init-Pass-2026!',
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
            $this->svc()->create($actor, 'um-x', '127.0.0.1', 'phpunit', ['username' => 'ab', 'password' => 'Init-Pass-2026!']);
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
        $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id IN (SELECT user_id FROM sys_user_role WHERE role_id={$superRole} AND user_id <> {$superActor})");

        try {
            $this->svc()->changeStatus($superActor, 'um-last-1', '127.0.0.1', 'phpunit', (string) $superActor, 0);
            $this->fail('最后一个超管不可禁用');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }
    }

    public function testResetPasswordRevokesSessionsAndAuditsOnce(): void
    {
        $actor = $this->actor();
        $user = $this->createUserVia('tu_um_' . bin2hex(random_bytes(4)), $actor);
        $sid = $this->createSession((int) $user['id'], rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $before = (string) $this->pdo->query("SELECT password_hash FROM sys_user WHERE id={$user['id']}")->fetchColumn();

        $this->svc()->resetPassword($actor, 'um-rp-1', '127.0.0.1', 'phpunit', $user['id'], 'New-Pass-2026!');

        $after = $this->pdo->query("SELECT password_hash, must_change_password FROM sys_user WHERE id={$user['id']}")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotSame($before, $after['password_hash']);
        $this->assertSame(1, (int) $after['must_change_password']);
        $row = $this->pdo->query("SELECT status, end_reason FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('password_changed', $row['end_reason']);
        $this->assertSame(1, $this->auditTotal('password_reset_by_admin'));
        $this->assertSame(0, $this->auditTotal('session_revoked'));

        try {
            $this->svc()->resetPassword($actor, 'um-rp-2', '127.0.0.1', 'phpunit', (string) $actor, 'New-Pass-2026!');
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
        $this->pdo->exec('UPDATE sys_role SET is_super=0 WHERE is_super=1');
        try {
            $this->svc()->changeStatus($actor, 'um-fail-closed', '127.0.0.1', 'phpunit', $user['id'], 0);
            $this->fail('超管角色缺失必须 fail-closed');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec("UPDATE sys_role SET is_super=1 WHERE id={$superRoleId}");
        }
    }
}
