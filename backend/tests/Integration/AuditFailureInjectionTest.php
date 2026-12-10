<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\support\ApiException;

#[CoversNothing]
final class AuditFailureInjectionTest extends BaseTestCase
{
    private function hasTrigger(): bool
    {
        $n = $this->pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA='ms_test' AND TRIGGER_NAME='trg_ms_audit_fail'")->fetchColumn();
        return (int) $n > 0;
    }

    private function dropTrigger(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_ms_audit_fail');
    }

    public function testAuditFailureRollsBackAndTripsBreaker(): void
    {
        $user = $this->createUser('tu_audit_fail', 'Qa-Test-Pass-2026!');
        $token = str_repeat('z', 43);
        $sid = $this->createSession($user, $token);

        $before = $this->pdo->query("SELECT current_token_hash, prev_token_hash, grace_used, status FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);

        $this->pdo->exec("CREATE TRIGGER trg_ms_audit_fail BEFORE INSERT ON auth_audit_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected audit failure'");
        $this->assertTrue($this->hasTrigger(), 'Trigger 创建失败');

        $thrown = null;
        try {
            app(\app\auth\Service\RefreshService::class)->refresh($token, '127.0.0.1', 'phpunit', 'it-e04');
        } catch (ApiException $e) {
            $thrown = $e;
        } finally {
            $this->dropTrigger();
        }

        $this->assertNotNull($thrown, '审计失败时刷新必须失败');
        $this->assertSame(503, $thrown->getHttpStatus());

        // 无部分轮换
        $after = $this->pdo->query("SELECT current_token_hash, prev_token_hash, grace_used, status FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($before['current_token_hash'], $after['current_token_hash'], 'current 不得被部分更新');
        $this->assertSame($before['prev_token_hash'], $after['prev_token_hash']);
        $this->assertSame($before['grace_used'], $after['grace_used']);
        $this->assertSame('active', $after['status']);

        // 熔断与 pending
        $state = $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
        $this->assertSame('tripped', $state, '审计失败必须置 tripped');
        $pending = (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
        $this->assertSame(1, $pending, '必须登记 pending');

        // 无审计写入
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_audit_log')->fetchColumn());

        // Trigger 已删除，但熔断仍需拦截（真实 HTTP 由 AccessGuard 检查）
        $this->assertFalse($this->hasTrigger(), 'Trigger 必须删除');
        $blocked = false;
        try {
            app(\app\auth\Service\Breaker::class)->assertHealthy();
        } catch (ApiException $e) {
            $blocked = $e->getHttpStatus() === 503;
        }
        $this->assertTrue($blocked, '熔断期间必须拒绝认证请求');

        // 通过正式恢复命令处理 pending，不手工删除台账
        $backend = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($backend . '/think') . ' auth:audit-recover 2>&1';
        exec($cmd, $o1, $c1);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn(), '恢复命令应清空 pending');
        $this->assertSame(1, $this->auditCount('refresh_replay'), '恢复应写入且仅写一条重放审计');

        sleep((int) config('auth.breaker_cooldown') + 1);
        exec($cmd, $o2, $c2);
        $this->assertSame(0, $c2, '冷却后恢复命令应成功解除熔断');
        $this->assertSame('healthy', $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn());

        // 恢复后使用新会话验证正常轮换
        $user2 = $this->createUser('tu_audit_ok', 'Qa-Test-Pass-2026!');
        $token2 = str_repeat('y', 43);
        $this->createSession($user2, $token2);
        $result = app(\app\auth\Service\RefreshService::class)->refresh($token2, '127.0.0.1', 'phpunit', 'it-e04b');
        $this->assertIsString($result['refresh']);
        $this->assertSame(1, $this->auditCount('refresh_success'), '恢复后应有成功审计');
    }
}
