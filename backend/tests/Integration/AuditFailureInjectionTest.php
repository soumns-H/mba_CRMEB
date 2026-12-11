<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\support\ApiException;

#[CoversNothing]
final class AuditFailureInjectionTest extends BaseTestCase
{
    private const TRIGGER = 'trg_ms_audit_fail';

    /** 独立连接查询，避免复用测试连接造成假阴性 */
    private function triggerCount(): int
    {
        $pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?');
        $stmt->execute(['ms_test', self::TRIGGER]);
        return (int) $stmt->fetchColumn();
    }

    private function dropTrigger(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS ' . self::TRIGGER);
    }

    public function testAuditFailureRollsBackTripsBreakerAndRecovers(): void
    {
        $this->assertSame(0, $this->triggerCount(), '测试前存在残留 Trigger，拒绝继续');

        $user = $this->createUser('tu_audit_fail', 'Qa-Test-Pass-2026!');
        $token = str_repeat('z', 43);
        $sid = $this->createSession($user, $token);
        $before = $this->pdo->query("SELECT current_token_hash, prev_token_hash, grace_used, status FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);

        $created = false;
        try {
            $this->pdo->exec("CREATE TRIGGER " . self::TRIGGER . " BEFORE INSERT ON auth_audit_log
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected audit failure'");
            $created = true;
            $this->assertSame(1, $this->triggerCount(), 'Trigger 未创建成功');

            $thrown = null;
            try {
                app(\app\auth\Service\RefreshService::class)->refresh($token, '127.0.0.1', 'phpunit', 'it-e04');
            } catch (ApiException $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, '审计失败时刷新必须失败');
            $this->assertSame(503, $thrown->getHttpStatus());

            $after = $this->pdo->query("SELECT current_token_hash, prev_token_hash, grace_used, status FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($before['current_token_hash'], $after['current_token_hash'], 'current 不得部分更新');
            $this->assertSame($before['prev_token_hash'], $after['prev_token_hash']);
            $this->assertSame($before['grace_used'], $after['grace_used']);
            $this->assertSame('active', $after['status']);

            $this->assertSame('tripped', $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn());
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_audit_log')->fetchColumn());

            // 清理 Trigger 后验证熔断仍拦截
            $this->dropTrigger();
            $created = false;
            $this->assertSame(0, $this->triggerCount(), 'Trigger 删除失败');

            $blocked = false;
            try {
                app(\app\auth\Service\Breaker::class)->assertHealthy();
            } catch (ApiException $e) {
                $blocked = $e->getHttpStatus() === 503;
            }
            $this->assertTrue($blocked, '熔断期间必须拒绝认证请求');

            // 正式恢复命令（不手工删除台账）
            $backend = dirname(__DIR__, 2);
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($backend . '/think') . ' auth:audit-recover 2>&1';
            exec($cmd, $o1, $c1);
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn(), '恢复命令应清空 pending');
            $this->assertSame(0, $this->auditCount('refresh_replay'), 'S1 审计失败的候选不构成重放，不得写 replay 审计');
            $this->assertSame('active', $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn(), '候选不成立不得撤销会话');

            sleep((int) config('auth.breaker_cooldown') + 1);
            exec($cmd, $o2, $c2);
            $this->assertSame(0, $c2, '冷却后恢复命令应成功解除熔断');
            $this->assertSame('healthy', $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn());

            $user2 = $this->createUser('tu_audit_ok', 'Qa-Test-Pass-2026!');
            $token2 = str_repeat('y', 43);
            $this->createSession($user2, $token2);
            $result = app(\app\auth\Service\RefreshService::class)->refresh($token2, '127.0.0.1', 'phpunit', 'it-e04b');
            $this->assertIsString($result['refresh']);
            $this->assertSame(1, $this->auditCount('refresh_success'));
        } finally {
            if ($created || $this->triggerCount() > 0) {
                $this->dropTrigger();
            }
            $this->assertSame(0, $this->triggerCount(), '测试结束后仍存在 Trigger');
        }
    }
}
