<?php

namespace app\auth\Support;

/** 会话上下文值对象。 */
final class SessionContext
{
    public function __construct(
        public readonly string $sid,
        public readonly int $userId,
        public readonly string $username,
        public readonly int $status,
        public readonly int $absoluteExpiresAt,
        public readonly int $lastSeenAt,
        public readonly bool $mustChangePassword = false,
    ) {
    }
}