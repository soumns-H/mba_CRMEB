<?php
declare(strict_types=1);

namespace app\auth\Support;

use app\support\ApiRoutes;

/** 与 ThinkPHP 注册共用业务路由声明，未匹配或策略无效时由 AccessGuard 拒绝。 */
final class RouteAccess
{
    /** @return array{type:string, permission:string|list<string>|null}|null */
    public static function match(string $method, string $path): ?array
    {
        $path = trim($path, '/');
        foreach (ApiRoutes::GROUPS as $prefix => $routes) {
            if (!str_starts_with($path, $prefix . '/')) {
                continue;
            }

            $relative = substr($path, strlen($prefix) + 1);
            foreach ($routes as [$verb, $template, , $policy]) {
                if ($verb !== $method || !self::matchesPath($template, $relative)) {
                    continue;
                }
                if (in_array($policy, ['public', 'refresh_cookie', 'authenticated'], true)) {
                    return ['type' => $policy, 'permission' => null];
                }
                $codes = is_array($policy) ? $policy : [$policy];
                if ($codes === [] || !array_is_list($codes)) {
                    return null;
                }
                foreach ($codes as $code) {
                    if (!is_string($code) || preg_match(PermissionCatalog::CODE_PATTERN, $code) !== 1) {
                        return null;
                    }
                }
                return ['type' => 'permission', 'permission' => $policy];
            }
        }
        return null;
    }

    private static function matchesPath(string $template, string $path): bool
    {
        if (!str_contains($template, ':')) {
            return $template === $path;
        }

        $segments = explode('/', $template);
        $values = explode('/', $path);
        if (count($segments) !== count($values)) {
            return false;
        }
        foreach ($segments as $i => $segment) {
            $matches = match ($segment) {
                ':id', ':uid' => preg_match('/^[1-9][0-9]{0,19}$/D', $values[$i]) === 1,
                ':sid' => preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $values[$i]) === 1,
                default => !str_contains($segment, ':') && $segment === $values[$i],
            };
            if (!$matches) {
                return false;
            }
        }
        return true;
    }

    /** 兼容旧调用：未声明返回 null。 */
    public static function type(string $method, string $path): ?string
    {
        return self::match($method, $path)['type'] ?? null;
    }
}
