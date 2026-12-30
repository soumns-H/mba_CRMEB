<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\AuditWriter;
use app\auth\Support\AuditEventValidator;
use app\support\ApiException;

#[CoversNothing]
final class AuditEventValidatorTest extends BaseTestCase
{
    private function validator(): AuditEventValidator
    {
        return app(AuditEventValidator::class);
    }

    public function testCanonicalEventsAccepted(): void
    {
        $v = $this->validator();
        $this->assertNull($v->normalize('role_created', null));
        $this->assertSame('{"changed_fields":"name,remark"}', $v->normalize('role_updated', '{"changed_fields":"name,remark"}'));
        $this->assertSame('{"from_status":1,"to_status":0}', $v->normalize('role_status_changed', '{"from_status":1,"to_status":0}'));
        $this->assertSame('{"permission_count":3}', $v->normalize('role_permission_changed', '{"permission_count":3}'));
        $this->assertSame('{"menu_count":2}', $v->normalize('role_menu_changed', '{"menu_count":2}'));
    }

    public function testT04CanonicalNamesReplaceLegacyOnes(): void
    {
        $v = $this->validator();
        $this->assertTrue($v->known('password_changed'));
        $this->assertTrue($v->known('password_reset_by_admin'));
        $this->assertTrue($v->known('login_locked'));
        $this->assertTrue($v->known('session_timeout'));
        $this->assertTrue($v->known('session_evicted'));
        $this->assertTrue($v->known('user_disabled'));
        $this->assertFalse($v->known('password_change'));
        $this->assertFalse($v->known('refresh_grace'));
        $this->assertFalse($v->known('logout'));
    }

    public function testUnknownEventRejected(): void
    {
        $this->expectException(ApiException::class);
        $this->validator()->normalize('unknown_role_action', null);
    }

    public function testRoleRequiredMetaEnforced(): void
    {
        foreach ([
            ['role_updated', null],
            ['role_status_changed', '{"from_status":1}'],
            ['role_permission_changed', null],
            ['role_menu_changed', null],
        ] as [$event, $meta]) {
            try {
                $this->validator()->normalize($event, $meta);
                $this->fail('缺少必需字段必须拒绝：' . $event);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }
    }

    public function testNonWhitelistedKeyRejected(): void
    {
        try {
            $this->validator()->normalize('role_created', '{"reason":"x"}');
            $this->fail('role_created 不允许 reason');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        }
    }

    public function testFreeTextChangedFieldsRejected(): void
    {
        foreach (['{"changed_fields":"name,code"}', '{"changed_fields":"备注"}', '{"changed_fields":"name,name"}'] as $bad) {
            try {
                $this->validator()->normalize('role_updated', $bad);
                $this->fail('非法 changed_fields 必须拒绝：' . $bad);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }
    }

    public function testTypeAndSizeStrictness(): void
    {
        foreach (['{"from_status":"1","to_status":0}', '{"from_status":2,"to_status":0}', '{"permission_count":-1}'] as $bad) {
            try {
                $this->validator()->normalize('role_status_changed', $bad);
                $this->fail('类型/取值非法必须拒绝：' . $bad);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }

        try {
            $this->validator()->normalize('session_revoked', json_encode(['reason' => str_repeat('a', 2100)]));
            $this->fail('超过 2KB 必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        }
    }

    public function testReasonEnumsEnforced(): void
    {
        $v = $this->validator();
        $this->assertSame('{"reason":"admin_disabled"}', $v->normalize('user_disabled', '{"reason":"admin_disabled"}'));
        $this->assertSame('{"reason":"idle_timeout"}', $v->normalize('session_timeout', '{"reason":"idle_timeout"}'));

        foreach ([
            ['user_disabled', '{"reason":"free text"}'],
            ['session_timeout', '{"reason":"timeout"}'],
            ['login_failure', '{"reason":"wrong"}'],
            ['session_revoked', '{"reason":"admin_revoked","from_reason":"hacked"}'],
        ] as [$event, $meta]) {
            try {
                $v->normalize($event, $meta);
                $this->fail('非枚举 reason/from_reason 必须拒绝：' . $event);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }
    }

    public function testUserEventsAndChangedFields(): void
    {
        $v = $this->validator();
        $this->assertNull($v->normalize('user_created', null));
        $this->assertSame('{"changed_fields":"nickname"}', $v->normalize('user_updated', '{"changed_fields":"nickname"}'));
        $this->assertSame('{"role_count":0}', $v->normalize('user_role_changed', '{"role_count":0}'));
        $this->assertNull($v->normalize('user_enabled', null));
        $this->assertSame('{"reason":"admin_disabled"}', $v->normalize('user_disabled', '{"reason":"admin_disabled"}'));

        // user_disabled 的 reason 为固定 meta，不得省略
        try {
            $v->normalize('user_disabled', null);
            $this->fail('user_disabled 缺少 reason 必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
        }

        // user_updated 不允许角色字段；role_updated 不允许 nickname
        foreach ([
            ['user_updated', '{"changed_fields":"name"}'],
            ['role_updated', '{"changed_fields":"nickname"}'],
            ['user_updated', null],
            ['user_role_changed', null],
        ] as [$event, $meta]) {
            try {
                $v->normalize($event, $meta);
                $this->fail('changed_fields/必填字段必须按事件校验：' . $event);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }
    }

    public function testFromReasonAlignedToT04NineReasons(): void
    {
        $v = $this->validator();
        foreach ([
            'logout', 'password_changed', 'admin_revoked', 'user_disabled', 'replay_detected',
            'concurrency_evicted', 'idle_timeout', 'absolute_timeout', 'logout_all',
        ] as $reason) {
            $meta = json_encode(['reason' => 'admin_revoked', 'from_reason' => $reason]);
            $this->assertNotNull($v->normalize('session_revoked', $meta), $reason);
        }

        foreach (['user_revoke', 'timeout', 'max_sessions', 'prev_slot_reuse'] as $reason) {
            try {
                $v->normalize('session_revoked', json_encode(['reason' => 'admin_revoked', 'from_reason' => $reason]));
                $this->fail('非 T04 终止原因必须拒绝：' . $reason);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }
    }

    public function testMenuEventsAccepted(): void
    {
        $v = $this->validator();
        $this->assertNull($v->normalize('menu_created', null));
        $this->assertSame('{"changed_fields":"name,sort"}', $v->normalize('menu_updated', '{"changed_fields":"name,sort"}'));
        $this->assertSame('{"from_status":1,"to_status":0}', $v->normalize('menu_status_changed', '{"from_status":1,"to_status":0}'));
        $this->assertNull($v->normalize('menu_deleted', null));

        foreach ([['menu_updated', '{"changed_fields":"path"}'], ['menu_updated', null], ['menu_status_changed', '{"from_status":1}']] as [$event, $meta]) {
            try {
                $v->normalize($event, $meta);
                $this->fail('菜单事件 meta 非法必须拒绝：' . $event);
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getHttpStatus());
            }
        }
    }

    public function testBClassMapping(): void
    {
        $this->assertTrue(AuditEventValidator::isClassB('login_failure'));
        $this->assertTrue(AuditEventValidator::isClassB('login_locked'));
        $this->assertTrue(AuditEventValidator::isClassB('super_access'));
        $this->assertFalse(AuditEventValidator::isClassB('role_created'));
    }

    public function testBClassInvalidMetaDegrades(): void
    {
        app(AuditWriter::class)->writeDetached([
            'event_type' => 'audit_read',
            'actor_user_id' => null,
            'target_type' => 'api_resource',
            'target_id' => 'sys.audit.read',
            'result' => 'success',
            'request_id' => 'validator-test-1',
            'operation_id' => null,
            'ip' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'meta' => '{"bad_key":"x"}',
        ]);

        $row = $this->pdo->query("SELECT meta FROM auth_audit_log WHERE request_id='validator-test-1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['reason' => 'meta_rejected'], json_decode((string) $row['meta'], true));
    }
}
