<?php

namespace app\auth\Middleware;

use app\auth\Service\Breaker;
use app\auth\Service\SessionService;
use app\auth\Support\Errors;
use app\auth\Support\JwtVerifier;
use app\auth\Support\RouteAccess;
use app\support\ApiException;
use Closure;
use think\Request;
use think\Response;

/** 访问控制：熔断 → 认证 → 会话 → 改密门禁 → 权限（批次 2 一律拒绝）。 */
final class AccessGuard
{
    private const PASSWORD_CHANGE_ALLOWED = [
        'POST api/v1/auth/change-password',
        'POST api/v1/auth/logout',
        'GET api/v1/auth/sessions',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim((string) $request->pathinfo(), '/');
        $method = strtoupper((string) $request->method());
        $type = RouteAccess::type($method, $path);

        app(Breaker::class)->assertHealthy();

        if ($type === 'public' || $type === 'refresh_cookie') {
            return $next($request);
        }

        $header = (string) $request->header('authorization', '');
        if (preg_match('/^Bearer\s+([A-Za-z0-9._-]+)$/', $header, $m) !== 1) {
            throw new ApiException(Errors::TOKEN_INVALID, '缺少访问令牌', 401);
        }

        $claims = app(JwtVerifier::class)->verify($m[1]);
        $ctx = app(SessionService::class)->validate((string) $claims['sid'], (int) $claims['sub']);
        $request->sessionContext = $ctx;

        if ($type === 'permission') {
            throw new ApiException(Errors::FORBIDDEN, '无权限', 403);
        }

        if ($ctx->mustChangePassword
            && !in_array($method . ' ' . $path, self::PASSWORD_CHANGE_ALLOWED, true)) {
            throw new ApiException(Errors::PASSWORD_CHANGE_REQ, '必须先修改密码', 403);
        }

        return $next($request);
    }
}