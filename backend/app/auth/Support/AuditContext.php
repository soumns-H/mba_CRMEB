<?php

namespace app\auth\Support;

/** 当前请求的审计上下文（由 AccessGuard 绑定，Service 不依赖 Request）。 */
final class AuditContext
{
    public function __construct(
        public readonly string $requestId,
        public readonly string $ip,
        public readonly string $userAgent
    ) {
    }

    public static function background(): self
    {
        return new self('session-timeout', '', '');
    }
}
