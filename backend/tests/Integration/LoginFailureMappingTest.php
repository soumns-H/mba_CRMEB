<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\LoginService;
use app\auth\Support\Errors;
use app\auth\Support\RateLimiter;
use app\support\ApiException;
use app\support\ErrorCode;

#[CoversNothing]
final class LoginFailureMappingTest extends BaseTestCase
{
    private function login(string $username, string $password): array
    {
        return app(LoginService::class)->login($username, $password, '127.0.0.1', 'phpunit', 'req-s2b');
    }

    private function userRow(int $id): array
    {
        return $this->pdo->query("SELECT * FROM sys_user WHERE id={$id}")->fetch(PDO::FETCH_ASSOC);
    }

    private function sessionCount(int $userId): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM auth_session WHERE user_id={$userId}")->fetchColumn();
    }

    public function testAuditFailureMapsTo503AndRollsBack(): void
    {
        $username = 'tu_s2b_audit_' . bin2hex(random_bytes(3));
        $password = 'Qa-Test-Pass-2026!';
        $user = $this->createUser($username, $password);
        $before = $this->userRow($user);
        $sessionsBefore = $this->sessionCount($user);
        $successBefore = $this->auditCount('login_success');
        $failureBefore = $this->auditCount('login_failure');

        $this->pdo->exec("CREATE TRIGGER trg_s2b_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            $this->login($username, $password);
            $this->fail('审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
            $this->assertSame(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, $e->getErrorCode());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_s2b_audit');
        }

        $this->assertSame($sessionsBefore, $this->sessionCount($user), '本次 Session 必须回滚');
        $this->assertSame($before['last_login_at'], $this->userRow($user)['last_login_at'], 'last_login_at 不得更新');
        $this->assertSame($successBefore, $this->auditCount('login_success'));
        $this->assertSame($failureBefore, $this->auditCount('login_failure'), '不得补写 login_failure');
    }

    public function testSessionCreateFailureMapsTo503(): void
    {
        $username = 'tu_s2b_session_' . bin2hex(random_bytes(3));
        $password = 'Qa-Test-Pass-2026!';
        $user = $this->createUser($username, $password);
        $before = $this->userRow($user);
        $sessionsBefore = $this->sessionCount($user);

        $this->pdo->exec("CREATE TRIGGER trg_s2b_session BEFORE INSERT ON auth_session FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            $this->login($username, $password);
            $this->fail('Session 创建失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
            $this->assertSame(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, $e->getErrorCode());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_s2b_session');
        }

        $this->assertSame($sessionsBefore, $this->sessionCount($user));
        $this->assertSame($before['last_login_at'], $this->userRow($user)['last_login_at']);
    }

    public function testWrongPasswordStill401WithLoginFailureAudit(): void
    {
        $username = 'tu_s2b_wrong_' . bin2hex(random_bytes(3));
        $this->createUser($username, 'Qa-Test-Pass-2026!');
        $before = $this->auditCount('login_failure');

        try {
            $this->login($username, 'Wrong-Password-1');
            $this->fail('错误密码必须 401');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
            $this->assertSame(Errors::INVALID_CREDENTIALS, $e->getErrorCode());
        }
        $this->assertSame($before + 1, $this->auditCount('login_failure'));
    }

    public function testLoginRateLimitStill429(): void
    {
        $username = 'tu_s2b_rate_' . bin2hex(random_bytes(3));
        $this->createUser($username, 'Qa-Test-Pass-2026!');
        try {
            for ($i = 0; $i < 5; $i++) {
                try {
                    $this->login($username, 'Wrong-Password-' . $i);
                    $this->fail('错误密码必须 401');
                } catch (ApiException $e) {
                    $this->assertSame(401, $e->getHttpStatus());
                }
            }
            $this->login($username, 'Wrong-Password-5');
            $this->fail('超过限流必须 429');
        } catch (ApiException $e) {
            $this->assertSame(429, $e->getHttpStatus());
            $this->assertSame(Errors::LOGIN_LOCKED, $e->getErrorCode());
        } finally {
            app(RateLimiter::class)->clear($username . '|127.0.0.1');
        }
    }

    public function testSuccessfulLoginStillWorksAndAudits(): void
    {
        $username = 'tu_s2b_ok_' . bin2hex(random_bytes(3));
        $password = 'Qa-Test-Pass-2026!';
        $user = $this->createUser($username, $password);
        $sessionsBefore = $this->sessionCount($user);
        $successBefore = $this->auditCount('login_success');
        $before = $this->userRow($user);

        $result = $this->login($username, $password);
        $this->assertArrayHasKey('tokens', $result);
        $this->assertArrayHasKey('refresh', $result);
        $this->assertArrayHasKey('csrf', $result);
        $this->assertNotSame('', $result['tokens']['access_token']);
        $this->assertSame($sessionsBefore + 1, $this->sessionCount($user));
        $this->assertSame($successBefore + 1, $this->auditCount('login_success'));
        $this->assertNotSame($before['last_login_at'], $this->userRow($user)['last_login_at']);
    }
}
