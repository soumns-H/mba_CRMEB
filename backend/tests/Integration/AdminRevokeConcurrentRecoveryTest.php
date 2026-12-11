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

        $base = sys_get_temp_dir() . '/ms_b3s_conc_' . bin2hex(random_bytes(6));
        $readyA = $base . '_a.ready';
        $readyB = $base . '_b.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/recover_worker.php';

        $spawn = function (string $ready) use ($worker, $go): array {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, $worker, $ready, $go],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            return [$proc, $pipes];
        };

        $procs = [];
        try {
            [$a, $pa] = $spawn($readyA);
            [$b, $pb] = $spawn($readyB);
            $procs = [[$a, $pa], [$b, $pb]];

            // 等待两个 Worker 就绪（≤5s）
            $deadline = microtime(true) + 5.0;
            while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyA, 'Worker A 未就绪');
            $this->assertFileExists($readyB, 'Worker B 未就绪');

            // 放行
            file_put_contents($go, '1');

            $outputs = [];
            $codes = [];
            foreach ($procs as [$proc, $pipes]) {
                $outputs[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $codes[] = proc_close($proc);
            }

            $this->assertSame([0, 0], $codes, "两个 Worker 均应成功退出；输出：\n" . implode("\n---\n", $outputs));

            $auditCount = (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked' AND operation_id='{$opId}'")->fetchColumn();
            $this->assertSame(1, $auditCount, '同一 operation_id 只能有一条审计');
            $this->assertSame('revoked', (string) $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn());
            $this->assertSame('admin_revoked', (string) $this->pdo->query("SELECT end_reason FROM auth_session WHERE id='{$sid}'")->fetchColumn());
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_pending_op WHERE operation_id='{$opId}'")->fetchColumn());
            $this->assertSame('healthy', $this->state());

            fwrite(STDERR, "\n  concurrent exits=" . implode(',', $codes)
                . " audit={$auditCount} pending=0 state=healthy\n");
        } finally {
            foreach ($procs as [$proc, $pipes]) {
                if (is_resource($proc)) {
                    @proc_terminate($proc, 9);
                    @proc_close($proc);
                }
            }
            @unlink($readyA);
            @unlink($readyB);
            @unlink($go);
        }
    }
}
