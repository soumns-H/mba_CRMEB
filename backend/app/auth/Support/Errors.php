<?php

namespace app\auth\Support;

/** 认证错误码（T04 §5.4） */
final class Errors
{
    public const INVALID_CREDENTIALS   = 'AUTH_INVALID_CREDENTIALS';
    public const LOGIN_LOCKED          = 'AUTH_LOGIN_LOCKED';
    public const TOKEN_INVALID         = 'AUTH_TOKEN_INVALID';
    public const TOKEN_EXPIRED         = 'AUTH_TOKEN_EXPIRED';
    public const SESSION_REVOKED       = 'AUTH_SESSION_REVOKED';
    public const REFRESH_REPLAY        = 'AUTH_REFRESH_REPLAY';
    public const FORBIDDEN             = 'AUTH_FORBIDDEN';
    public const PASSWORD_CHANGE_REQ   = 'AUTH_PASSWORD_CHANGE_REQUIRED';
    public const CSRF_FAILED           = 'AUTH_CSRF_FAILED';
    public const ORIGIN_REJECTED       = 'AUTH_ORIGIN_REJECTED';
    public const SIGNING_UNAVAILABLE   = 'AUTH_SIGNING_UNAVAILABLE';

    public static function http(string $code): int
    {
        return match ($code) {
            self::LOGIN_LOCKED => 429,
            self::FORBIDDEN, self::PASSWORD_CHANGE_REQ, self::CSRF_FAILED, self::ORIGIN_REJECTED => 403,
            self::SIGNING_UNAVAILABLE => 503,
            default => 401,
        };
    }
}