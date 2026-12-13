<?php

namespace app\auth\Support;

/**
 * 路由访问类型声明（默认拒绝）。
 *
 * match() 返回：
 *  - ['type' => 'public'|'refresh_cookie'|'authenticated'|'permission', 'permission' => ?string]
 *  - 未声明的实际路由 → 由路由层 404；已注册但未声明 → AccessGuard 403
 */
final class RouteAccess
{
    /** @var array<int, array{0:string,1:string,2:string,3:?string}> */
    private const RULES = [
        ['POST', '#^api/v1/auth/login$#', 'public', null],
        ['POST', '#^api/v1/auth/refresh$#', 'refresh_cookie', null],
        ['POST', '#^api/v1/auth/logout$#', 'authenticated', null],
        ['POST', '#^api/v1/auth/change-password$#', 'authenticated', null],
        ['GET', '#^api/v1/auth/me$#', 'authenticated', null],
        ['GET', '#^api/v1/auth/sessions$#', 'authenticated', null],
        ['GET', '#^api/v1/system/sessions$#', 'permission', 'sys.session.read'],
        ['DELETE', '#^api/v1/auth/sessions/[0-9A-HJKMNP-TV-Z]{26}$#', 'authenticated', null],
        ['DELETE', '#^api/v1/auth/users/[1-9][0-9]{0,19}/sessions/[0-9A-HJKMNP-TV-Z]{26}$#', 'permission', 'sys.session.revoke'],
        ['GET', '#^api/v1/system/audit$#', 'permission', 'sys.audit.read'],
        ['GET', '#^api/v1/system/roles$#', 'permission', 'sys.role.read'],
        ['POST', '#^api/v1/system/roles$#', 'permission', 'sys.role.create'],
        ['GET', '#^api/v1/system/roles/[1-9][0-9]{0,19}$#', 'permission', 'sys.role.read'],
        ['PUT', '#^api/v1/system/roles/[1-9][0-9]{0,19}$#', 'permission', 'sys.role.update'],
        ['PUT', '#^api/v1/system/roles/[1-9][0-9]{0,19}/status$#', 'permission', 'sys.role.update'],
        ['PUT', '#^api/v1/system/roles/[1-9][0-9]{0,19}/permissions$#', 'permission', 'sys.role.bind_permission'],
        ['PUT', '#^api/v1/system/roles/[1-9][0-9]{0,19}/menus$#', 'permission', 'sys.role.bind_menu'],
        ['GET', '#^api/v1/system/permissions$#', 'permission', 'sys.permission.read'],
        ['GET', '#^api/v1/system/role-menu-options$#', 'permission', 'sys.role.bind_menu'],
        ['GET', '#^api/v1/system/role-permission-options$#', 'permission', 'sys.role.bind_permission'],
        ['GET', '#^api/v1/system/users$#', 'permission', 'sys.user.read'],
        ['POST', '#^api/v1/system/users$#', 'permission', 'sys.user.create'],
        ['GET', '#^api/v1/system/users/[1-9][0-9]{0,19}$#', 'permission', 'sys.user.read'],
        ['PUT', '#^api/v1/system/users/[1-9][0-9]{0,19}$#', 'permission', 'sys.user.update'],
        ['PUT', '#^api/v1/system/users/[1-9][0-9]{0,19}/status$#', 'permission', 'sys.user.disable'],
        ['PUT', '#^api/v1/system/users/[1-9][0-9]{0,19}/roles$#', 'permission', 'sys.user.assign_role'],
        ['POST', '#^api/v1/system/users/[1-9][0-9]{0,19}/reset-password$#', 'permission', 'sys.user.reset_password'],
        ['GET', '#^api/v1/system/user-role-options$#', 'permission', 'sys.user.assign_role'],
        ['GET', '#^api/v1/system/menus$#', 'permission', 'sys.menu.read'],
        ['GET', '#^api/v1/system/menus/[1-9][0-9]{0,19}$#', 'permission', 'sys.menu.read'],
        ['GET', '#^api/v1/system/menu-options$#', 'permission', 'sys.menu.read'],
        ['POST', '#^api/v1/system/menus$#', 'permission', 'sys.menu.create'],
        ['PUT', '#^api/v1/system/menus/[1-9][0-9]{0,19}$#', 'permission', 'sys.menu.update'],
        ['PUT', '#^api/v1/system/menus/[1-9][0-9]{0,19}/status$#', 'permission', 'sys.menu.update'],
        ['DELETE', '#^api/v1/system/menus/[1-9][0-9]{0,19}$#', 'permission', 'sys.menu.delete'],
    ];

    /**
     * @return array{type:string, permission:?string}|null
     */
    public static function match(string $method, string $path): ?array
    {
        $path = trim($path, '/');
        foreach (self::RULES as [$m, $pattern, $type, $permission]) {
            if ($m === $method && preg_match($pattern, $path) === 1) {
                return ['type' => $type, 'permission' => $permission];
            }
        }
        return null;
    }

    /** 兼容旧调用：未声明返回 null。 */
    public static function type(string $method, string $path): ?string
    {
        return self::match($method, $path)['type'] ?? null;
    }
}
