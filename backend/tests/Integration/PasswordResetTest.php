<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\PasswordService;
use app\support\ApiException;

#[CoversNothing]
final class PasswordResetTest extends BaseTestCase
{
    public function testAdminResetUsesPasswordChangedAndRevokesSessions(): void
    {
        $actor = $this->createUser('tu_pr_actor_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_pr_target_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));

        $before = $this->pdo->query("SELECT password_hash, password_changed_at FROM sys_user WHERE id={$target}")->fetch(PDO::FETCH_ASSOC);

        app(PasswordService::class)->reset($actor, $target, 'New-26!', 'it-pr-1', '127.0.0.1', 'phpunit');

        $after = $this->pdo->query("SELECT password_hash, must_change_password, password_changed_at FROM sys_user WHERE id={$target}")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotSame($before['password_hash'], $after['password_hash']);
        $this->assertSame(1, (int) $after['must_change_password']);
        $this->assertSame($before['password_changed_at'], $after['password_changed_at'], '重置密码不得更新 password_changed_at');

        $session = $this->pdo->query("SELECT status, end_reason FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('revoked', $session['status']);
        $this->assertSame('password_changed', $session['end_reason'], 'T04 合法 end_reason 必须是 password_changed');

        $audit = (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='password_reset_by_admin' AND target_id='{$target}'")->fetchColumn();
        $this->assertSame(1, $audit);
    }

    public function testAdminResetRejectsShortPassword(): void
    {
        $actor = $this->createUser('tu_pr_actor2_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_pr_target2_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');

        try {
            app(PasswordService::class)->reset($actor, $target, 'Abc12', 'it-pr-2', '127.0.0.1', 'phpunit');
            $this->fail('5 位密码必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }
}
