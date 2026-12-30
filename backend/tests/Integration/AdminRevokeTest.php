<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\SessionRevokeService;
use app\support\ApiException;

#[CoversNothing]
final class AdminRevokeTest extends BaseTestCase
{
    private function svc(): SessionRevokeService
    {
        return app(SessionRevokeService::class);
    }

    private function recover(): int
    {
        $backend = dirname(__DIR__, 2);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($backend . '/think') . ' auth:audit-recover 2>&1', $o, $c);
        return $c;
    }

    private function sessionRow(string $sid): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM auth_session WHERE id=?');
        $stmt->execute([$sid]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function pending(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
    }

    private function state(): string
    {
        return (string) $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
    }

    private function tripOld(): void
    {
        $this->pdo->exec("UPDATE auth_runtime_state SET state='tripped', tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");
    }

    private function auditOf(string $sid): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM auth_audit_log WHERE event_type='session_revoked' AND target_id=? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$sid]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function testActiveSessionRevokedWithAudit(): void
    {
        $actor = $this->createUser('tu_actor_a', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_a', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('a', 43));

        $this->svc()->adminRevoke($actor, $target, $sid, 'it-b3s-001', '127.0.0.1', 'phpunit');

        $row = $this->sessionRow($sid);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('admin_revoked', $row['end_reason']);
        $this->assertNotNull($row['ended_at']);

        $audit = $this->auditOf($sid);
        $this->assertNotNull($audit);
        $this->assertSame((string) $actor, (string) $audit['actor_user_id']);
        $this->assertSame('success', $audit['result']);
        $this->assertSame(['reason' => 'admin_revoked'], json_decode((string) $audit['meta'], true));
        $this->assertSame(0, $this->pending(), '成功操作不留待恢复记录');
        $this->assertSame('healthy', $this->state());
        app(\app\auth\Service\Breaker::class)->assertHealthy();
    }

    public function testBuiltInAdminCannotBeForcedOfflineOrRevokedByRecovery(): void
    {
        $actor = $this->createUser('tu_actor_protected', 'Qa-Test-Pass-2026!');
        $id = $this->pdo->query("SELECT id FROM sys_user WHERE username='admin'")->fetchColumn();
        $target = $id === false ? $this->createUser('admin', 'Qa-Test-Pass-2026!') : (int) $id;
        $sid = $this->createSession($target, str_repeat('a', 43));
        try {
            try {
                $this->svc()->adminRevoke($actor, $target, $sid, 'it-protected', '127.0.0.1', 'phpunit');
                $this->fail('内置管理员不可被强制下线');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
            $this->assertSame('active', $this->sessionRow($sid)['status']);
            $this->assertSame(0, $this->pending());
            $this->assertSame('healthy', $this->state());

            $opId = $this->svc()->operationId($target, $sid, $actor, 'it-protected');
            $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
                ->execute([$opId, 'admin_revoke', 'it-protected', $sid, $target, $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);
            $this->tripOld();
            $this->assertSame(0, $this->recover());
            $this->assertSame('active', $this->sessionRow($sid)['status']);
            $this->assertNull($this->auditOf($sid));
            $this->assertSame(0, $this->pending());
            $this->assertSame('healthy', $this->state());
        } finally {
            $this->pdo->prepare('DELETE FROM auth_session WHERE id=?')->execute([$sid]);
            if ($id === false) {
                $this->pdo->exec("DELETE FROM sys_user WHERE id=$target");
            }
        }
    }

    public function testAlreadyTerminatedKeepsOriginalReason(): void
    {
        $actor = $this->createUser('tu_actor_b', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_b', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('b', 43), ['status' => 'revoked', 'end_reason' => 'logout']);

        $this->svc()->adminRevoke($actor, $target, $sid, 'it-b3s-002', '127.0.0.1', 'phpunit');

        $row = $this->sessionRow($sid);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('logout', $row['end_reason'], '不得覆盖原终止原因');

        $audit = $this->auditOf($sid);
        $this->assertSame('already_terminated', json_decode((string) $audit['meta'], true)['reason']);
        $this->assertSame('logout', json_decode((string) $audit['meta'], true)['from_reason']);
    }

    public function testDisabledTargetStillRevocable(): void
    {
        $actor = $this->createUser('tu_actor_c', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_c', 'Qa-Test-Pass-2026!');
        $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id={$target}");
        $sid = $this->createSession($target, str_repeat('c', 43));

        $this->svc()->adminRevoke($actor, $target, $sid, 'it-b3s-003', '127.0.0.1', 'phpunit');
        $this->assertSame('revoked', $this->sessionRow($sid)['status']);
    }

    public function testMissingOrForeignTargetReturns404WithoutPending(): void
    {
        $actor = $this->createUser('tu_actor_d', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_d', 'Qa-Test-Pass-2026!');
        $other = $this->createUser('tu_other_d', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('d', 43));

        foreach ([
            [999999, $sid],
            [$target, '01JABCDEFGHJKMNPQRSTVWXYZ0'],
            [$other, $sid],
        ] as [$uid, $s]) {
            try {
                $this->svc()->adminRevoke($actor, $uid, $s, 'it-b3s-004', '127.0.0.1', 'phpunit');
                $this->fail('非法目标必须 404');
            } catch (ApiException $e) {
                $this->assertSame(404, $e->getHttpStatus());
            }
        }
        $this->assertSame(0, $this->pending(), '预检失败不得登记 pending');
    }

    public function testAuditFailureRollsBackAndTripsBreaker(): void
    {
        $actor = $this->createUser('tu_actor_e', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_e', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('e', 43));

        $this->pdo->exec("CREATE TRIGGER trg_b3s_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->svc()->adminRevoke($actor, $target, $sid, 'it-b3s-005', '127.0.0.1', 'phpunit');
            $this->fail('审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_b3s_audit');
        }

        $this->assertSame('active', $this->sessionRow($sid)['status'], '业务事务必须回滚');
        $this->assertSame(1, $this->pending(), 'pending 必须保留');
        $this->assertSame('tripped', $this->state());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked'")->fetchColumn());

        // 恢复：冷却已过 + 触发命令
        $this->tripOld();
        $code = $this->recover();

        $this->assertSame(0, $code);
        $this->assertSame('revoked', $this->sessionRow($sid)['status']);
        $this->assertSame('admin_revoked', $this->sessionRow($sid)['end_reason']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked'")->fetchColumn());
        $this->assertSame(0, $this->pending());
        $this->assertSame('healthy', $this->state());
    }

    public function testResidualPendingWithConsistentAuditIsCleaned(): void
    {
        $actor = $this->createUser('tu_actor_f', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_f', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('f', 43), ['status' => 'revoked', 'end_reason' => 'admin_revoked']);

        $opId = hash('sha256', 'op-f');
        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
            ->execute([$opId, 'admin_revoke', 'it-b3s-006', $sid, $target, $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);
        $this->pdo->prepare('INSERT INTO auth_audit_log (event_type,actor_user_id,target_type,target_id,result,request_id,operation_id,ip,user_agent,meta,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['session_revoked', $actor, 'session', $sid, 'success', 'it-b3s-006', $opId, '', '', json_encode(['reason' => 'admin_revoked']), gmdate('Y-m-d H:i:s')]);
        $this->tripOld();

        $this->recover();

        $this->assertSame(0, $this->pending());
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked'")->fetchColumn(), '不得重复写审计');
        $this->assertSame('healthy', $this->state());
    }

    public function testInconsistentAuditBlocksRecovery(): void
    {
        $actor = $this->createUser('tu_actor_g', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_g', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('g', 43), ['status' => 'revoked', 'end_reason' => 'admin_revoked']);

        $opId = hash('sha256', 'op-g');
        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
            ->execute([$opId, 'admin_revoke', 'it-b3s-007', $sid, $target, $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);
        $this->pdo->prepare('INSERT INTO auth_audit_log (event_type,actor_user_id,target_type,target_id,result,request_id,operation_id,ip,user_agent,meta,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['session_revoked', 999999, 'session', $sid, 'success', 'it-b3s-007', $opId, '', '', json_encode(['reason' => 'admin_revoked']), gmdate('Y-m-d H:i:s')]);
        $this->tripOld();

        $this->recover();

        $this->assertSame(1, $this->pending(), '不一致必须保留 pending');
        $this->assertSame('tripped', $this->state());
        $this->assertSame(1, (int) $this->pdo->query('SELECT attempts FROM auth_pending_op')->fetchColumn(), 'blocked 应增加 attempts');
    }

    public function testAttemptsLimitStopsRetry(): void
    {
        $actor = $this->createUser('tu_actor_h', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_h', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, str_repeat('h', 43));
        $opId = hash('sha256', 'op-h');
        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,5)')
            ->execute([$opId, 'admin_revoke', 'it-b3s-008', $sid, $target, null, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);
        $this->tripOld();

        $this->recover();

        $this->assertSame(1, $this->pending());
        $this->assertSame(5, (int) $this->pdo->query('SELECT attempts FROM auth_pending_op')->fetchColumn(), '达到上限后不得再增加');
        $this->assertSame('active', $this->sessionRow($sid)['status']);
    }

    public function testTamperedPendingEventTypeBlocksRecovery(): void
    {
        $this->assertTamperedPendingBlocked('event_type', 'refresh_replay');
    }

    public function testTamperedPendingEndReasonBlocksRecovery(): void
    {
        $this->assertTamperedPendingBlocked('end_reason', 'replay_detected');
    }

    public function testTamperedPendingWithoutAuditBlocksRecovery(): void
    {
        $this->assertTamperedPendingBlocked('event_type', 'refresh_replay', false);
    }

    public function testTamperedEndReasonWithoutAuditBlocksRecovery(): void
    {
        $this->assertTamperedPendingBlocked('end_reason', 'replay_detected', false);
    }

    private function assertTamperedPendingBlocked(string $column, string $value, bool $withAudit = true): void
    {
        $suffix = $column . ($withAudit ? 'a' : 'n');
        $actor = $this->createUser('tu_actor_t_' . $suffix, 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_t_' . $suffix, 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), [
            'status' => 'revoked', 'end_reason' => 'admin_revoked',
        ]);

        $opId = hash('sha256', 'op-tamper-' . $suffix);
        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
            ->execute([$opId, 'admin_revoke', 'it-b3s-tamper', $sid, $target, $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);
        $this->pdo->prepare("UPDATE auth_pending_op SET {$column}=? WHERE operation_id=?")->execute([$value, $opId]);

        if ($withAudit) {
            $this->pdo->prepare('INSERT INTO auth_audit_log (event_type,actor_user_id,target_type,target_id,result,request_id,operation_id,ip,user_agent,meta,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(['session_revoked', $actor, 'session', $sid, 'success', 'it-b3s-tamper', $opId, '', '', json_encode(['reason' => 'admin_revoked']), gmdate('Y-m-d H:i:s')]);
        }
        $this->tripOld();

        $this->recover();

        $this->assertSame(1, $this->pending(), "篡改 {$column} 必须保留 pending");
        $this->assertSame('tripped', $this->state());
        $this->assertSame(1, (int) $this->pdo->query('SELECT attempts FROM auth_pending_op WHERE operation_id=' . $this->pdo->quote($opId))->fetchColumn());
        $expectedAudit = $withAudit ? 1 : 0;
        $this->assertSame($expectedAudit, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked'")->fetchColumn(), '不得新增审计');
    }

    public function testInvalidRequestIdBlocksRecovery(): void
    {
        $actor = $this->createUser('tu_actor_rid', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_target_rid', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $opId = hash('sha256', 'op-bad-rid');

        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
            ->execute([$opId, 'admin_revoke', 'bad request id!', $sid, $target, $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);
        $this->tripOld();

        $this->recover();

        $this->assertSame(1, $this->pending(), 'request_id 非法必须保留 pending');
        $this->assertSame('active', $this->sessionRow($sid)['status'], '不得撤销');
        $this->assertSame('tripped', $this->state());
        $this->assertSame(1, (int) $this->pdo->query('SELECT attempts FROM auth_pending_op')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked'")->fetchColumn());
    }

    public function testReplayRecoveryStillWorks(): void
    {
        // 简单回归：replay_candidate 的 confirmed 分支仍可撤销
        $user = $this->createUser('tu_actor_i', 'Qa-Test-Pass-2026!');
        $old = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $sid = $this->createSession($user, str_repeat('i', 43), [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 120),
            'grace_used'      => 1,
        ]);
        $opId = hash('sha256', 'op-i');
        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,end_reason,event_type,created_at,attempts,presented_token_hash,observed_hash_slot) VALUES (?,?,?,?,?,?,?,?,0,?,?)')
            ->execute([$opId, 'replay_candidate', 'it-b3s-009', $sid, $user, 'replay_detected', 'refresh_replay', gmdate('Y-m-d H:i:s'), hash('sha256', $old), 'prev']);
        $this->tripOld();

        $this->recover();

        $this->assertSame('revoked', $this->sessionRow($sid)['status']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='refresh_replay'")->fetchColumn());
        $this->assertSame(0, $this->pending());
    }
}
