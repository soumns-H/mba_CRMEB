<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Repository\AuditRepository;
use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Service\AuditWriter;
use app\auth\Service\Breaker;
use app\auth\Service\LoginService;
use app\auth\Service\RefreshService;
use app\auth\Service\SessionService;
use app\auth\Support\AuditContext;
use app\auth\Support\Clock;
use app\auth\Support\Errors;
use app\auth\Support\JwtIssuer;
use app\auth\Support\RefreshToken;
use app\support\ApiException;

#[CoversNothing]
final class SessionTimeoutTest extends BaseTestCase
{
    private const IDLE_TTL = 10800;
    private const REFRESH_TTL = 3600;

    private function clock(int $now): Clock
    {
        return new class($now) extends Clock {
            public function __construct(private int $fixed)
            {
            }

            public function now(): int
            {
                return $this->fixed;
            }
        };
    }

    private function service(Clock $clock): SessionService
    {
        app()->instance(AuditContext::class, new AuditContext('req-timeout-1', '127.0.0.1', 'phpunit'));
        return new SessionService(
            app(SessionRepository::class),
            app(UserRepository::class),
            app(AuditWriter::class),
            $clock
        );
    }

    private function sessionRow(string $sid): array
    {
        return $this->pdo->query("SELECT * FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
    }

    private function timeoutAuditCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_timeout'")->fetchColumn();
    }

    private function lastTimeoutMeta(): array
    {
        $meta = (string) $this->pdo->query("SELECT meta FROM auth_audit_log WHERE event_type='session_timeout' ORDER BY id DESC LIMIT 1")->fetchColumn();
        return json_decode($meta, true) ?: [];
    }

    public function testIdleBoundaryAndNoTouch(): void
    {
        $user = $this->createUser('tu_to_valid_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $now = time();
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL + 1),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $now + 3600),
        ]);
        $before = $this->sessionRow($sid)['last_seen_at'];

        $ctx = $this->service($this->clock($now))->validate($sid, $user);
        $this->assertSame($sid, $ctx->sid);
        $this->assertSame($before, $this->sessionRow($sid)['last_seen_at'], '普通认证请求不得更新 last_seen_at');
        $this->assertSame(0, $this->timeoutAuditCount());
    }

    public function testIdleExactlyThreeHoursExpiresWithAudit(): void
    {
        $user = $this->createUser('tu_to_idle_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $now = time();
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $now + 3600),
        ]);

        try {
            $this->service($this->clock($now))->validate($sid, $user);
            $this->fail('空闲 3 小时整必须过期');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
        }

        $row = $this->sessionRow($sid);
        $this->assertSame('expired', $row['status']);
        $this->assertSame('idle_timeout', $row['end_reason']);
        $this->assertSame(1, $this->timeoutAuditCount());
        $this->assertSame(['reason' => 'idle_timeout'], $this->lastTimeoutMeta());
    }

    public function testAbsoluteTimeoutWinsWhenBothApply(): void
    {
        $user = $this->createUser('tu_to_abs_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $now = time();
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $now),
        ]);
        try {
            $this->service($this->clock($now))->validate($sid, $user);
            $this->fail('绝对到期必须过期');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
        }
        $this->assertSame('absolute_timeout', $this->sessionRow($sid)['end_reason']);
        $this->assertSame(['reason' => 'absolute_timeout'], $this->lastTimeoutMeta());
    }

    public function testTerminatedSessionReasonNotOverwritten(): void
    {
        $user = $this->createUser('tu_to_rev_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'status' => 'revoked',
            'end_reason' => 'logout',
            'ended_at' => gmdate('Y-m-d H:i:s'),
        ]);
        try {
            $this->service($this->clock(time()))->validate($sid, $user);
            $this->fail('已终止会话必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
        }
        $row = $this->sessionRow($sid);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame('logout', $row['end_reason']);
        $this->assertSame(0, $this->timeoutAuditCount());
    }

    public function testAuditFailureRollsBackExpire(): void
    {
        $user = $this->createUser('tu_to_audit_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $now = time();
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL),
        ]);
        $this->pdo->exec("CREATE TRIGGER trg_s2a_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            $this->service($this->clock($now))->validate($sid, $user);
            $this->fail('审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_s2a_audit');
        }
        $row = $this->sessionRow($sid);
        $this->assertSame('active', $row['status']);
        $this->assertNull($row['end_reason']);
    }

    private function refreshService(Clock $clock): RefreshService
    {
        return new RefreshService(
            app(SessionRepository::class),
            app(UserRepository::class),
            app(JwtIssuer::class),
            app(Breaker::class),
            app(PendingOpRepository::class),
            app(AuditWriter::class),
            $clock
        );
    }

    public function testRefreshWindowRestartsOnRotationAndClosesBeforeSessionTimeout(): void
    {
        $user = $this->createUser('tu_to_window', 'Qa-Test-Pass-2026!');
        $now = time();
        $token = RefreshToken::generate();
        $sid = $this->createSession($user, $token, [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::REFRESH_TTL + 1),
        ]);
        $result = $this->refreshService($this->clock($now))->refresh($token, '127.0.0.1', 'phpunit', 'req-renew');
        $this->assertSame(gmdate('Y-m-d H:i:s', $now), $this->sessionRow($sid)['last_seen_at']);

        $rotatedAt = $now + self::REFRESH_TTL - 1;
        $next = $this->refreshService($this->clock($rotatedAt))->refresh($result['refresh'], '127.0.0.1', 'phpunit', 'req-renew-again');
        $before = $this->sessionRow($sid);
        try {
            $this->refreshService($this->clock($rotatedAt + self::REFRESH_TTL))
                ->refresh($next['refresh'], '127.0.0.1', 'phpunit', 'req-renew-expired');
            $this->fail('连续 1 小时未刷新必须重新登录');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
            $this->assertSame(Errors::TOKEN_EXPIRED, $e->getErrorCode());
        }
        $this->assertSame($before, $this->sessionRow($sid));
        $this->assertSame(0, $this->timeoutAuditCount());
        app(Breaker::class)->assertHealthy();
    }

    public function testRefreshIdleTimeoutExpiresWithAudit(): void
    {
        $user = $this->createUser('tu_to_ref_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $token = RefreshToken::generate();
        $now = time();
        $sid = $this->createSession($user, $token, [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $now + 3600),
        ]);
        try {
            $this->refreshService($this->clock($now))->refresh($token, '127.0.0.1', 'phpunit', 'req-ref-timeout');
            $this->fail('Refresh 空闲超时必须 401');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
        }
        $row = $this->sessionRow($sid);
        $this->assertSame('expired', $row['status']);
        $this->assertSame('idle_timeout', $row['end_reason']);
        $this->assertSame(['reason' => 'idle_timeout'], $this->lastTimeoutMeta());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn());
    }

    public function testRefreshAuditFailureRollsBackExpire(): void
    {
        $user = $this->createUser('tu_to_refaudit_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $token = RefreshToken::generate();
        $now = time();
        $sid = $this->createSession($user, $token, [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL),
        ]);
        $this->pdo->exec("CREATE TRIGGER trg_s2a_refaudit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            $this->refreshService($this->clock($now))->refresh($token, '127.0.0.1', 'phpunit', 'req-ref-audit');
            $this->fail('Refresh 超时审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_s2a_refaudit');
        }
        $row = $this->sessionRow($sid);
        $this->assertSame('active', $row['status']);
        $this->assertNull($row['end_reason']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn());
    }

    public function testConcurrentRefreshKeepsSessionAlive(): void
    {
        $user = $this->createUser('tu_to_conc_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', time() - self::IDLE_TTL),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $base = sys_get_temp_dir() . '/ms_s2a_' . bin2hex(random_bytes(5));
        $ready = $base . '.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/session_validate_worker.php';

        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM auth_session WHERE id=? FOR UPDATE')->execute([$sid]);
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, $worker, $ready, $go, $sid, (string) $user],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready);
            file_put_contents($go, '1');

            $waitDeadline = microtime(true) + 5;
            $seen = false;
            while (microtime(true) < $waitDeadline) {
                $n = (int) $this->pdo->query(
                    "SELECT COUNT(*) FROM information_schema.processlist WHERE id <> CONNECTION_ID() AND info LIKE '%auth_session%' AND info LIKE '%FOR UPDATE%'"
                )->fetchColumn();
                if ($n > 0) {
                    $seen = true;
                    break;
                }
                usleep(50000);
            }
            $this->assertTrue($seen, 'Worker 未进入 Session 行锁等待');

            $this->pdo->prepare('UPDATE auth_session SET last_seen_at=? WHERE id=?')
                ->execute([gmdate('Y-m-d H:i:s'), $sid]);
            $this->pdo->commit();

            $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $decoded = json_decode($out, true);
            $this->assertTrue((bool) ($decoded['ok'] ?? false), '并发续期后不应误终止：' . $out);
            $this->assertSame('active', $this->sessionRow($sid)['status']);
            $this->assertSame(0, $this->timeoutAuditCount());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (is_resource($proc)) {
                @proc_terminate($proc, 9);
                @proc_close($proc);
            }
            @unlink($ready);
            @unlink($go);
        }
    }

    public function testRefreshAbsoluteTimeoutUsesAbsoluteReason(): void
    {
        $user = $this->createUser('tu_to_refabs_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $token = RefreshToken::generate();
        $now = time();
        $sid = $this->createSession($user, $token, [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - 60),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $now),
        ]);
        try {
            $this->refreshService($this->clock($now))->refresh($token, '127.0.0.1', 'phpunit', 'req-ref-abs');
            $this->fail('Refresh 绝对超时必须 401');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
        }
        $this->assertSame('absolute_timeout', $this->sessionRow($sid)['end_reason']);
        $this->assertSame(['reason' => 'absolute_timeout'], $this->lastTimeoutMeta());
    }

    public function testLoginAuditFailureRollsBackExpiredSessions(): void
    {
        $username = 'tu_to_loginaudit_' . bin2hex(random_bytes(3));
        $password = 'Qa-Test-Pass-2026!';
        $user = $this->createUser($username, $password);
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', time() - self::IDLE_TTL),
        ]);
        $before = (int) $this->pdo->query("SELECT COUNT(*) FROM auth_session WHERE user_id={$user}")->fetchColumn();
        $this->pdo->exec("CREATE TRIGGER trg_s2a_loginaudit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            app(LoginService::class)->login($username, $password, '127.0.0.1', 'phpunit', 'req-login-audit');
            $this->fail('登录审计失败必须抛出异常并回滚');
        } catch (ApiException $e) {
            // S2-b：登录成功事务依赖失败统一 503
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_s2a_loginaudit');
        }
        $this->assertSame('active', $this->sessionRow($sid)['status'], '登录失败时过期终止必须回滚');
        $after = (int) $this->pdo->query("SELECT COUNT(*) FROM auth_session WHERE user_id={$user}")->fetchColumn();
        $this->assertSame($before, $after, '登录失败不得创建新会话');
    }

    private function waitForUserLockWait(): bool
    {
        $deadline = microtime(true) + 5;
        do {
            $n = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM information_schema.processlist WHERE id <> CONNECTION_ID() AND info LIKE '%sys_user%' AND info LIKE '%FOR UPDATE%'"
            )->fetchColumn();
            if ($n > 0) {
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        return false;
    }

    private function clockFile(int $ts): string
    {
        $file = sys_get_temp_dir() . '/ms_clock_' . bin2hex(random_bytes(5));
        file_put_contents($file, (string) $ts);
        return $file;
    }

    private function runLocktimeWorker(string $action, string $clockFile, array $args, int $userToLock): array
    {
        $base = sys_get_temp_dir() . '/ms_lock_' . bin2hex(random_bytes(5));
        $ready = $base . '.ready';
        $go = $base . '.go';
        $worker = dirname(__DIR__) . '/Support/session_locktime_worker.php';

        $this->pdo->beginTransaction();
        $this->pdo->prepare('SELECT id FROM sys_user WHERE id=? FOR UPDATE')->execute([$userToLock]);
        $pipes = [];
        $proc = proc_open(
            array_merge([PHP_BINARY, $worker, $ready, $go, $action, $clockFile], array_map('strval', $args)),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready);
            file_put_contents($go, '1');
            $this->assertTrue($this->waitForUserLockWait(), 'Worker 未进入 sys_user 行锁等待');
            return [$proc, $pipes, $ready, $go];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            @proc_terminate($proc, 9);
            @proc_close($proc);
            @unlink($ready);
            @unlink($go);
            throw $e;
        }
    }

    private function finishLocktimeWorker(array $handle): array
    {
        [$proc, $pipes, $ready, $go] = $handle;
        $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($ready);
        @unlink($go);
        $decoded = json_decode($out, true);
        return is_array($decoded) ? $decoded : ['ok' => false, 'status' => 'invalid', 'raw' => $out];
    }

    public function testRefreshUsesClockAfterLocks(): void
    {
        $t0 = time();
        $user = $this->createUser('tu_to_lockref_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
        $token = RefreshToken::generate();
        $sid = $this->createSession($user, $token, [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $t0),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $t0 + self::IDLE_TTL + 1),
        ]);
        $clockFile = $this->clockFile($t0);
        $hashBefore = $this->sessionRow($sid)['current_token_hash'];

        $handle = $this->runLocktimeWorker('refresh', $clockFile, [$token, $user], $user);
        try {
            file_put_contents($clockFile, (string) ($t0 + self::IDLE_TTL));
            $this->pdo->commit();
            $result = $this->finishLocktimeWorker($handle);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            @unlink($clockFile);
        }

        $this->assertFalse((bool) ($result['ok'] ?? true), '锁内时间已超时，Refresh 必须失败：' . json_encode($result));
        $row = $this->sessionRow($sid);
        $this->assertSame('expired', $row['status']);
        $this->assertSame('idle_timeout', $row['end_reason']);
        $this->assertSame($hashBefore, $row['current_token_hash'], '不得签发新 Refresh');
        $this->assertSame(['reason' => 'idle_timeout'], $this->lastTimeoutMeta());
    }

    public function testLoginUsesClockAfterLocks(): void
    {
        $t0 = time();
        $username = 'tu_to_locklogin_' . bin2hex(random_bytes(3));
        $password = 'Qa-Test-Pass-2026!';
        $user = $this->createUser($username, $password);
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $t0),
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', $t0 + self::IDLE_TTL + 1),
        ]);
        $clockFile = $this->clockFile($t0);

        $handle = $this->runLocktimeWorker('login', $clockFile, [$username, $password], $user);
        try {
            file_put_contents($clockFile, (string) ($t0 + self::IDLE_TTL));
            $this->pdo->commit();
            $result = $this->finishLocktimeWorker($handle);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            @unlink($clockFile);
        }

        $this->assertTrue((bool) ($result['ok'] ?? false), '登录应成功：' . json_encode($result));
        $row = $this->sessionRow($sid);
        $this->assertSame('expired', $row['status']);
        $this->assertSame('idle_timeout', $row['end_reason']);

        $new = $this->pdo->query("SELECT * FROM auth_session WHERE user_id={$user} AND status='active' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($new);
        $this->assertSame(gmdate('Y-m-d H:i:s', $t0 + self::IDLE_TTL), $new['created_at'], '新会话必须使用锁内时间');
        $this->assertSame(gmdate('Y-m-d H:i:s', $t0 + self::IDLE_TTL + 28800), $new['absolute_expires_at']);
    }

    public function testLoginExpiresTimedOutSessionsWithAudit(): void
    {
        $username = 'tu_to_login_' . bin2hex(random_bytes(3));
        $password = 'Qa-Test-Pass-2026!';
        $user = $this->createUser($username, $password);
        $now = time();
        $sid = $this->createSession($user, RefreshToken::generate(), [
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now - self::IDLE_TTL),
        ]);

        $result = app(LoginService::class)->login($username, $password, '127.0.0.1', 'phpunit', 'req-login-timeout');
        $this->assertArrayHasKey('tokens', $result);
        $row = $this->sessionRow($sid);
        $this->assertSame('expired', $row['status']);
        $this->assertSame('idle_timeout', $row['end_reason']);
        $this->assertGreaterThanOrEqual(1, $this->timeoutAuditCount());
    }
}
