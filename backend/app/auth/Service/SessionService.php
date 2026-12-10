<?php

namespace app\auth\Service;

use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\Clock;
use app\auth\Support\SessionContext;
use app\auth\Contract\SessionValidatorInterface;
use app\support\ApiException;

/** 会话校验与生命周期。 */
final class SessionService implements SessionValidatorInterface
{
    public function __construct(
        private SessionRepository $sessions,
        private UserRepository $users,
        private Clock $clock
    ) {
    }

    public function validate(string $sid, int $userId): SessionContext
    {
        $row = $this->sessions->findById($sid);
        if ($row === null || (int) $row['user_id'] !== $userId) {
            throw $this->revoked();
        }

        $now = $this->clock->now();
        $absolute = strtotime($row['absolute_expires_at'] . ' UTC');
        $lastSeen = strtotime($row['last_seen_at'] . ' UTC');
        $idle = (int) config('auth.idle_ttl');

        if ($row['status'] !== 'active') {
            throw $this->revoked();
        }
        if ($now >= $absolute) {
            $this->sessions->revoke($sid, 'timeout', gmdate('Y-m-d H:i:s', $now));
            throw $this->revoked();
        }
        if ($now - $lastSeen > $idle) {
            $this->sessions->revoke($sid, 'timeout', gmdate('Y-m-d H:i:s', $now));
            throw $this->revoked();
        }

        $user = $this->users->findById($userId);
        if ($user === null || (int) $user['status'] !== 1) {
            $this->sessions->revoke($sid, 'user_disabled', gmdate('Y-m-d H:i:s', $now));
            throw $this->revoked();
        }

        $this->sessions->touch($sid, gmdate('Y-m-d H:i:s', $now));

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

    private function revoked(): ApiException
    {
        return new ApiException(\app\auth\Support\Errors::SESSION_REVOKED, '会话已失效', 401);
    }
}