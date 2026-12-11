<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class AuditRecoverTest extends BaseTestCase
{
    private const END_REASON = 'prev_slot_reuse';

    private function runRecover(): int
    {
        $backend = dirname(__DIR__, 2);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($backend . '/think') . ' auth:audit-recover 2>&1';
        exec($cmd, $out, $code);
        return $code;
    }

    private function trip(int $secondsAgo = 120): void
    {
        $this->pdo->exec("UPDATE auth_runtime_state SET state='tripped', tripped_at='"
            . gmdate('Y-m-d H:i:s', time() - $secondsAgo) . "' WHERE id=1");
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

    private function insertPending(string $sid, int $userId, string $presentedHash, string $intent = 'replay_candidate', string $requestId = ''): string
    {
        $opId = hash('sha256', $sid . '|' . $presentedHash . '|' . $intent . '|' . $requestId);
        $this->pdo->prepare(
            'INSERT INTO auth_pending_op
             (operation_id, intent_type, request_id, session_id, user_id, end_reason, event_type, presented_token_hash, observed_hash_slot, created_at, attempts)
             VALUES (?,?,?,?,?,?,?,?,?,?,0)'
        )->execute([
            $opId, $intent, $requestId !== '' ? $requestId : 'it-r3-' . substr($opId, 0, 8),
            $sid, $userId, self::END_REASON, 'refresh_replay', $presentedHash, 'prev', gmdate('Y-m-d H:i:s'),
        ]);
        return $opId;
    }

    /** @return array{sid:string,uid:int,op:string} */
    private function scenario(array $sessionOverrides = [], bool $badOwner = false, bool $userDisabled = false, bool $userMissing = false): array
    {
        $old = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $uid = $userMissing ? 999999 : $this->createUser('tu_r3_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        if ($userDisabled) {
            $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id={$uid}");
        }

        $owner = $badOwner ? $this->createUser('tu_other_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!') : $uid;

        $defaults = [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 120),
            'grace_used'      => 1,
        ];
        $sid = $this->createSession(
            $owner,
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            array_merge($defaults, $sessionOverrides)
        );
        $opId = $this->insertPending($sid, $uid, hash('sha256', $old));
        $this->trip();

        return ['sid' => $sid, 'uid' => $uid, 'op' => $opId];
    }

    public function testConfirmedReplayRevokesWithConsistentAudit(): void
    {
        $s = $this->scenario();

        $this->assertSame(0, $this->runRecover());

        $this->assertSame('revoked', $this->sessionStatus($s['sid']));
        $this->assertSame(1, $this->auditCount('refresh_replay'));
        $audit = $this->pdo->query('SELECT result, meta, request_id FROM auth_audit_log')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('success', $audit['result'], 'T04 一致性核对要求 result=success');
        $this->assertSame(['reason' => self::END_REASON], json_decode((string) $audit['meta'], true));
        $this->assertSame(0, $this->pendingCount());
        $this->assertSame('healthy', $this->state());
    }

    public function testGraceStillValidCancelsCandidate(): void
    {
        $s = $this->scenario(['rotated_at' => gmdate('Y-m-d H:i:s'), 'grace_used' => 0]);

        $this->assertSame(0, $this->runRecover());

        $this->assertSame('active', $this->sessionStatus($s['sid']));
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame(0, $this->pendingCount());
    }

    public function testDisabledUserCancelsCandidate(): void
    {
        $s = $this->scenario([], false, true);

        $this->runRecover();

        $this->assertSame('active', $this->sessionStatus($s['sid']));
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame(0, $this->pendingCount());
    }

    public function testMissingUserKeepsPendingAndBreaker(): void
    {
        $s = $this->scenario([], false, false, true);

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount(), '用户缺失必须保留 pending');
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame('tripped', $this->state());
        $this->assertSame('active', $this->sessionStatus($s['sid']));
    }

    public function testMissingSessionKeepsPending(): void
    {
        $sid = \app\auth\Support\Random::ulid();
        $uid = $this->createUser('tu_r3_nosession', 'Qa-Test-Pass-2026!');
        $this->insertPending($sid, $uid, hash('sha256', str_repeat('a', 43)));
        $this->trip();

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount(), 'Session 缺失必须保留 pending');
        $this->assertSame('tripped', $this->state());
    }

    public function testOwnershipMismatchKeepsPending(): void
    {
        $s = $this->scenario([], true);

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount(), '归属不一致必须保留 pending');
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame('tripped', $this->state());
    }

    public function testTerminatedSessionCancelsWithoutOverwriting(): void
    {
        $s = $this->scenario(['status' => 'revoked', 'end_reason' => 'logout']);

        $this->runRecover();

        $this->assertSame(0, $this->pendingCount());
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $row = $this->pdo->query("SELECT status, end_reason FROM auth_session WHERE id='{$s['sid']}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('logout', $row['end_reason'], '不得覆盖原有归因');
    }

    public function testExpiredSessionCancelsCandidate(): void
    {
        $s = $this->scenario(['absolute_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);

        $this->runRecover();

        $this->assertSame(0, $this->pendingCount());
        $this->assertSame(0, $this->auditCount('refresh_replay'));
        $this->assertSame('active', $this->sessionStatus($s['sid']), 'CLI 不做业务清理');
    }

    public function testNullRotatedAtKeepsPending(): void
    {
        $s = $this->scenario(['rotated_at' => null]);

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount());
        $this->assertSame('tripped', $this->state());
    }

    public function testClockAnomalyKeepsPendingWhetherGraceUsedOrNot(): void
    {
        $future = gmdate('Y-m-d H:i:s', time() + 300);
        $a = $this->scenario(['rotated_at' => $future, 'grace_used' => 0]);
        $this->runRecover();
        $this->assertSame(1, $this->pendingCount(), 'Δ<0 且 grace_used=0 必须保留');

        $b = $this->scenario(['rotated_at' => $future, 'grace_used' => 1]);
        $this->runRecover();
        $this->assertSame(2, $this->pendingCount(), 'Δ<0 且 grace_used=1 必须保留');
        $this->assertSame('tripped', $this->state());
        $this->assertSame(0, $this->auditCount('refresh_replay'));
    }

    private function insertAudit(array $overrides = []): void
    {
        $row = array_merge([
            'event_type' => 'refresh_replay', 'actor_user_id' => 0, 'target_type' => 'session',
            'target_id' => '', 'result' => 'success', 'request_id' => '', 'operation_id' => '',
            'ip' => '', 'user_agent' => '', 'meta' => json_encode(['reason' => self::END_REASON]),
        ], $overrides);
        $cols = implode(',', array_keys($row));
        $marks = implode(',', array_fill(0, count($row), '?'));
        $this->pdo->prepare("INSERT INTO auth_audit_log ({$cols}) VALUES ({$marks})")->execute(array_values($row));
    }

    public function testIdempotentWhenAuditIsConsistent(): void
    {
        $s = $this->scenario();
        $this->pdo->exec("UPDATE auth_session SET status='revoked', end_reason='replay_detected' WHERE id='{$s['sid']}'");
        $opRow = $this->pdo->query("SELECT request_id FROM auth_pending_op WHERE operation_id='{$s['op']}'")->fetch(PDO::FETCH_ASSOC);
        $this->insertAudit([
            'actor_user_id' => $s['uid'], 'target_id' => $s['sid'],
            'request_id' => $opRow['request_id'], 'operation_id' => $s['op'],
        ]);

        $code = $this->runRecover();

        $this->assertSame(0, $code);
        $this->assertSame(0, $this->pendingCount());
        $this->assertSame(1, $this->auditCount('refresh_replay'), '不得重复写审计');
    }

    public function testInconsistentAuditKeepsPendingAndBreaker(): void
    {
        $s = $this->scenario();
        $this->insertAudit([
            'actor_user_id' => $s['uid'], 'target_id' => $s['sid'],
            'request_id' => 'mismatched-request-id', 'operation_id' => $s['op'],
        ]);

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount(), '不一致必须保留 pending');
        $this->assertSame('tripped', $this->state());
        $this->assertSame(1, $this->auditCount('refresh_replay'), '不得新增审计');
    }

    public function testUnknownIntentIsNotCleanedEvenWithAudit(): void
    {
        $s = $this->scenario();
        $this->pdo->exec("UPDATE auth_pending_op SET intent_type='admin_revoke' WHERE operation_id='{$s['op']}'");
        $opRow = $this->pdo->query("SELECT request_id FROM auth_pending_op WHERE operation_id='{$s['op']}'")->fetch(PDO::FETCH_ASSOC);
        $this->insertAudit([
            'actor_user_id' => $s['uid'], 'target_id' => $s['sid'],
            'request_id' => $opRow['request_id'], 'operation_id' => $s['op'],
        ]);

        $this->runRecover();

        $this->assertSame(1, $this->pendingCount(), '未知 intent 不得被本轮清理');
        $this->assertSame('tripped', $this->state());
    }

    public function testCrashAfterOnlineReplayCommitConvergesOnRecovery(): void
    {
        // 模拟在线路径已撤销 + 已写审计 + 已提交，但 pending 删除前进程中断
        $old = str_repeat('c', 43);
        $uid = $this->createUser('tu_r3_crash', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($uid, str_repeat('d', 43), [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 120),
            'grace_used'      => 1,
            'status'          => 'revoked',
            'end_reason'      => 'replay_detected',
        ]);
        $requestId = 'it-r3-crash-001';
        $opId = $this->insertPending($sid, $uid, hash('sha256', $old), 'replay_candidate', $requestId);
        $this->pdo->exec("UPDATE auth_pending_op SET end_reason='replay_detected', actor_user_id={$uid} WHERE operation_id='{$opId}'");
        $this->insertAudit([
            'actor_user_id' => $uid, 'target_id' => $sid,
            'request_id' => $requestId, 'operation_id' => $opId,
            'meta' => json_encode(['reason' => 'replay_detected']),
        ]);
        $this->trip();

        $code = $this->runRecover();

        $this->assertSame(0, $code, '一致性核对应通过并解除熔断');
        $this->assertSame(0, $this->pendingCount());
        $this->assertSame(1, $this->auditCount('refresh_replay'), '不得重复写审计');
        $this->assertSame('healthy', $this->state());
    }

    public function testIdleBoundaryAtExactlyTtlCancelsCandidate(): void
    {
        $old = str_repeat('e', 43);
        $uid = $this->createUser('tu_r3_idle', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($uid, str_repeat('f', 43), [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 120),
            'grace_used'      => 1,
            'last_seen_at'    => gmdate('Y-m-d H:i:s', time() - (int) config('auth.idle_ttl')),
        ]);
        $this->insertPending($sid, $uid, hash('sha256', $old));
        $this->trip();

        $this->runRecover();

        $this->assertSame(0, $this->pendingCount(), '恰好达到 idle_ttl 即视为超期 → 取消候选');
        $this->assertSame(0, $this->auditCount('refresh_replay'), '超期不得写 replay 审计');
        $this->assertSame('active', $this->sessionStatus($sid), 'CLI 不做业务清理');
    }
}
