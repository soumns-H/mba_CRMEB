<?php

namespace app\auth\Support;

use app\support\ApiException;
use app\support\ErrorCode;

/** 路由访问类型（默认拒绝）。 */
final class RouteAccess
{
    /** @var array<int, array{0:string,1:string,2:string}> */
    private const RULES = [
        ['POST', '#^api/v1/auth/login$#', 'public'],
        ['POST', '#^api/v1/auth/refresh$#', 'refresh_cookie'],
        ['POST', '#^api/v1/auth/logout$#', 'authenticated'],
        ['POST', '#^api/v1/auth/change-password$#', 'authenticated'],
        ['GET', '#^api/v1/auth/sessions$#', 'authenticated'],
        ['DELETE', '#^api/v1/auth/sessions/[0-9A-HJKMNP-TV-Z]{26}$#', 'authenticated'],
    ];

    public static function type(string $method, string $path): string
    {
        $path = trim($path, '/');
        foreach (self::RULES as [$m, $pattern, $type]) {
            if ($m === $method && preg_match($pattern, $path) === 1) {
                return $type;
            }
        }
        throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '接口不存在', 404);
    }
}