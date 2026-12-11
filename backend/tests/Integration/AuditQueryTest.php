<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\AuditQueryService;
use app\support\ApiException;

#[CoversNothing]
final class AuditQueryTest extends BaseTestCase
{
    private function seed(array $overrides = []): int
    {
        $row = array_merge([
            'event_type'    => 'login_success',
            'actor_user_id' => 1,
            'target_type'   => 'user',
            'target_id'     => '1',
            'result'        => 'success',
            'request_id'    => 'seed-' . bin2hex(random_bytes(4)),
            'operation_id'  => null,
            'ip'            => '127.0.0.1',
            'user_agent'    => 'phpunit',
            'meta'          => json_encode(['reason' => 'ok']),
            'created_at'    => gmdate('Y-m-d H:i:s'),
        ], $overrides);
        $cols = implode(',', array_keys($row));
        $marks = implode(',', array_fill(0, count($row), '?'));
        $this->pdo->prepare("INSERT INTO auth_audit_log ({$cols}) VALUES ({$marks})")->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    private function query(array $q, int $actor = 99): array
    {
        return app(AuditQueryService::class)->query($q, $actor, 'audit-query-001', '127.0.0.1', 'phpunit');
    }

    public function testDefaultLastSevenDays(): void
    {
        $this->seed(['created_at' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
        $this->seed(['created_at' => gmdate('Y-m-d H:i:s', time() - 10 * 86400)]);

        $r = $this->query([]);

        $this->assertSame(1, $r['total']);
        $this->assertSame(1, $r['page']);
        $this->assertSame(20, $r['page_size']);
    }

    public function testFromToBoundariesAndSpanLimits(): void
    {
        $this->seed(['created_at' => '2026-01-10 00:00:00']);
        $this->seed(['created_at' => '2026-01-20 00:00:00']);

        $r = $this->query(['from' => '2026-01-01T00:00:00Z', 'to' => '2026-01-15T00:00:00Z']);
        $this->assertSame(1, $r['total']);

        foreach ([
            ['from' => '2026-01-20T00:00:00Z', 'to' => '2026-01-01T00:00:00Z'],
            ['from' => '2025-01-01T00:00:00Z', 'to' => '2026-01-01T00:00:00Z'],
        ] as $bad) {
            try {
                $this->query($bad);
                $this->fail('非法时间范围必须拒绝');
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }

    public function testFiltersAndCombination(): void
    {
        $this->seed(['event_type' => 'login_success', 'actor_user_id' => 1]);
        $this->seed(['event_type' => 'logout', 'actor_user_id' => 2]);
        $rid = 'req-' . bin2hex(random_bytes(6));
        $this->seed(['event_type' => 'logout', 'actor_user_id' => 2, 'request_id' => $rid]);

        $this->assertSame(1, $this->query(['event_type' => 'login_success'])['total']);
        $this->assertSame(2, $this->query(['actor_user_id' => '2'])['total']);
        $this->assertSame(1, $this->query(['request_id' => $rid])['total']);
        $this->assertSame(1, $this->query(['actor_user_id' => '2', 'event_type' => 'logout', 'request_id' => $rid])['total']);
    }

    public function testPagingOrderAndTotal(): void
    {
        $first = $this->seed(['created_at' => '2026-02-01 00:00:00']);
        $second = $this->seed(['created_at' => '2026-02-01 00:00:00']);
        $third = $this->seed(['created_at' => '2026-02-02 00:00:00']);

        $r = $this->query(['from' => '2026-02-01T00:00:00Z', 'to' => '2026-02-28T00:00:00Z', 'page' => '1', 'page_size' => '2']);
        $this->assertSame(3, $r['total']);
        $this->assertCount(2, $r['list']);
        $this->assertSame((string) $third, $r['list'][0]['id'], 'created_at DESC');
        $this->assertSame((string) $second, $r['list'][1]['id'], '同时间按 id DESC');

        $p2 = $this->query(['from' => '2026-02-01T00:00:00Z', 'to' => '2026-02-28T00:00:00Z', 'page' => '2', 'page_size' => '2']);
        $this->assertSame((string) $first, $p2['list'][0]['id']);
    }

    public function testFieldTypesAndNoSensitiveFields(): void
    {
        $id = $this->seed(['actor_user_id' => null]);
        $row = $this->query([])['list'][0];

        $this->assertSame((string) $id, $row['id']);
        $this->assertNull($row['actor_user_id']);
        $this->assertIsObject($row['meta']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $row['created_at']);
        foreach (['operation_id', 'user_agent', 'password', 'token'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $row);
        }
    }

    public function testNullMetaStaysNull(): void
    {
        $this->seed(['meta' => null]);
        $this->assertNull($this->query([])['list'][0]['meta']);
    }

    public function testAuditReadIsWrittenWithWhitelistedMeta(): void
    {
        $this->seed();
        $this->query(['event_type' => 'login_success', 'page_size' => '10']);

        $this->assertSame(1, $this->auditCount('audit_read'));
        $row = $this->pdo->query("SELECT meta FROM auth_audit_log WHERE event_type='audit_read'")->fetch(PDO::FETCH_ASSOC);
        $meta = json_decode((string) $row['meta'], true);
        $allowed = ['reason', 'from_reason', 'permission_code', 'route', 'method', 'target_username', 'session_id',
            'anomaly', 'query_from', 'query_to', 'query_event_type', 'page', 'page_size', 'result_count'];
        foreach (array_keys($meta) as $k) {
            $this->assertContains($k, $allowed, 'meta 键必须在白名单内：' . $k);
        }
        $this->assertLessThanOrEqual(12, count($meta));
        $this->assertLessThanOrEqual(2048, strlen((string) $row['meta']));
    }

    public function testAuditReadFailureDoesNotBreakQuery(): void
    {
        $this->seed();
        $this->pdo->exec("CREATE TRIGGER trg_audit_read_fail BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $r = $this->query([]);
            $this->assertSame(1, $r['total']);
            $this->assertCount(1, $r['list']);
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_audit_read_fail');
        }
    }

    public function testInvalidParamsRejected(): void
    {
        foreach ([
            ['page' => '0'],
            ['page_size' => '101'],
            ['actor_user_id' => 'abc'],
            ['request_id' => 'short'],
            ['event_type' => 'Bad-Event'],
            ['from' => ['2026-01-01']],
        ] as $bad) {
            try {
                $this->query($bad);
                $this->fail('非法参数必须拒绝：' . json_encode($bad));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus());
            }
        }
    }

    public function testStrictIso8601TimeParsing(): void
    {
        $this->seed(['created_at' => '2026-03-01 00:00:00']);

        foreach (['2026-02-30T10:00:00Z', 'not-a-date', 'tomorrow', '2026-13-01T00:00:00Z', '2026-01-01T25:00:00Z'] as $bad) {
            try {
                $this->query(['from' => $bad]);
                $this->fail('非 ISO-8601 必须拒绝：' . $bad);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus(), $bad);
            }
        }

        $utc = $this->query(['from' => '2026-02-28T00:00:00Z', 'to' => '2026-03-02T00:00:00Z']);
        $offset = $this->query(['from' => '2026-02-28T08:00:00+08:00', 'to' => '2026-03-02T08:00:00+08:00']);
        $this->assertSame($utc['total'], $offset['total']);
        $this->assertSame(1, $utc['total']);
    }
}
