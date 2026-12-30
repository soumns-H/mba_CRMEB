<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\system\Service\RoleService;
use app\support\ApiException;

#[CoversNothing]
final class RoleManagementTest extends BaseTestCase
{
    use AuthTableSnapshot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->snapshotAuthTables();
        $this->clearAuthTables();
        $this->pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('super_admin','超级管理员',1,1)");
    }

    protected function tearDown(): void
    {
        $this->restoreAuthTables();
        parent::tearDown();
    }

    private function svc(): RoleService
    {
        return app(RoleService::class);
    }

    private function actor(): int
    {
        return $this->createUser('tu_role_actor_' . bin2hex(random_bytes(3)), 'Qa-Test-Pass-2026!');
    }

    private function createRole(array $overrides = []): array
    {
        return $this->svc()->create(
            $this->actor(),
            'role-test-1',
            '127.0.0.1',
            'phpunit',
            array_merge(['code' => 'ops_team', 'name' => '运维'], $overrides)
        );
    }

    private function auditTotal(string $event): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='{$event}'")->fetchColumn();
    }

    public function testCreateAndAudit(): void
    {
        $role = $this->createRole();
        $this->assertSame('ops_team', $role['code']);
        $this->assertSame(1, $role['status']);
        $this->assertFalse($role['is_super']);
        $this->assertSame(1, $this->auditTotal('role_created'));

        $audit = $this->pdo->query("SELECT * FROM auth_audit_log WHERE event_type='role_created'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('role', $audit['target_type']);
        $this->assertSame($role['id'], $audit['target_id']);
    }

    public function testDuplicateCodeAndInvalidInput(): void
    {
        $this->createRole();
        try {
            $this->svc()->create($this->actor(), 'role-test-2', '127.0.0.1', 'phpunit', ['code' => 'ops_team', 'name' => 'x']);
            $this->fail('重复 code 必须 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }

        foreach ([['code' => 'BadCode', 'name' => 'x'], ['code' => 'ok_code', 'name' => '']] as $bad) {
            try {
                $this->svc()->create($this->actor(), 'role-test-3', '127.0.0.1', 'phpunit', $bad);
                $this->fail('非法输入必须 422：' . json_encode($bad));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }

    public function testUpdateRecordsChangedFieldsOnly(): void
    {
        $role = $this->createRole();
        $this->svc()->update($this->actor(), 'role-upd-1', '127.0.0.1', 'phpunit', $role['id'], ['name' => '运维二部', 'remark' => '']);
        $audit = $this->pdo->query("SELECT meta FROM auth_audit_log WHERE event_type='role_updated' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('name', json_decode((string) $audit['meta'], true)['changed_fields']);

        $before = $this->auditTotal('role_updated');
        $this->svc()->update($this->actor(), 'role-upd-2', '127.0.0.1', 'phpunit', $role['id'], ['name' => '运维二部', 'remark' => '']);
        $this->assertSame($before, $this->auditTotal('role_updated'), '无变化不得写审计');
    }

    public function testStatusChangeAndSuperProtection(): void
    {
        $role = $this->createRole();
        $this->svc()->changeStatus($this->actor(), 'role-st-1', '127.0.0.1', 'phpunit', $role['id'], '0');
        $this->assertSame(1, $this->auditTotal('role_status_changed'));

        $before = $this->auditTotal('role_status_changed');
        $this->svc()->changeStatus($this->actor(), 'role-st-2', '127.0.0.1', 'phpunit', $role['id'], '0');
        $this->assertSame($before, $this->auditTotal('role_status_changed'), '重复状态不得写审计');

        $superId = (string) $this->pdo->query("SELECT id FROM sys_role WHERE code='super_admin' AND is_super=1 AND status=1")->fetchColumn();
        $this->assertNotSame('', $superId, '规范超管角色必须存在');
        try {
            $this->svc()->changeStatus($this->actor(), 'role-st-3', '127.0.0.1', 'phpunit', $superId, '0');
            $this->fail('超管不可禁用');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }
        try {
            $this->svc()->updatePermissions($this->actor(), 'role-st-4', '127.0.0.1', 'phpunit', $superId, []);
            $this->fail('超管绑定不可改');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }
    }

    public function testPermissionBindingReplaceAndAudit(): void
    {
        $role = $this->createRole();
        $this->pdo->exec("INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES ('sys.user.read','读','sys',0),('sys.role.read','读2','sys',0)");

        $this->svc()->updatePermissions($this->actor(), 'role-perm-1', '127.0.0.1', 'phpunit', $role['id'], ['sys.user.read', 'sys.role.read']);
        $this->assertCount(2, $this->svc()->detail($role['id'])['permission_codes']);
        $this->assertSame(1, $this->auditTotal('role_permission_changed'));

        $this->svc()->updatePermissions($this->actor(), 'role-perm-2', '127.0.0.1', 'phpunit', $role['id'], []);
        $this->assertCount(0, $this->svc()->detail($role['id'])['permission_codes']);

        try {
            $this->svc()->updatePermissions($this->actor(), 'role-perm-3', '127.0.0.1', 'phpunit', $role['id'], ['not.exist.code']);
            $this->fail('不存在权限码必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function testMenuBindingAndAudit(): void
    {
        $role = $this->createRole();
        $this->pdo->exec("INSERT INTO sys_menu (parent_id,type,name,path,component,sort,status,visible) VALUES (0,'directory','系统','/system','',1,1,1)");
        $menuId = (string) $this->pdo->lastInsertId();

        $this->svc()->updateMenus($this->actor(), 'role-menu-1', '127.0.0.1', 'phpunit', $role['id'], [$menuId]);
        $this->assertSame([$menuId], $this->svc()->detail($role['id'])['menu_ids']);
        $this->assertSame(1, $this->auditTotal('role_menu_changed'));

        try {
            $this->svc()->updateMenus($this->actor(), 'role-menu-2', '127.0.0.1', 'phpunit', $role['id'], ['999999']);
            $this->fail('不存在菜单必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    private function accessFixture(): array
    {
        $role = $this->createRole();
        $this->pdo->exec("INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES ('sys.user.read','查看用户','sys',0),('sys.role.read','已废弃','sys',1)");
        $this->pdo->exec("INSERT INTO sys_menu (parent_id,type,name,path,component,sort,status,visible) VALUES (0,'directory','系统','/system','',1,1,1)");
        return [$role, ['permission_codes' => ['sys.user.read'], 'menu_ids' => [(string) $this->pdo->lastInsertId()]]];
    }

    public function testDeleteRemovesAllBindings(): void
    {
        [$role, $input] = $this->accessFixture();
        $actor = $this->actor();
        $id = $role['id'];
        $this->svc()->updateAccess($actor, 'role-access', '127.0.0.1', 'phpunit', $id, $input);
        $this->pdo->exec("INSERT INTO sys_user_role(user_id,role_id) VALUES ($actor,$id)");
        $this->svc()->delete($actor, 'role-delete', '127.0.0.1', 'phpunit', $id);
        foreach (['sys_user_role','sys_role_menu','sys_role_permission'] as $table) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM $table WHERE role_id=$id")->fetchColumn());
        }
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_role WHERE id=$id")->fetchColumn());
        $this->assertSame(1, $this->auditTotal('role_deleted'));
    }

    public function testDeleteAuditFailureRestoresRoleAndBindings(): void
    {
        [$role, $input] = $this->accessFixture();
        $actor = $this->actor();
        $id = $role['id'];
        $before = $this->svc()->updateAccess($actor, 'access', '127.0.0.1', 'phpunit', $id, $input);
        $this->pdo->exec("INSERT INTO sys_user_role(user_id,role_id) VALUES ($actor,$id)");
        $this->pdo->exec("CREATE TRIGGER trg_role_delete BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->svc()->delete($actor, 'delete', '127.0.0.1', 'phpunit', $id);
            $this->fail('审计失败时不允许删除');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_role_delete');
        }
        $this->assertSame($before, $this->svc()->detail($id));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user_role WHERE role_id=$id")->fetchColumn());
    }

    public function testBuiltInsCannotBeDeleted(): void
    {
        $this->pdo->exec("INSERT INTO sys_role (code,name) VALUES ('ops','运维')");
        foreach ($this->pdo->query('SELECT id FROM sys_role')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $this->svc()->delete($this->actor(), 'role-delete', '127.0.0.1', 'phpunit', (string) $id);
                $this->fail('内置角色不得被删除');
            } catch (ApiException $e) {
                $this->assertStringContainsString('不可删除', $e->getMessage());
            }
        }
    }

    public function testAccessReplacesBothSetsAndAuditsOnlyChanges(): void
    {
        [$role, $input] = $this->accessFixture();
        $actor = $this->actor();
        $save = fn (array $body) => $this->svc()->updateAccess($actor, 'role-access', '127.0.0.1', 'phpunit', $role['id'], $body);
        $this->assertSame(array_replace($role, $input), $save($input));
        $this->assertSame($this->svc()->detail($role['id']), $save($input));
        $this->assertSame(1, $this->auditTotal('role_permission_changed'));
        $this->assertSame(1, $this->auditTotal('role_menu_changed'));

        $save(['permission_codes' => [], 'menu_ids' => $input['menu_ids']]);
        $this->assertSame(2, $this->auditTotal('role_permission_changed'));
        $this->assertSame(1, $this->auditTotal('role_menu_changed'));
        $this->assertSame($role, $save(['permission_codes' => [], 'menu_ids' => []]));
        $this->assertSame($role, $this->svc()->detail($role['id']));
    }

    public function testInvalidAccessAndSuperRoleLeaveBothSetsUntouched(): void
    {
        [$role, $input] = $this->accessFixture();
        $actor = $this->actor();
        $super = (string) $this->pdo->query("SELECT id FROM sys_role WHERE is_super=1")->fetchColumn();
        foreach ([
            [$super, $input, 409],
            [$role['id'], array_replace($input, ['menu_ids' => [(string) PHP_INT_MAX]]), 422],
            [$role['id'], array_replace($input, ['permission_codes' => ['sys.role.read']]), 422],
            [$role['id'], array_replace($input, ['permission_codes' => ['sys.unknown.read']]), 422],
        ] as [$id, $body, $status]) {
            try {
                $this->svc()->updateAccess($actor, 'role-bad', '127.0.0.1', 'phpunit', $id, $body);
                $this->fail('无效绑定必须拒绝');
            } catch (ApiException $e) {
                $this->assertSame($status, $e->getHttpStatus());
            }
        }
        $this->assertSame($role, $this->svc()->detail($role['id']));
        $this->assertSame(0, $this->auditTotal('role_permission_changed'));
        $this->assertSame(0, $this->auditTotal('role_menu_changed'));
    }

    public function testSecondAuditFailureRollsBackBothSetsAndFirstAudit(): void
    {
        [$role, $input] = $this->accessFixture();
        $actor = $this->actor();
        $this->pdo->exec("CREATE TRIGGER trg_access_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW
            BEGIN IF NEW.event_type = 'role_menu_changed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'; END IF; END");
        try {
            $this->svc()->updateAccess($actor, 'role-fail', '127.0.0.1', 'phpunit', $role['id'], $input);
            $this->fail('第二条绑定审计失败必须整体回滚');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_access_audit');
        }
        $this->assertSame($role, $this->svc()->detail($role['id']));
        $this->assertSame(0, $this->auditTotal('role_permission_changed'));
        $this->assertSame(0, $this->auditTotal('role_menu_changed'));
    }

    public function testAuditFailureRollsBackCreate(): void
    {
        $this->pdo->exec("CREATE TRIGGER trg_role_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->svc()->create($this->actor(), 'role-fail-1', '127.0.0.1', 'phpunit', ['code' => 'fail_role', 'name' => '失败']);
            $this->fail('审计失败必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_role_audit');
        }

        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_role WHERE code='fail_role'")->fetchColumn(), '业务必须回滚');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn(), '不得建立 pending');
        $this->assertNotSame('tripped', (string) $this->pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn());
    }
    public function testInvalidMenuIdsRejected(): void
    {
        $role = $this->createRole();
        foreach (['1abc', 1.5, true, 0, -1, ''] as $bad) {
            try {
                $this->svc()->updateMenus($this->actor(), 'role-menu-bad', '127.0.0.1', 'phpunit', $role['id'], [$bad]);
                $this->fail('非法 menu id 必须 422：' . var_export($bad, true));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }
}
