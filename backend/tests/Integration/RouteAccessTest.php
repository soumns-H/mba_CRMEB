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
        ] as [$method, $path]) {
            $this->assertNull(RouteAccess::match($method, $path), "{$method} {$path}");
        }
    }
}
