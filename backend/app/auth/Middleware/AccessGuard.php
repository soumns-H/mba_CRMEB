<?php

namespace app\auth\Middleware;

use app\auth\Service\Breaker;
use app\auth\Service\PermissionAuthorizer;
use app\auth\Service\SessionService;
use app\auth\Support\Errors;
use app\auth\Support\AuditContext;
use app\auth\Support\JwtVerifier;
use app\auth\Support\RouteAccess;
use app\support\ApiException;
use Closure;
use think\Request;
use think\Response;

/**
 * 访问控制（T04 §5.3）：
 * 解析访问类型 → 熔断 → public/refresh → 认证 → 权限码 → 放行。
 */
final class AccessGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->entryPath ?? $request->pathinfo(), '/');
        $method = strtoupper((string) $request->method());

        $rule = RouteAccess::match($method, $path);
        if ($rule === null) {
            throw new ApiException(Errors::FORBIDDEN, '路由未声明访问类型', 403);
        }

        app(Breaker::class)->assertHealthy();

        if ($rule['type'] === 'public' || $rule['type'] === 'refresh_cookie') {
            return $next($request);
        }

        $header = (string) $request->header('authorization', '');
        if (preg_match('/^Bearer\s+([A-Za-z0-9._-]+)$/', $header, $m) !== 1) {
            throw new ApiException(Errors::TOKEN_INVALID, '缺少访问令牌', 401);
        }

        $claims = app(JwtVerifier::class)->verify($m[1]);
        // 请求级审计上下文：Service 不依赖 Request；每次请求覆盖绑定
        app()->instance(AuditContext::class, new AuditContext(
            (string) $request->requestId,
            (string) $request->ip(),
            substr((string) $request->header('user-agent', ''), 0, 255)
        ));
        $ctx = app(SessionService::class)->validate((string) $claims['sid'], (int) $claims['sub']);
        $request->sessionContext = $ctx;

        if ($rule['type'] === 'permission') {
            $code = $rule['permission'] ?? null;
            if (empty($code)) {
                throw new ApiException(Errors::FORBIDDEN, '路由未声明权限码', 403);
            }
            app(PermissionAuthorizer::class)->assertAllowed(
                $ctx->userId,
                $code,
                (string) $request->requestId,
                (string) $request->ip(),
                (string) $request->header('user-agent', ''),
                $method,
                $path
            );
        }

        return $next($request);
    }
}
