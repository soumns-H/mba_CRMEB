<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class AdminRevokeConcurrentRecoveryTest extends BaseTestCase
{
    private function state(): string
    {
        return (string) $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
    }

    public function testTwoWorkersRecoverSameOperation(): void
    {
        $actor = $this->createUser('tu_conc_actor', 'Qa-Test-Pass-2026!');
        $target = $this->createUser('tu_conc_target', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($target, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $opId = hash('sha256', 'op-conc-' . bin2hex(random_bytes(4)));

        $this->pdo->prepare('INSERT INTO auth_pending_op (operation_id,intent_type,request_id,session_id,user_id,actor_user_id,end_reason,event_type,created_at,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)')
            ->execute([$opId, 'admin_revoke', 'it-conc-001', $sid, $target, $actor, 'admin_revoked', 'session_revoked', gmdate('Y-m-d H:i:s')]);

        $this->pdo->exec("UPDATE auth_runtime_state SET state='tripped', tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");

        $backend = dirname(__DIR__, 2);
        $cmd = [PHP_BINARY, $backend . '/think', 'auth:audit-recover'];
        $barrier = sys_get_temp_dir() . '/ms_b3s_barrier_' . bin2hex(random_bytes(6));
        file_put_contents($barrier, '1');

        $spawn = function () use ($cmd): array {
            $pipes = [];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
            return [$proc, $pipes];
        };

        [$a, $pa] = $spawn();
        [$b, $pb] = $spawn();

        $codes = [];
        foreach ([[$a, $pa], [$b, $pb]] as [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $codes[] = proc_close($proc);
            fwrite(STDERR, "\n  worker output: " . trim($out) . "\n");
        }
        @unlink($barrier);

        $auditCount = (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked' AND operation_id='{$opId}'")->fetchColumn();
        $status = (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn();
        $endReason = (string) $this->pdo->query("SELECT end_reason FROM auth_session WHERE id='{$sid}'")->fetchColumn();
        $pending = (int) $this->pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE operation_id='{$opId}'")->fetchColumn();

        $this->assertSame(1, $auditCount, '同一 operation_id 只能有一条审计');
        $this->assertSame('revoked', $status);
        $this->assertSame('admin_revoked', $endReason);
        $this->assertSame(0, $pending, 'pending 必须被清理');
        $this->assertSame('healthy', $this->state(), '冷却已过，熔断应释放');

        fwrite(STDERR, '  worker exits=' . implode(',', $codes) . "\n");
    }
}
