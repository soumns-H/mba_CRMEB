<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Support\RouteAccess;

#[CoversNothing]
final class RouteAccessTest extends BaseTestCase
{
    public function testRoleRoutesAreExplicitlyDeclared(): void
    {
        $expected = [
            ['GET', 'api/v1/system/roles', 'sys.role.read'],
            ['GET', 'api/v1/system/roles/12', 'sys.role.read'],
            ['POST', 'api/v1/system/roles', 'sys.role.create'],
            ['PUT', 'api/v1/system/roles/12', 'sys.role.update'],
            ['PUT', 'api/v1/system/roles/12/status', 'sys.role.update'],
            ['PUT', 'api/v1/system/roles/12/permissions', 'sys.role.bind_permission'],
            ['PUT', 'api/v1/system/roles/12/menus', 'sys.role.bind_menu'],
            ['GET', 'api/v1/system/permissions', 'sys.permission.read'],
            ['GET', 'api/v1/system/role-menu-options', 'sys.role.bind_menu'],
            ['GET', 'api/v1/system/role-permission-options', 'sys.role.bind_permission'],
            ['GET', 'api/v1/system/users', 'sys.user.read'],
            ['GET', 'api/v1/system/users/12', 'sys.user.read'],
            ['POST', 'api/v1/system/users', 'sys.user.create'],
            ['PUT', 'api/v1/system/users/12', 'sys.user.update'],
            ['PUT', 'api/v1/system/users/12/status', 'sys.user.disable'],
            ['PUT', 'api/v1/system/users/12/roles', 'sys.user.assign_role'],
            ['POST', 'api/v1/system/users/12/reset-password', 'sys.user.reset_password'],
            ['GET', 'api/v1/system/user-role-options', 'sys.user.assign_role'],
            ['GET', 'api/v1/system/menus', 'sys.menu.read'],
            ['GET', 'api/v1/system/menus/12', 'sys.menu.read'],
            ['GET', 'api/v1/system/menu-options', 'sys.menu.read'],
            ['POST', 'api/v1/system/menus', 'sys.menu.create'],
            ['PUT', 'api/v1/system/menus/12', 'sys.menu.update'],
            ['PUT', 'api/v1/system/menus/12/status', 'sys.menu.update'],
            ['DELETE', 'api/v1/system/menus/12', 'sys.menu.delete'],
            ['GET', 'api/v1/system/sessions', 'sys.session.read'],
        ];

        foreach ($expected as [$method, $path, $permission]) {
            $rule = RouteAccess::match($method, $path);
            $this->assertSame('permission', $rule['type'] ?? null, "{$method} {$path}");
            $this->assertSame($permission, $rule['permission'] ?? null, "{$method} {$path}");
        }
    }

    public function testUndeclaredVariantsAreStillDenied(): void
    {
        foreach ([
            ['DELETE', 'api/v1/system/roles/12'],
            ['POST', 'api/v1/system/roles/12/status'],
            ['GET', 'api/v1/system/roles/abc'],
            ['POST', 'api/v1/system/sessions'],
            ['GET', 'api/v1/system/sessions/12'],
        ] as [$method, $path]) {
            $this->assertNull(RouteAccess::match($method, $path), "{$method} {$path}");
        }
    }
}
