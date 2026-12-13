<?php

namespace app\auth\Service;

use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\Clock;
use app\auth\Support\CookieJar;
use app\auth\Support\Csrf;
use app\auth\Support\Errors;
use app\auth\Support\JwtIssuer;
use app\auth\Support\Random;
use app\auth\Support\RateLimiter;
use app\auth\Support\RefreshToken;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/** 登录：限流 → 验密 → 锁内复核 → 会话上限 → 建会话 → 签发 → 审计。 */
final class LoginService
{
    public function __construct(
        private UserRepository $users,
        private SessionRepository $sessions,
        private JwtIssuer $issuer,
        private RateLimiter $limiter,
        private AuditWriter $audit,
        private Clock $clock,
        private CookieJar $cookies,
        private Csrf $csrf
    ) {
    }

    public function login(string $username, string $password, string $ip, string $ua, string $requestId): array
    {
        $username = strtolower(trim($username));
        if (!$this->limiter->attempt($username . '|' . $ip)) {
            throw new ApiException(Errors::LOGIN_LOCKED, '登录尝试过多，请稍后再试', 429);
        }

        $user = $this->users->findByUsername($username);
        $hash = $user['password_hash'] ?? self::dummyHash();
        $ok = $user !== null && password_verify($password, (string) $hash) && (int) $user['status'] === 1;

        if (!$ok) {
            $this->audit->writeDetached([
                'event_type'    => 'login_failure',
                'actor_user_id' => null,
                'target_type'   => 'user',
                'target_id'     => $username,
                'result'        => 'failure',
                'request_id'    => $requestId,
                'ip'            => $ip,
                'user_agent'    => substr($ua, 0, 255),
                'meta'          => json_encode(['reason' => 'bad_credentials'], JSON_UNESCAPED_UNICODE),
            ]);
            throw new ApiException(Errors::INVALID_CREDENTIALS, '用户名或密码错误', 401);
        }

        try {
            Db::startTrans();
            $locked = $this->users->lockById((int) $user['id']);
            if ($locked === null || (int) $locked['status'] !== 1
                || !password_verify($password, (string) $locked['password_hash'])) {
                throw new ApiException(Errors::INVALID_CREDENTIALS, '用户名或密码错误', 401);
            }

            // T04 §1.3：取得用户锁与 Session 锁后再取当前时间
            $sessions = $this->sessions->lockActiveForUser((int) $locked['id']);
            $now = $this->clock->now();
            $utc = gmdate('Y-m-d H:i:s', $now);
            $idle = (int) config('auth.idle_ttl');
            $cutoff = gmdate('Y-m-d H:i:s', $now - $idle);

            foreach ($sessions as $session) {
                $absolute = strtotime((string) $session['absolute_expires_at'] . ' UTC');
                $lastSeen = strtotime((string) $session['last_seen_at'] . ' UTC');
                if ($absolute > $now && $lastSeen > strtotime($cutoff . ' UTC')) {
                    continue;
                }
                $reason = $absolute <= $now ? 'absolute_timeout' : 'idle_timeout';
                $this->sessions->expire((string) $session['id'], $reason, $utc);
                $this->audit->write([
                    'event_type'    => 'session_timeout',
                    'actor_user_id' => (int) $locked['id'],
                    'target_type'   => 'session',
                    'target_id'     => (string) $session['id'],
                    'result'        => 'success',
                    'request_id'    => $requestId,
                    'ip'            => $ip,
                    'user_agent'    => substr($ua, 0, 255),
                    'meta'          => json_encode(['reason' => $reason], JSON_UNESCAPED_UNICODE),
                ]);
            }
            while ($this->sessions->countActive((int) $locked['id']) >= (int) config('auth.max_sessions')) {
                $oldest = $this->sessions->activeForUser((int) $locked['id'])[0] ?? null;
                if ($oldest === null) {
                    break;
                }
                $this->sessions->revoke($oldest['id'], 'concurrency_evicted', $utc);
            }

            $sid = Random::ulid();
            $refresh = RefreshToken::generate();
            $this->sessions->create([
                'id'                 => $sid,
                'user_id'            => (int) $locked['id'],
                'current_token_hash' => RefreshToken::hash($refresh),
                'prev_token_hash'    => null,
                'rotated_at'         => null,
                'grace_used'         => 0,
                'last_seen_at'       => $utc,
                'absolute_expires_at' => gmdate('Y-m-d H:i:s', $now + (int) config('auth.absolute_ttl')),
                'status'             => 'active',
                'login_ip'           => $ip,
                'user_agent'         => substr($ua, 0, 255),
                'device_label'       => '',
                'created_at'         => $utc,
                'updated_at'         => $utc,
            ]);

            $tokens = $this->issuer->issue((int) $locked['id'], $sid);
            $this->users->touchLogin((int) $locked['id'], $utc);
            $this->audit->write([
                'event_type'    => 'login_success',
                'actor_user_id' => (int) $locked['id'],
                'target_type'   => 'session',
                'target_id'     => $sid,
                'result'        => 'success',
                'request_id'    => $requestId,
                'ip'            => $ip,
                'user_agent'    => substr($ua, 0, 255),
            ]);

            Db::commit();
        } catch (ApiException $e) {
            $this->safeRollback();
            throw $e;
        } catch (\Throwable $e) {
            // 凭据已验证通过，后续依赖/审计/提交失败属于服务不可用，不得伪装成 401
            $this->safeRollback();
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '登录服务暂时不可用', 503, null, $e);
        }

        $this->limiter->clear($username . '|' . $ip);

        return [
            'tokens'  => $tokens,
            'refresh' => $refresh,
            'csrf'    => $this->csrf->issue(),
            'user'    => [
                'id'                   => (string) $user['id'],
                'username'             => (string) $user['username'],
                'nickname'             => (string) $user['nickname'],
                'must_change_password' => (int) $user['must_change_password'] === 1,
            ],
        ];
    }

    private function safeRollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }

    private static function dummyHash(): string
    {
        static $hash = null;
        if ($hash === null) {
            $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID);
        }
        return $hash;
    }
}