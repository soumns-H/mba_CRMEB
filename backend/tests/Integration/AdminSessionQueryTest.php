<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\SessionQueryService;
use app\support\ApiException;

#[CoversNothing]
final class AdminSessionQueryTest extends BaseTestCase
{
    private function query(array $params = []): array
    {
        return app(SessionQueryService::class)->query($params);
    }

    public function testDefaultActiveAndStatusFilters(): void
    {
        $uid = $this->createUser('tu_as_status', 'Qa-Test-Pass-2026!');
        $active = $this->createSession($uid, 'a');
        $revoked = $this->createSession($uid, 'b', ['status' => 'revoked', 'end_reason' => 'admin_revoked', 'ended_at' => gmdate('Y-m-d H:i:s')]);
        $expired = $this->createSession($uid, 'c', ['status' => 'expired', 'end_reason' => 'idle_timeout', 'ended_at' => gmdate('Y-m-d H:i:s')]);

        $default = $this->query(['keyword' => 'tu_as_status']);
        $this->assertSame([$active], array_column($default['list'], 'id'));
        $this->assertSame(1, $default['total']);

        $this->assertSame([$revoked], array_column($this->query(['keyword' => 'tu_as_status', 'status' => 'revoked'])['list'], 'id'));
        $this->assertSame([$expired], array_column($this->query(['keyword' => 'tu_as_status', 'status' => 'expired'])['list'], 'id'));
        $all = $this->query(['keyword' => 'tu_as_status', 'status' => 'all']);
        $this->assertSame(3, $all['total']);
        $this->assertCount(3, $all['list']);
    }

    public function testKeywordMatchesUsernameNicknameAndSessionId(): void
    {
        $uid = $this->createUser('tu_as_keyword', 'Qa-Test-Pass-2026!');
        $this->pdo->exec("UPDATE sys_user SET nickname='审计昵称AS' WHERE id={$uid}");
        $sid = $this->createSession($uid, 'k');
        $other = $this->createUser('tu_as_other', 'Qa-Test-Pass-2026!');
        $this->createSession($other, 'o');

        $this->assertCount(1, $this->query(['keyword' => 'tu_as_keyword'])['list']);
        $this->assertCount(1, $this->query(['keyword' => '审计昵称AS'])['list']);
        $this->assertSame([$sid], array_column($this->query(['keyword' => $sid])['list'], 'id'));
        $this->assertSame($sid, $this->query(['keyword' => $sid, 'status' => 'active'])['list'][0]['id']);
    }

    public function testPaginationTotalAndDescendingOrder(): void
    {
        $uid = $this->createUser('tu_as_page', 'Qa-Test-Pass-2026!');
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->createSession($uid, 'p' . $i);
        }

        $result = $this->query(['keyword' => 'tu_as_page', 'page' => '2', 'page_size' => '2']);
        $this->assertSame(3, $result['total']);
        $this->assertSame(2, $result['page']);
        $this->assertSame(2, $result['page_size']);
        $this->assertCount(1, $result['list']);
        $this->assertSame($ids[0], $result['list'][0]['id'], 'ULID DESC，第三页只剩最早一条');

        $all = $this->query(['keyword' => 'tu_as_page', 'status' => 'all']);
        $expected = $ids;
        rsort($expected, SORT_STRING);
        $this->assertSame($expected, array_column($all['list'], 'id'));
    }

    public function testFieldWhitelistTypesAndTimes(): void
    {
        $uid = $this->createUser('tu_as_fields', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($uid, 'f');

        $item = $this->query(['keyword' => 'tu_as_fields'])['list'][0];
        $this->assertSame($sid, $item['id']);
        $this->assertSame((string) $uid, $item['user_id']);
        $this->assertSame('tu_as_fields', $item['username']);
        $this->assertSame('tu_as_fields', $item['nickname']);
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['ended_at']);
        $this->assertNull($item['end_reason']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $item['created_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $item['last_seen_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $item['absolute_expires_at']);

        foreach (['current_token_hash', 'prev_token_hash', 'rotated_at', 'grace_used', 'password_hash'] as $field) {
            $this->assertArrayNotHasKey($field, $item);
        }
    }

    public function testInvalidParametersReturn422(): void
    {
        $cases = [
            ['status' => 'bogus'],
            ['keyword' => ['x']],
            ['keyword' => str_repeat('a', 65)],
            ['page' => '0'],
            ['page' => '9223372036854775808'],
            ['page' => '01'],
            ['page_size' => '101'],
            ['page' => (string) (intdiv(PHP_INT_MAX, 20) + 2), 'page_size' => '20'],
        ];
        foreach ($cases as $params) {
            try {
                $this->query($params);
                $this->fail('必须 422：' . json_encode($params));
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getHttpStatus(), json_encode($params));
            }
        }
    }
}
