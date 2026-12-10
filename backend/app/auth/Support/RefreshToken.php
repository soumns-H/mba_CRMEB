<?php

namespace app\auth\Support;

/** Refresh Token 生成与摘要。 */
final class RefreshToken
{
    public static function generate(): string
    {
        return Random::token();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function formatOk(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }
}