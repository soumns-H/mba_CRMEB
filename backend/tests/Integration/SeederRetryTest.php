<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use think\facade\Db;

require_once dirname(__DIR__, 2) . '/database/seed_support.php';
require_once dirname(__DIR__, 2) . '/database/seeds/SysRoleSeeder.php';
require_once dirname(__DIR__, 2) . '/database/seeds/SysAdminUserSeeder.php';
require_once dirname(__DIR__, 2) . '/database/seeds/AuthRuntimeStateSeeder.php';
require_once dirname(__DIR__) . '/Support/SeederProbe.php';

#[CoversNothing]
final class SeederRetryTest extends BaseTestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 's2c_' . bin2hex(random_bytes(4));
        $this->pdo->exec("DELETE FROM sys_permission WHERE code LIKE 's2c_%'");
    }

    protected function tearDown(): void
    {
        $this->pdo->exec("DELETE FROM sys_permission WHERE code LIKE 's2c_%'");
        parent::tearDown();
    }

    private function permission(string $suffix): array
    {
        return [
            'code' => $this->prefix . '_' . $suffix,
            'name' => 'S2C ' . $suffix,
            'module' => 'test',
        ];
    }

    private function insertPermission(string $suffix): void
    {
        Db::name('sys_permission')->insert($this->permission($suffix));
    }

    private function exists(string $suffix): bool
    {
        return b1_exists('sys_permission', ['code' => $this->permission($suffix)['code']]);
    }

    public function testBatch1062RollsBackAndRetriesFromFirstStep(): void
    {
        $this->insertPermission('conflict');
        $firstRunSawLeftover = null;
        $attempt = 0;
        $output = [];
        $step1 = new SeederProbe(function () use (&$attempt, &$firstRunSawLeftover): array {
            $attempt++;
            if ($attempt === 1) {
                Db::name('sys_permission')->insert($this->permission('step1'));
            } else {
                $firstRunSawLeftover = b1_exists('sys_permission', ['code' => $this->permission('step1')['code']]);
                Db::name('sys_permission')->insert($this->permission('step1'));
            }
            return ['step1'];
        });
        $step2 = new SeederProbe(function () use (&$attempt): array {
            if ($attempt === 1) {
                Db::name('sys_permission')->insert($this->permission('conflict'));
            }
            return ['step2'];
        });
        $step3 = new SeederProbe(function (): array {
            Db::name('sys_permission')->insert($this->permission('step3'));
            return ['step3'];
        });

        SeederBatchRunner::runBatch([$step1, $step2, $step3], function (string $text) use (&$output): int {
            $output[] = $text;
            return strlen($text);
        });

        $this->assertSame(2, $attempt, '必须执行两次完整批次');
        $this->assertFalse($firstRunSawLeftover, '第一次 Step1 写入必须随整批回滚');
        $this->assertTrue($this->exists('step1'));
        $this->assertTrue($this->exists('step3'), '重试后 Step3 应成功写入');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_permission WHERE code='{$this->permission('step1')['code']}'")->fetchColumn());
        $joined = implode('', $output);
        $this->assertStringContainsString('step3', $joined);
        $this->assertStringNotContainsString('step1step2', $joined);
    }

    public function testSharedRetryBudget1062Then1213(): void
    {
        $attempt = 0;
        $probe = new SeederProbe(function () use (&$attempt): array {
            $attempt++;
            if ($attempt === 1) {
                $this->throwWrapped(1062);
            }
            $this->throwWrapped(1213);
            return [];
        });

        try {
            SeederBatchRunner::runBatch([$probe], fn (string $t): int => strlen($t));
            $this->fail('第二次 1213 必须抛出');
        } catch (Throwable $e) {
            $this->assertSame(1213, seederMysqlErrorCode($e));
        }
        $this->assertSame(2, $attempt, '1062 与 1213 共享一次额度，不得有第三次');
    }

    public function test1205IsNotRetried(): void
    {
        $attempt = 0;
        $probe = new SeederProbe(function () use (&$attempt): array {
            $attempt++;
            $this->throwWrapped(1205);
            return [];
        });
        try {
            SeederBatchRunner::runBatch([$probe], fn (string $t): int => strlen($t));
            $this->fail('1205 必须抛出');
        } catch (Throwable $e) {
            $this->assertSame(1205, seederMysqlErrorCode($e));
        }
        $this->assertSame(1, $attempt);
    }

    public function testOutputFailureDoesNotRollbackOrRetry(): void
    {
        $attempt = 0;
        $probe = new SeederProbe(function () use (&$attempt): array {
            $attempt++;
            $this->insertPermission('out');
            return ['created'];
        });
        try {
            SeederBatchRunner::runBatch([$probe], fn (string $t) => false);
            $this->fail('输出失败必须抛出');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('输出失败', $e->getMessage());
        }
        $this->assertSame(1, $attempt, '输出失败不得重试');
        $this->assertTrue($this->exists('out'), '输出失败不得回滚已提交数据');
    }

    public function testOutputPartialWriteFailsWithoutRollback(): void
    {
        $calls = 0;
        $probe = new SeederProbe(function (): array {
            $this->insertPermission('partial');
            return ['partial-output'];
        });
        try {
            SeederBatchRunner::runBatch([$probe], function (string $t) use (&$calls): int {
                $calls++;
                return $calls === 1 ? intdiv(strlen($t), 2) : 0;
            });
            $this->fail('部分写入必须判定失败');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('输出失败', $e->getMessage());
        }
        $this->assertTrue($this->exists('partial'));
    }

    public function testNativeExceptionWithoutGetDataReturnsNull(): void
    {
        $this->assertNull(seederMysqlErrorCode(new RuntimeException('plain')));
    }

    public function testRealThinkOrm1062Extraction(): void
    {
        $this->insertPermission('dup');
        try {
            $this->insertPermission('dup');
            $this->fail('重复插入必须失败');
        } catch (Throwable $e) {
            $this->assertSame(1062, seederMysqlErrorCode($e), '必须从 ThinkORM getData 取到 1062');
        }
    }

    public function testRealThinkOrm1205Extraction(): void
    {
        $row = $this->permission('lock');
        $this->insertPermission('lock');
        $id = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$row['code']}'")->fetchColumn();

        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM sys_permission WHERE id=? FOR UPDATE')->execute([$id]);
        Db::execute('SET SESSION innodb_lock_wait_timeout=1');
        try {
            Db::name('sys_permission')->where('id', $id)->update(['name' => 'blocked']);
            $this->fail('锁等待必须超时');
        } catch (Throwable $e) {
            $this->assertSame(1205, seederMysqlErrorCode($e), '必须从 ThinkORM getData 取到 1205');
        } finally {
            $this->pdo->rollBack();
            Db::execute('SET SESSION innodb_lock_wait_timeout=50');
        }
    }

    public function testRealThinkOrm1213DeadlockWorker(): void
    {
        $this->insertPermission('dead_a');
        $this->insertPermission('dead_b');
        $a = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$this->permission('dead_a')['code']}'")->fetchColumn();
        $b = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$this->permission('dead_b')['code']}'")->fetchColumn();

        $base = sys_get_temp_dir() . '/ms_s2c_dead_' . bin2hex(random_bytes(5));
        $readyA = $base . '_a.ready';
        $readyB = $base . '_b.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/deadlock_worker.php';
        $spawn = function (string $ready, int $own, int $other) use ($worker, $go): array {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, $worker, $ready, $go, (string) $own, (string) $other],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            return [$proc, $pipes];
        };

        $pa = $spawn($readyA, $a, $b);
        $pb = $spawn($readyB, $b, $a);
        try {
            $deadline = microtime(true) + 5;
            while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyA);
            $this->assertFileExists($readyB);
            file_put_contents($go, '1');

            $results = [];
            foreach ([$pa, $pb] as [$proc, $pipes]) {
                $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                $decoded = json_decode($out, true);
                $results[] = is_array($decoded) ? $decoded : ['raw' => $out];
            }

            $codes = array_column($results, 'code');
            $this->assertContains(1213, $codes, '至少一个 Worker 必须识别真实 ThinkORM 死锁 1213：' . json_encode($results));
        } finally {
            foreach ([$pa, $pb] as [$proc, $pipes]) {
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

    public function testGeneratedAdminPasswordMeetsPolicyShape(): void
    {
        $password = b1_generate_admin_password();
        $this->assertGreaterThanOrEqual(16, strlen($password));
        $this->assertMatchesRegularExpression('/[A-Z]/', $password);
        $this->assertMatchesRegularExpression('/[a-z]/', $password);
        $this->assertMatchesRegularExpression('/[0-9]/', $password);
        $this->assertMatchesRegularExpression('/[^A-Za-z0-9]/', $password);
    }

    public function testTerminalDetectorIsInjectable(): void
    {
        SeederBatchRunner::setTerminalDetector(fn (): bool => true);
        $this->assertTrue(SeederBatchRunner::stdoutIsInteractive());
        SeederBatchRunner::setTerminalDetector(fn (): bool => false);
        $this->assertFalse(SeederBatchRunner::stdoutIsInteractive());
        SeederBatchRunner::setTerminalDetector(null);
    }

    private function resetAdmin(): void
    {
        $id = (int) ($this->pdo->query("SELECT id FROM sys_user WHERE username='admin'")->fetchColumn() ?: 0);
        if ($id > 0) {
            $this->pdo->exec("DELETE FROM sys_user_role WHERE user_id={$id}");
            $this->pdo->exec("DELETE FROM auth_session WHERE user_id={$id}");
            $this->pdo->exec("DELETE FROM sys_user WHERE id={$id}");
        }
    }

    private function ensureSuperRole(): void
    {
        $id = (int) ($this->pdo->query("SELECT id FROM sys_role WHERE code='super_admin'")->fetchColumn() ?: 0);
        if ($id === 0) {
            $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status,sort,remark) VALUES ('super_admin','超级管理员',0,1,1,'test')");
        }
    }

    public function testAdminEnvPasswordIsNeverPrinted(): void
    {
        $this->resetAdmin();
        $this->ensureSuperRole();
        \think\facade\Env::set('SEED_ADMIN_PASSWORD', 'Env-Secret-2026!');
        $output = [];
        try {
            SeederBatchRunner::runSingle(new SysAdminUserSeeder(), function (string $t) use (&$output): int {
                $output[] = $t;
                return strlen($t);
            });
        } finally {
            \think\facade\Env::set('SEED_ADMIN_PASSWORD', '');
        }
        $joined = implode('', $output);
        $this->assertStringNotContainsString('Env-Secret-2026!', $joined);
        $this->assertStringContainsString('SEED_ADMIN_PASSWORD', $joined);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE username='admin'")->fetchColumn());
        $this->resetAdmin();
    }

    public function testAdminRandomNonInteractiveAbortsBeforeCreate(): void
    {
        $this->resetAdmin();
        $this->ensureSuperRole();
        \think\facade\Env::set('SEED_ADMIN_PASSWORD', '');
        SeederBatchRunner::setTerminalDetector(fn (): bool => false);
        try {
            SeederBatchRunner::runSingle(new SysAdminUserSeeder(), fn (string $t): int => strlen($t));
            $this->fail('非交互终端必须中止');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('无法安全展示随机密码', $e->getMessage());
        } finally {
            SeederBatchRunner::setTerminalDetector(null);
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE username='admin'")->fetchColumn());
    }

    public function testAdminRandomPasswordPrintedOnceAfterCommit(): void
    {
        $this->resetAdmin();
        $this->ensureSuperRole();
        \think\facade\Env::set('SEED_ADMIN_PASSWORD', '');
        SeederBatchRunner::setTerminalDetector(fn (): bool => true);
        $output = [];
        try {
            SeederBatchRunner::runSingle(new SysAdminUserSeeder(), function (string $t) use (&$output): int {
                $output[] = $t;
                return strlen($t);
            });
        } finally {
            SeederBatchRunner::setTerminalDetector(null);
        }
        $joined = implode('', $output);
        $this->assertSame(1, preg_match('/initial password: (\S+)/', $joined, $m));
        $password = $m[1];
        $this->assertGreaterThanOrEqual(16, strlen($password));
        $hash = (string) $this->pdo->query("SELECT password_hash FROM sys_user WHERE username='admin'")->fetchColumn();
        $this->assertTrue(password_verify($password, $hash));
        $this->resetAdmin();
    }

    public function testAdminOutputFailureDoesNotRollback(): void
    {
        $this->resetAdmin();
        $this->ensureSuperRole();
        \think\facade\Env::set('SEED_ADMIN_PASSWORD', 'Env-Output-Fail-2026!');
        try {
            SeederBatchRunner::runSingle(new SysAdminUserSeeder(), fn (string $t) => false);
            $this->fail('输出失败必须抛出');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('配置来源', $e->getMessage());
            $this->assertStringNotContainsString('Env-Output-Fail-2026!', $e->getMessage());
        } finally {
            \think\facade\Env::set('SEED_ADMIN_PASSWORD', '');
        }
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE username='admin'")->fetchColumn(), '输出失败不得回滚');
        $this->resetAdmin();
    }

    public function testConcurrentAdminBetweenAttemptsInvalidatesCandidate(): void
    {
        $this->resetAdmin();
        $this->ensureSuperRole();
        \think\facade\Env::set('SEED_ADMIN_PASSWORD', '');
        SeederBatchRunner::setTerminalDetector(fn (): bool => true);

        $retried = false;
        $concurrent = new SeederProbe(function () use (&$retried): array {
            if ($retried) {
                $roleId = (int) $this->pdo->query("SELECT id FROM sys_role WHERE code='super_admin'")->fetchColumn();
                $worker = dirname(__DIR__) . '/Support/admin_worker.php';
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $worker, (string) $roleId],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    dirname(__DIR__, 2)
                );
                $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                if (!str_contains($out, 'created')) {
                    throw new RuntimeException('并发 admin Worker 未创建成功：' . $out);
                }
            }
            return [];
        });
        $conflict = new SeederProbe(function () use (&$retried): array {
            if (!$retried) {
                $retried = true;
                $this->throwWrapped(1062);
            }
            return [];
        });

        $output = [];
        try {
            SeederBatchRunner::runBatch([$concurrent, new SysAdminUserSeeder(), $conflict], function (string $t) use (&$output): int {
                $output[] = $t;
                return strlen($t);
            });
        } finally {
            SeederBatchRunner::setTerminalDetector(null);
        }

        $joined = implode('', $output);
        $this->assertStringNotContainsString('initial password:', $joined, '第一次候选密码必须作废');
        $this->assertStringContainsString('already exists', $joined);
        $this->resetAdmin();
    }

    private function transactionDepth(): int
    {
        $conn = Db::connect();
        $ref = new ReflectionProperty($conn, 'transTimes');
        $ref->setAccessible(true);
        return (int) $ref->getValue($conn);
    }

    public function testRunnerIsRealDeadlockVictimAndRetriesWholeBatch(): void
    {
        $this->insertPermission('dead_owner');
        $workerIds = [];
        for ($i = 1; $i <= 5; $i++) {
            $this->insertPermission('dead_worker' . $i);
            $workerIds[] = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$this->permission('dead_worker' . $i)['code']}'")->fetchColumn();
        }
        $owner = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$this->permission('dead_owner')['code']}'")->fetchColumn();
        $w1 = $workerIds[0];

        $base = sys_get_temp_dir() . '/ms_s2c_runnerdead_' . bin2hex(random_bytes(5));
        $ready = $base . '.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/deadlock_runner_worker.php';
        $attempt = 0;
        $firstLeftover = null;

        $probe = new SeederProbe(function () use (&$attempt, &$firstLeftover, $owner, $w1, $workerIds, $worker, $ready, $go): array {
            $attempt++;
            if ($attempt === 1) {
                $this->insertPermission('first_attempt');
                $pipes = [];
                $proc = proc_open(
                    [PHP_BINARY, $worker, $ready, $go, (string) $owner, implode(',', $workerIds)],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    dirname(__DIR__, 2)
                );
                try {
                    $deadline = microtime(true) + 5;
                    while (!is_file($ready) && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if (!is_file($ready)) {
                        throw new RuntimeException('死锁 Worker 未就绪');
                    }
                    Db::name('sys_permission')->where('id', $owner)->lock(true)->find();
                    file_put_contents($go, '1');
                    usleep(150000);
                    // Runner 持有 A；Worker 持有 B/C 并请求 A；Runner 请求 B → 死锁
                    Db::name('sys_permission')->where('id', $w1)->lock(true)->find();
                    throw new RuntimeException('未能让 Runner 成为死锁受害者');
                } finally {
                    if (is_resource($proc)) {
                        @proc_terminate($proc, 9);
                        @proc_close($proc);
                    }
                    @unlink($ready);
                    @unlink($go);
                }
            }
            $firstLeftover = b1_exists('sys_permission', ['code' => $this->permission('first_attempt')['code']]);
            $this->insertPermission('second_attempt');
            return ['retry-ok'];
        });

        $output = [];
        SeederBatchRunner::runBatch([$probe], function (string $t) use (&$output): int {
            $output[] = $t;
            return strlen($t);
        });

        $this->assertSame(2, $attempt);
        $this->assertFalse($firstLeftover, '第一次尝试写入必须回滚');
        $this->assertTrue($this->exists('second_attempt'));
        $this->assertSame(0, $this->transactionDepth(), '重试提交后 transTimes 必须为 0');
        $this->assertFalse(Db::connect()->getPdo()->inTransaction());
        $this->assertStringContainsString('retry-ok', implode('', $output));
    }

    public function testRunnerReal1205RollsBackAndDoesNotRetry(): void
    {
        $this->insertPermission('lock_real');
        $id = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$this->permission('lock_real')['code']}'")->fetchColumn();
        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM sys_permission WHERE id=? FOR UPDATE')->execute([$id]);

        try {
            Db::execute('SET SESSION innodb_lock_wait_timeout=1');
            $attempt = 0;
            $probe = new SeederProbe(function () use (&$attempt, $id): array {
                $attempt++;
                $this->insertPermission('before_1205');
                Db::name('sys_permission')->where('id', $id)->update(['name' => 'blocked']);
                return [];
            });

            try {
                SeederBatchRunner::runBatch([$probe], fn (string $t): int => strlen($t));
                $this->fail('真实 1205 必须抛出');
            } catch (Throwable $e) {
                $this->assertSame(1205, seederMysqlErrorCode($e), '必须抛回真实 ThinkORM 1205');
            }
            $this->assertSame(1, $attempt, '1205 不得重试');
            $this->assertFalse($this->exists('before_1205'), '批次前序写入必须回滚');
            $this->assertSame(0, $this->transactionDepth());
            $this->assertFalse(Db::connect()->getPdo()->inTransaction());
        } finally {
            $this->pdo->rollBack();
            Db::execute('SET SESSION innodb_lock_wait_timeout=50');
        }
    }

    public function testPlainOutputFailureUsesNeutralMessage(): void
    {
        $probe = new SeederProbe(function (): array {
            $this->insertPermission('plain_out');
            return ['x'];
        });
        try {
            SeederBatchRunner::runBatch([$probe], fn (string $t) => false);
            $this->fail('输出失败必须抛出');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('普通输出失败', $e->getMessage());
            $this->assertStringNotContainsString('环境变量', $e->getMessage());
        }
        $this->assertTrue($this->exists('plain_out'));
    }

    private function throwWrapped(int $code): void
    {
        $pdo = new PDOException('test');
        $pdo->errorInfo = ['HY000', $code, 'test'];
        throw new think\db\exception\PDOException($pdo, [], 'SQL');
    }
}
