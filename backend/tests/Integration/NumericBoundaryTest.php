<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\AuditQueryService;
use app\system\Service\RoleService;
use app\support\ApiException;
use app\support\IntInput;

#[CoversNothing]
final class NumericBoundaryTest extends BaseTestCase
{
    public function testFitsIntHelper(): void
    {
        $this->assertTrue(IntInput::fits((string) PHP_INT_MAX));
        $this->assertFalse(IntInput::fits((string) PHP_INT_MAX . '0'));
        $this->assertFalse(IntInput::fits('18446744073709551615'));
        $this->assertFalse(IntInput::fits('01'));
        $this->assertFalse(IntInput::fits('-1'));
        $this->assertFalse(IntInput::fits('1.5'));
    }

    public function testRolePaginationRejectsOverflowAndMalformed(): void
    {
        $svc = app(RoleService::class);
        $bad = ['9223372036854775808', '18446744073709551615', '99999999999999999999', '01', '0', '-1', '1.5', 'abc'];
        foreach ($bad as $page) {
            try {
                $svc->list(null, null, $page, '20');
                $this->fail('page 必须拒绝：' . $page);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus(), $page);
            }
        }
        foreach (['9223372036854775808', '18446744073709551615', '01'] as $size) {
            try {
                $svc->list(null, null, '1', $size);
                $this->fail('page_size 必须拒绝：' . $size);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus(), $size);
            }
        }
    }

    public function testRoleIdBoundariesReturn404(): void
    {
        $svc = app(RoleService::class);
        foreach (['9223372036854775808', '18446744073709551615', '99999999999999999999', '01', '0', '-1', '1.5', 'abc'] as $id) {
            try {
                $svc->detail($id);
                $this->fail('role id 必须拒绝：' . $id);
            } catch (ApiException $e) {
                $this->assertSame(404, $e->getHttpStatus(), $id);
            }
        }
    }

    public function testAuditActorAndPaginationBoundaries(): void
    {
        $svc = app(AuditQueryService::class);
        $base = ['from' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'to' => gmdate('Y-m-d\TH:i:s\Z')];
        foreach (['9223372036854775808', '18446744073709551615', '99999999999999999999', '01', '0', '-1', '1.5'] as $actor) {
            try {
                $svc->query(array_merge($base, ['actor_user_id' => $actor]), 1, 'num-test', '127.0.0.1', 'phpunit');
                $this->fail('actor_user_id 必须拒绝：' . $actor);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus(), $actor);
            }
        }
        foreach (['9223372036854775808', '18446744073709551615', '01', '0'] as $page) {
            try {
                $svc->query(array_merge($base, ['page' => $page]), 1, 'num-test', '127.0.0.1', 'phpunit');
                $this->fail('page 必须拒绝：' . $page);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus(), $page);
            }
        }
    }

    public function testOffsetBoundary(): void
    {
        $pageSize = 20;
        $maxPage = intdiv(PHP_INT_MAX, $pageSize) + 1;
        $this->assertTrue(IntInput::offsetFits($maxPage, $pageSize));
        $this->assertFalse(IntInput::offsetFits($maxPage + 1, $pageSize));

        $roles = app(RoleService::class);
        $allowed = $roles->list(null, null, (string) $maxPage, (string) $pageSize);
        $this->assertSame($maxPage, $allowed['page']);
        try {
            $roles->list(null, null, (string) ($maxPage + 1), (string) $pageSize);
            $this->fail('Role 分页偏移量溢出必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        $audit = app(AuditQueryService::class);
        $base = ['from' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'to' => gmdate('Y-m-d\TH:i:s\Z')];
        $result = $audit->query(array_merge($base, ['page' => (string) $maxPage, 'page_size' => (string) $pageSize]), 1, 'num-offset', '127.0.0.1', 'phpunit');
        $this->assertSame($maxPage, $result['page']);
        try {
            $audit->query(array_merge($base, ['page' => (string) ($maxPage + 1), 'page_size' => (string) $pageSize]), 1, 'num-offset', '127.0.0.1', 'phpunit');
            $this->fail('Audit 分页偏移量溢出必须 422');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }
}
