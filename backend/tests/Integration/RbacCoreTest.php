<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\PermissionAuthorizer;
use app\auth\Service\PermissionResolver;
use app\auth\Support\RouteAccess;
use app\support\ApiException;

#[CoversNothing]
final class RbacCoreTest extends BaseTestCase
{
    use AuthTableSnapshot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->snapshotAuthTables();
        $this->clearAuthTables();
    }

    protected function tearDown(): void
    {
        $this->restoreAuthTables();
        parent::tearDown();
    }

    private function user(string $name): int
    {
        return $this->createUser('tu_' . $name . '_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
    }

    private function role(string $code, int $status = 1, int $isSuper = 0): int
    {
        $this->pdo->prepare('INSERT INTO sys_role (code, name, is_super, status) VALUES (?,?,?,?)')
            ->execute([$code, $code, $isSuper, $status]);
        return (int) $this->pdo->lastInsertId();
    }

    private function permission(string $code, int $deprecated = 0): int
    {
        $this->pdo->prepare('INSERT INTO sys_permission (code, name, module, is_deprecated) VALUES (?,?,?,?)')
            ->execute([$code, $code, 'sys', $deprecated]);
        return (int) $this->pdo->lastInsertId();
    }

    private function bindRole(int $userId, string $roleCode): void
    {
        $rid = (int) $this->pdo->query("SELECT id FROM sys_role WHERE code='{$roleCode}'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO sys_user_role (user_id, role_id) VALUES (?,?)')->execute([$userId, $rid]);
    }

    private function bindPermission(string $roleCode, string $permCode): void
    {
        $rid = (int) $this->pdo->query("SELECT id FROM sys_role WHERE code='{$roleCode}'")->fetchColumn();
        $pid = (int) $this->pdo->query("SELECT id FROM sys_permission WHERE code='{$permCode}'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO sys_role_permission (role_id, permission_id) VALUES (?,?)')->execute([$rid, $pid]);
    }

    private function resolver(): PermissionResolver
    {
        return app(PermissionResolver::class);
    }

    private function authorizer(): PermissionAuthorizer
    {
        return app(PermissionAuthorizer::class);
    }

    public function testUnionAcrossEnabledRoles(): void
    {
        $u = $this->user('u');
        $this->role('tb3_a');
        $this->role('tb3_b');
        $this->permission('tb3.read');
        $this->permission('tb3.write');
        foreach (['tb3_a', 'tb3_b'] as $r) {
            $this->bindRole($u, $r);
        }
        $this->bindPermission('tb3_a', 'tb3.read');
        $this->bindPermission('tb3_b', 'tb3.write');

        $this->assertSame(['tb3.read', 'tb3.write'], $this->resolver()->permissionsFor($u));
    }

    public function testDisabledRoleAndDeprecatedPermissionAreExcluded(): void
    {
        $u = $this->user('d');
        $this->role('tb3_off', 0);
        $this->role('tb3_on');
        $this->permission('tb3.live');
        $this->permission('tb3.old', 1);
        $this->bindRole($u, 'tb3_off');
        $this->bindRole($u, 'tb3_on');
        $this->bindPermission('tb3_off', 'tb3.live');
        $this->bindPermission('tb3_on', 'tb3.live');
        $this->bindPermission('tb3_on', 'tb3.old');

        $this->assertSame(['tb3.live'], $this->resolver()->permissionsFor($u));
    }

    public function testSuperOnlyWhenSuperRoleEnabled(): void
    {
        $u = $this->user('s');
        $this->role('tb3_super', 1, 1);
        $this->bindRole($u, 'tb3_super');
        $this->assertTrue($this->resolver()->isSuper($u));

        $this->pdo->exec("UPDATE sys_role SET status=0 WHERE code='tb3_super'");
        $this->assertFalse($this->resolver()->isSuper($u), '禁用超管角色必须失去超管能力');
    }

    public function testPermissionGrantAllowsAndDenyWritesAudit(): void
    {
        $u = $this->user('perm');
        $this->role('tb3_role');
        $this->permission('tb3.allowed');
        $this->permission('tb3.notgranted');
        $this->bindRole($u, 'tb3_role');
        $this->bindPermission('tb3_role', 'tb3.allowed');

        $this->authorizer()->assertAllowed($u, 'tb3.allowed', 'rbac-allow', '127.0.0.1', 'phpunit', 'GET', 'api/v1/x');
        $this->assertSame(0, $this->auditCount('permission_denied'));

        try {
            $this->authorizer()->assertAllowed($u, 'tb3.notgranted', 'rbac-deny', '127.0.0.1', 'phpunit', 'GET', 'api/v1/x');
            $this->fail('缺少权限码时必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getHttpStatus());
        }
        $this->assertSame(1, $this->auditCount('permission_denied'));
    }

    public function testCombinedAccessRequiresBothPermissionsAndAuditsTheMissingOne(): void
    {
        $path = 'api/v1/system/roles/2/access';
        $required = RouteAccess::match('PUT', $path)['permission'];
        $this->assertSame(['sys.role.bind_permission', 'sys.role.bind_menu'], $required);
        foreach ($required as $code) {
            $this->permission($code);
        }
        foreach ($required as $i => $code) {
            $user = $this->user('partial' . $i);
            $role = 'partial_' . $i;
            $this->role($role);
            $this->bindRole($user, $role);
            $this->bindPermission($role, $code);
            try {
                $this->authorizer()->assertAllowed($user, $required, 'partial', '127.0.0.1', 'phpunit', 'PUT', $path);
                $this->fail('只有一种绑定权限时必须拒绝');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getHttpStatus());
            }
            $missing = $required[1 - $i];
            $this->assertSame($missing, $this->pdo->query("SELECT target_id FROM auth_audit_log WHERE event_type='permission_denied' ORDER BY id DESC LIMIT 1")->fetchColumn());
            $this->bindPermission($role, $missing);
            $this->authorizer()->assertAllowed($user, $required, 'complete', '127.0.0.1', 'phpunit', 'PUT', $path);
        }
        $this->assertSame(2, $this->auditCount('permission_denied'));

        $super = $this->user('all');
        $this->role('super_all', 1, 1);
        $this->bindRole($super, 'super_all');
        $this->authorizer()->assertAllowed($super, $required, 'super-all', '127.0.0.1', 'phpunit', 'PUT', $path);
        $this->assertSame(2, $this->auditCount('super_access'));
    }

    public function testUnknownOrDeprecatedPermissionDeniedEvenForSuper(): void
    {
        $u = $this->user('super2');
        $this->role('tb3_super2', 1, 1);
        $this->bindRole($u, 'tb3_super2');
        $this->permission('tb3.dep', 1);

        foreach (['tb3', 'tb3.dep'] as $code) {
            try {
                $this->authorizer()->assertAllowed($u, $code, 'rbac-' . $code, '127.0.0.1', 'phpunit', 'GET', 'api/v1/x');
                $this->fail('未知/废弃权限码必须拒绝: ' . $code);
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getHttpStatus());
            }
        }
        $this->assertSame(0, $this->auditCount('super_access'), '拒绝时不得写 super_access');
    }

    public function testSuperAccessWritesAudit(): void
    {
        $u = $this->user('super3');
        $this->role('tb3_super3', 1, 1);
        $this->bindRole($u, 'tb3_super3');
        $this->permission('tb3.audit');

        $this->authorizer()->assertAllowed($u, 'tb3.audit', 'rbac-super', '127.0.0.1', 'phpunit', 'GET', 'api/v1/x');

        $this->assertSame(1, $this->auditCount('super_access'));
        $row = $this->pdo->query("SELECT meta FROM auth_audit_log WHERE event_type='super_access'")->fetch(PDO::FETCH_ASSOC);
        $meta = json_decode((string) $row['meta'], true);
        $this->assertSame('tb3.audit', $meta['permission_code']);
        $this->assertSame('api/v1/x', $meta['route']);
    }

    public function testSuperAuditFailureIsFailClosed(): void
    {
        $u = $this->user('super4');
        $this->role('tb3_super4', 1, 1);
        $this->bindRole($u, 'tb3_super4');
        $this->permission('tb3.audit2');

        $this->pdo->exec("CREATE TRIGGER trg_rbac_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->authorizer()->assertAllowed($u, 'tb3.audit2', 'rbac-superfail', '127.0.0.1', 'phpunit', 'GET', 'api/v1/x');
            $this->fail('超管审计失败必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_rbac_audit');
        }
        $this->assertSame(0, $this->auditCount('super_access'));
    }

    public function testRouteAccessDeclarations(): void
    {
        $login = RouteAccess::match('POST', 'api/v1/auth/login');
        $this->assertSame(['type' => 'public', 'permission' => null], $login);

        $audit = RouteAccess::match('GET', 'api/v1/system/audit');
        $this->assertSame('permission', $audit['type']);
        $this->assertSame('sys.audit.read', $audit['permission']);

        $revoke = RouteAccess::match('DELETE', 'api/v1/auth/users/12/sessions/01JABCDEFGHJKMNPQRSTVWXYZ0');
        $this->assertSame('sys.session.revoke', $revoke['permission']);

        $this->assertNull(RouteAccess::match('GET', 'api/v1/unknown'));
        $this->assertSame('authenticated', RouteAccess::type('GET', 'api/v1/auth/me'));
    }
}
