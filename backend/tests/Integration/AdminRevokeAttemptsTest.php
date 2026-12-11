<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class AdminRevokeAttemptsTest extends BaseTestCase
{
    /** @return array{0:int,1:string} */
    private function recover(): array
    {
        $backend = dirname(__DIR__, 2);
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($backend . '/think') . ' auth:audit-recover 2>&1', $out, $c);
        return [$c, implode("\n", $out)];
    }

    private function pendingRow(string $opId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM auth_pending_op WHERE operation_id=?');
        $stmt->execute([$opId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function state(): string
    {
        return (string) $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
    }

    private function setupPending(?int $actorOverride = null, string $opSuffix = 'a'): array
    {
        $actor = $this->createUser('tu_att_actor_' . $opSuffix, 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_att_target_' . $opSuffix, 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $opId = hash('sha256', 'op-att-' . $opSuffix . '-' . bin2hex(random_bytes(4)));

        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
            ->execute([$opId, 'admin_revoke', 'it-att-' . $opSuffix, $sid, $target, $actorOverride ?? $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);

        $this->pdo->exec("UPDATE auth_runtime_state SET state='tripped', tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");

        return [$opId, $sid, $target, $actor];
    }

    public function testExceptionPathIncrementsAttemptsAndStopsAtFive(): void
    {
        [$opId, $sid] = $this->setupPending(null, 'five');
        $this->pdo->exec("CREATE TRIGGER trg_att_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            for ($i = 1; $i <= 5; $i++) {
                $this->recover();
                $this->assertSame($i, (int) $this->pendingRow($opId)['attempts'], '第 ' . $i . ' 次失败后 attempts');
            }
            $this->assertSame(5, (int) $this->pendingRow($opId)['attempts']);
            $this->assertSame('active', (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn());
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE operation_id='{$opId}'")->fetchColumn());
            $this->assertSame('tripped', $this->state());

            // 第 6 次：达到上限，不再处理、不再增加
            $this->recover();
            $this->assertSame(5, (int) $this->pendingRow($opId)['attempts'], '达到上限后不得继续重试');
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_att_audit');
        }
    }

    public function testAttemptsUpdateFailureKeepsPendingAndTripped(): void
    {
        [$opId, $sid] = $this->setupPending(null, 'updfail');
        $this->pdo->exec("CREATE TRIGGER trg_att_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        $this->pdo->exec("CREATE TRIGGER trg_att_pending BEFORE UPDATE ON auth_pending_op FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            [$code, $out] = $this->recover();
            $this->assertStringContainsString('attempts update failed', $out, 'CLI 应输出 attempts 更新失败告警');
            $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE operation_id='{$opId}'")->fetchColumn(), 'pending 必须保留');
            $this->assertSame(0, (int) $this->pendingRow($opId)['attempts'], '更新失败时计数保持原值');
            $this->assertSame('active', (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn());
            $this->assertSame('tripped', $this->state(), '计数失败不得解除熔断');
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_att_audit');
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_att_pending');
        }
    }

    public function testBlockedPathIncrementsAttempts(): void
    {
        // actor 缺失 → blocked
        [$opId, $sid] = $this->setupPending(null, 'blocked');
        $this->pdo->exec("UPDATE auth_pending_op SET actor_user_id=NULL WHERE operation_id='{$opId}'");

        $this->recover();

        $this->assertSame(1, (int) $this->pendingRow($opId)['attempts']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE operation_id='{$opId}'")->fetchColumn());
        $this->assertSame('active', (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn());
        $this->assertSame('tripped', $this->state());
    }
}
