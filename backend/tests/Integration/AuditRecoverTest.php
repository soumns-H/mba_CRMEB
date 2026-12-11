<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class AuditRecoverTest extends BaseTestCase
{
    private function runRecover(): int
    {
        $backend = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($backend . '/think') . ' auth:audit-recover 2>&1';
        exec($cmd, $out, $code);
        return $code;
    }

    private function insertPending(string $sid, int $userId, string $presentedHash, string $intent = 'replay_candidate'): string
    {
        $opId = hash('sha256', $sid . '|' . $presentedHash . '|' . $intent);
        $this->pdo->prepare(
            'INSERT INTO auth_pending_op
             (operation_id, intent_type, request_id, session_id, user_id, end_reason, event_type, presented_token_hash, observed_hash_slot, created_at, attempts)
             VALUES (?,?,?,?,?,?,?,?,?,?,0)'
        )->execute([
            $opId, $intent, 'it-r3-' . substr($opId, 0, 8), $sid, $userId,
            'refresh_replay', 'refresh_replay', $presentedHash, 'prev', gmdate('Y-m-d H:i:s'),
        ]);
        return $opId;
    }

    private function trip(int $secondsAgo = 120): void
    {
        $this->pdo->exec("UPDATE auth_runtime_state SET state='tripped', tripped_at='" . gmdate('Y-m-d H:i:s', time() - $secondsAgo) . "' WHERE id=1");
    }

    private function state(): string
    {
        return (string) $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
    }

    private function pendingCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
    }

    private function sessionStatus(string $sid): string
    {
        return (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn();
    }

    private function replayScenario(): array
    {
        $user = $this->createUser('tu_r3', 'Qa-Test-Pass-2026!');
        $old = str_repeat('k', 43);
        $new = str_repeat('m', 43);
        $sid = $this->createSession($user, $new, [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 120),
            'grace_used'      => 1,
        ]);
        $opId = $this->insertPending($sid, $user, hash('sha256', $old));
        $this->trip();
        return [$sid, $opId];
    }

    public function testConfirmedReplayIsRevokedWithAuditAndReleased(): void
    {
        [$sid] = $this->replayScenario();

        $code = $this->runRecover();

        $this->assertSame(0, $code, '恢复命令应成功');
        $this->assertSame('revoked', $this->sessionStatus($sid), 'B9 成立必须撤销会话');
        $this->assertSame(1, $this->auditCount('refresh_replay'));
        $this->assertSame(0, $this->pendingCount());
        $this->assertSame('healthy', $this->state(), 'pending 清空且冷却已过应解除熔断');
    }

    public function testCandidateWithinGraceIsCancelledWithoutAudit(): void
    {
        $user = $this->createUser('tu_r3_grace', 'Qa-Test-Pass-2026!');
        $old = str_repeat('n', 43);
        $sid = $this->createSession($user, str_repeat('o', 43), [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s'),
            'grace_used'      => 0,
        ]);
        $this->insertPending($sid, $user, hash('sha256', $old));
        $this->trip();

        $code = $this->runRecover();

        $this->assertSame(0, $code);
        $this->assertSame('active', $this->sessionStatus($sid), '候选不成立不得撤销');
        $this->assertSame(0, $this->auditCount('refresh_replay'), '候选不成立不得写重放审计');
        $this->assertSame(0, $this->pendingCount());
        $this->assertSame('healthy', $this->state());
    }

    public function testDisabledUserCancelsCandidate(): void
    {
        $user = $this->createUser('tu_r3_disabled', 'Qa-Test-Pass-2026!');
        $old = str_repeat('p', 43);
        $sid = $this->createSession($user, str_repeat('q', 43), [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 120),
            'grace_used'      => 1,
        ]);
        $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id={$user}");
        $this->insertPending($sid, $user, hash('sha256', $old));
        $this->trip();

        $this->runRecover();

        $this->assertSame('active', $this->sessionStatus($sid));
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame(0, $this->pendingCount());
    }

    public function testNullRotatedAtKeepsPendingAndBreakerTripped(): void
    {
        $user = $this->createUser('tu_r3_null', 'Qa-Test-Pass-2026!');
        $old = str_repeat('r', 43);
        $sid = $this->createSession($user, str_repeat('s', 43), [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => null,
            'grace_used'      => 0,
        ]);
        $this->insertPending($sid, $user, hash('sha256', $old));
        $this->trip();

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount(), '数据异常必须保留 pending');
        $this->assertSame('active', $this->sessionStatus($sid));
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame('tripped', $this->state(), 'pending 未处理不得释放熔断');
    }

    public function testAuditFailureKeepsPendingAndTripped(): void
    {
        [$sid] = $this->replayScenario();
        $this->pdo->exec("CREATE TRIGGER trg_r3_audit_fail BEFORE INSERT ON auth_audit_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        try {
            $this->runRecover();
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_r3_audit_fail');
        }

        $this->assertSame(1, $this->pendingCount(), '审计失败必须保留 pending');
        $this->assertSame('active', $this->sessionStatus($sid), '事务回滚后会话不得被撤销');
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame('tripped', $this->state());
    }

    public function testIdempotentWhenAuditAlreadyExists(): void
    {
        [$sid, $opId] = $this->replayScenario();
        $this->pdo->prepare(
            'INSERT INTO auth_audit_log (event_type, actor_user_id, target_type, target_id, result, request_id, operation_id, ip, user_agent)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute(['refresh_replay', 1, 'session', $sid, 'failure', 'it-r3-prev', $opId, '', '']);

        $this->runRecover();

        $this->assertSame(0, $this->pendingCount(), '已有审计时清空 pending');
        $this->assertSame(1, $this->auditCount('refresh_replay'), '不得重复写审计');
        $this->assertSame('active', $this->sessionStatus($sid), '已完成的操作不应再次撤销');
    }
}
