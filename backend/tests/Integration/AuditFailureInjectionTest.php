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

        // Trigger 已删除，恢复后正常轮换
        $this->assertFalse($this->hasTrigger(), 'Trigger 必须删除');
        $result = app(\app\auth\Service\RefreshService::class)->refresh($token, '127.0.0.1', 'phpunit', 'it-e04b');
        $this->assertIsString($result['refresh']);
        $this->assertSame(1, $this->auditCount('refresh_success'), '恢复后应有成功审计');
    }
}
