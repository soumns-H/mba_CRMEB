<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class ConcurrentRefreshTest extends BaseTestCase
{
    private function startWorker(string $token, string $barrier, string $id): array
    {
        $cmd = [PHP_BINARY, dirname(__DIR__) . '/Support/refresh_worker.php', json_encode([
            'token' => $token, 'barrier' => $barrier, 'worker_id' => $id,
        ])];

        $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $desc, $pipes, dirname(__DIR__, 2));
        $this->assertIsResource($proc, 'proc_open 启动失败');

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    private function finishWorker(array $w, int $timeoutSec = 20): array
    {
        $stdout = stream_get_contents($w['pipes'][1]);
        $stderr = stream_get_contents($w['pipes'][2]);
        fclose($w['pipes'][1]);
        fclose($w['pipes'][2]);
        $code = proc_close($w['proc']);

        $json = json_decode(trim((string) $stdout), true);
        $this->assertIsArray($json, 'Worker 输出非 JSON: ' . substr((string) $stdout, 0, 200) . ' stderr=' . substr((string) $stderr, 0, 200));
        $json['exit'] = $code;
        return $json;
    }

    public function testTwoIndependentWorkersRaceOnSameToken(): void
    {
        $user = $this->createUser('tu_r2e', 'Qa-Test-Pass-2026!');
        $token = str_repeat('x', 43);
        $sid = $this->createSession($user, $token);

        $barrier = sys_get_temp_dir() . '/ms_r2e_' . bin2hex(random_bytes(6)) . '.go';

        $a = $this->startWorker($token, $barrier, 'a');
        $b = $this->startWorker($token, $barrier, 'b');
        usleep(400000);
        touch($barrier);

        $ra = $this->finishWorker($a);
        $rb = $this->finishWorker($b);
        @unlink($barrier);

        // 两个独立进程
        $this->assertNotSame($ra['pid'], $rb['pid'], '必须是两个独立进程');

        // 至少一个成功
        $this->assertTrue($ra['ok'] || $rb['ok'], '至少一个 Worker 应成功');

        // 每个成功者都给出了指纹
        foreach ([$ra, $rb] as $r) {
            if ($r['ok']) {
                $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $r['issued_refresh_hash8']);
            }
        }

        // 数据库最终 current 必须等于某个成功者签发的指纹（无丢失更新）
        $current = (string) $this->pdo->query("SELECT current_token_hash FROM auth_session WHERE id='{$sid}'")->fetchColumn();
        $issued = [];
        foreach ([$ra, $rb] as $r) {
            if ($r['ok']) {
                $issued[] = $r['issued_refresh_hash8'];
            }
        }
        $this->assertContains(substr($current, 0, 8), $issued, '最终 current 必须对应某次成功轮换');

        // 不产生错误 replay 审计
        $this->assertSame(0, $this->auditCount('refresh_replay'));

        // 会话仍 active
        $this->assertSame('active', $this->pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetchColumn());

        fwrite(STDERR, sprintf(
            "\n  [worker-a] pid=%d ok=%s branch=%s exit=%d\n  [worker-b] pid=%d ok=%s branch=%s exit=%d\n  current=%s issued=%s\n",
            $ra['pid'], var_export($ra['ok'], true), $ra['branch'] ?? '-', $ra['exit'],
            $rb['pid'], var_export($rb['ok'], true), $rb['branch'] ?? '-', $rb['exit'],
            substr($current, 0, 8), implode(',', $issued)
        ));
    }
}
