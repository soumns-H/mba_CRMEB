<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use app\auth\Support\RouteAccess;

#[CoversNothing]
final class RouteAccessTest extends TestCase
{
    public function testPermissionRoutesAreExplicitlyDeclared(): void
    {
        $expected = [
            ['DELETE', 'api/v1/auth/users/12/sessions/01JABCDEFGHJKMNPQRSTVWXYZ0', 'sys.session.revoke'],
            ['GET', 'api/v1/system/audit', 'sys.audit.read'],
            ['GET', 'api/v1/system/roles', 'sys.role.read'],
            ['GET', 'api/v1/system/roles/12', 'sys.role.read'],
            ['POST', 'api/v1/system/roles', 'sys.role.create'],
            ['PUT', 'api/v1/system/roles/12', 'sys.role.update'],
            ['PUT', 'api/v1/system/roles/12/status', 'sys.role.update'],
            ['PUT', 'api/v1/system/roles/12/permissions', 'sys.role.bind_permission'],
            ['PUT', 'api/v1/system/roles/12/menus', 'sys.role.bind_menu'],
            ['PUT', 'api/v1/system/roles/12/access', ['sys.role.bind_permission', 'sys.role.bind_menu']],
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
            ['DELETE', 'api/v1/system/roles/12', 'sys.role.delete'],
            ['DELETE', 'api/v1/system/users/12', 'sys.user.delete'],
            ['DELETE', 'api/v1/system/menus/12', 'sys.menu.delete'],
            ['GET', 'api/v1/system/sessions', 'sys.session.read'],
            ['GET', 'api/v1/system/member-levels', ['sys.member.read', 'sys.member.level_manage']],
            ['PUT', 'api/v1/system/member-levels', ['sys.member.read', 'sys.member.level_manage']],
            ['GET', 'api/v1/system/members', 'sys.member.read'],
            ['GET', 'api/v1/system/members/1', 'sys.member.read'],
            ['POST', 'api/v1/system/members', 'sys.member.create'],
            ['PUT', 'api/v1/system/members/1', 'sys.member.update'],
            ['DELETE', 'api/v1/system/members/1', 'sys.member.delete'],
        ];

        foreach ($expected as [$method, $path, $permission]) {
            $rule = RouteAccess::match($method, $path);
            $this->assertSame('permission', $rule['type'] ?? null, "{$method} {$path}");
            $this->assertSame($permission, $rule['permission'] ?? null, "{$method} {$path}");
        }
    }

    public function testAuthenticationRoutesKeepTheirAccessTypes(): void
    {
        foreach ([
            ['POST', 'login', 'public'],
            ['POST', 'refresh', 'refresh_cookie'],
            ['POST', 'logout', 'authenticated'],
            ['POST', 'change-password', 'authenticated'],
            ['GET', 'me', 'authenticated'],
            ['GET', 'sessions', 'authenticated'],
            ['DELETE', 'sessions/01JABCDEFGHJKMNPQRSTVWXYZ0', 'authenticated'],
        ] as [$method, $path, $type]) {
            $this->assertSame(
                ['type' => $type, 'permission' => null],
                RouteAccess::match($method, "/api/v1/auth/{$path}/"),
                "{$method} {$path}"
            );
        }
    }

    public function testUndeclaredVariantsAreStillDenied(): void
    {
        foreach ([
            ['DELETE', 'api/v1/system/roles/12/status'],
            ['POST', 'api/v1/system/roles/12/status'],
            ['GET', 'api/v1/system/roles/abc'],
            ['POST', 'api/v1/system/sessions'],
            ['GET', 'api/v1/system/sessions/12'],
            ['GET', 'api/v1/system/users/0'],
            ['GET', 'api/v1/system/users/01'],
            ['GET', 'api/v1/system/users/:id'],
            ['GET', 'api/v1/system/users/' . str_repeat('1', 21)],
            ['PUT', 'api/v1/system/users/12/roles/extra'],
            ['POST', 'api/v1/auth/login/extra'],
            ['DELETE', 'api/v1/auth/users/0/sessions/01JABCDEFGHJKMNPQRSTVWXYZ0'],
            ['DELETE', 'api/v1/auth/sessions/' . str_repeat('Z', 25)],
            ['DELETE', 'api/v1/auth/sessions/' . str_repeat('I', 26)],
        ] as [$method, $path]) {
            $this->assertNull(RouteAccess::match($method, $path), "{$method} {$path}");
        }
    }
}
