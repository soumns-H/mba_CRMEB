<?php

namespace app\auth\Service;

use app\auth\Contract\SessionValidatorInterface;
use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\AuditContext;
use app\auth\Support\Clock;
use app\auth\Support\SessionContext;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 会话校验与生命周期。
 *
 * last_seen_at 仅由 Refresh 成功路径更新；普通认证请求不得 touch。
 * 疑似超时后加锁复核，按 T04 §2.3 终止并写 session_timeout 审计。
 */
final class SessionService implements SessionValidatorInterface
{
    public function __construct(
        private SessionRepository $sessions,
        private UserRepository $users,
        private AuditWriter $audit,
        private Clock $clock
    ) {
    }

    public function validate(string $sid, int $userId): SessionContext
    {
        $row = $this->sessions->findById($sid);
        if ($row === null || (int) $row['user_id'] !== $userId) {
            throw $this->revoked();
        }
        if ($row['status'] !== 'active') {
            throw $this->revoked();
        }

        $now = $this->clock->now();
        $idle = (int) config('auth.idle_ttl');
        $absolute = strtotime($row['absolute_expires_at'] . ' UTC');
        $lastSeen = strtotime($row['last_seen_at'] . ' UTC');

        if ($now >= $absolute || $now - $lastSeen >= $idle) {
            $state = $this->expireIfStillTimedOut($sid, $userId);
            if ($state !== 'active') {
                throw $this->revoked('会话已超时');
            }
            // 并发 Refresh 已续期：重新读取锁内提交后的最新行
            $row = $this->sessions->findById($sid);
            if ($row === null || (int) $row['user_id'] !== $userId || $row['status'] !== 'active') {
                throw $this->revoked();
            }
            $now = $this->clock->now();
            $absolute = strtotime($row['absolute_expires_at'] . ' UTC');
            $lastSeen = strtotime($row['last_seen_at'] . ' UTC');
            if ($now >= $absolute || $now - $lastSeen >= $idle) {
                throw $this->revoked('会话已超时');
            }
        }

        $user = $this->users->findById($userId);
        if ($user === null || (int) $user['status'] !== 1) {
            $this->sessions->revoke($sid, 'user_disabled', gmdate('Y-m-d H:i:s', $now));
            throw $this->revoked();
        }

        // 不更新 last_seen_at：只有 Refresh 成功才允许更新
        return new SessionContext(
            $sid,
            $userId,
            (string) $user['username'],
            (int) $user['status'],
            $absolute,
            $lastSeen,
            (int) $user['must_change_password'] === 1
        );
    }

    public function revoke(string $sid, string $reason): void
    {
        $this->sessions->revoke($sid, $reason, gmdate('Y-m-d H:i:s', $this->clock->now()));
    }

    /**
     * 锁 Session 行并复核；已过期则终止 + 审计（同事务），否则返回 active。
     * @return 'expired'|'active'|'invalid'
     */
    private function expireIfStillTimedOut(string $sid, int $userId): string
    {
        Db::startTrans();
        try {
            $s = $this->sessions->lockById($sid);
            if ($s === null || (int) $s['user_id'] !== $userId) {
                Db::commit();
                return 'invalid';
            }
            if ($s['status'] !== 'active') {
                Db::commit();
                return 'invalid';
            }

            $now = $this->clock->now();
            $utc = gmdate('Y-m-d H:i:s', $now);
            $absolute = strtotime($s['absolute_expires_at'] . ' UTC');
            $idle = (int) config('auth.idle_ttl');
            $lastSeen = strtotime($s['last_seen_at'] . ' UTC');

            $reason = null;
            if ($now >= $absolute) {
                $reason = 'absolute_timeout';
            } elseif ($now - $lastSeen >= $idle) {
                $reason = 'idle_timeout';
            }
            if ($reason === null) {
                Db::commit();
                return 'active';
            }

            $this->sessions->expire($sid, $reason, $utc);
            $ctx = $this->auditContext();
            $this->audit->write([
                'event_type'    => 'session_timeout',
                'actor_user_id' => $userId,
                'target_type'   => 'session',
                'target_id'     => $sid,
                'result'        => 'success',
                'request_id'    => $ctx->requestId,
                'ip'            => $ctx->ip,
                'user_agent'    => substr($ctx->userAgent, 0, 255),
                'meta'          => json_encode(['reason' => $reason], JSON_UNESCAPED_UNICODE),
            ]);
            Db::commit();
            return 'expired';
        } catch (ApiException $e) {
            $this->safeRollback();
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '会话超时处理失败', 503, null, $e);
        }
    }

    private function auditContext(): AuditContext
    {
        try {
            return app(AuditContext::class);
        } catch (\Throwable $e) {
            return AuditContext::background();
        }
    }

    private function safeRollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }

    private function revoked(string $message = '会话已失效'): ApiException
    {
        return new ApiException(\app\auth\Support\Errors::SESSION_REVOKED, $message, 401);
    }
}
