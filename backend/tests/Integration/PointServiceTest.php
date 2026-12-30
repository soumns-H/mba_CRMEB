<?php
declare(strict_types=1);

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\auth\Support\Clock;
use app\mobile\Controller\PointController;
use app\mobile\Service\MemberAuth;
use app\mobile\Service\WechatClient;
use app\support\ApiException;
use app\system\Service\PointService;
use app\system\Service\MemberLevels;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class PointServiceTest extends BaseTestCase
{
    private PointService $points;
    private Clock $clock;
    private int $actor;
    private string $id;
    private string $other;
    private string $openid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->createUser('tu_points_actor', 'Test-Points-2026!');
        app()->instance(AuditContext::class, new AuditContext('points-test', '127.0.0.1', 'phpunit'));
        $this->clock = new class extends Clock {
            public int $time;
            public function now(): int { return $this->time; }
        };
        $this->clock->time = strtotime('2026-12-17T23:59:59+08:00');
        $this->points = new PointService($this->clock, app(AuditWriter::class));
        $this->openid = 'test_points_' . bin2hex(random_bytes(6));
        $insert = $this->pdo->prepare('INSERT INTO wechat_member(nickname,openid) VALUES (?,?)');
        $insert->execute([$this->openid, $this->openid]);
        $this->id = $this->pdo->lastInsertId();
        $insert->execute([$this->openid, null]);
        $this->other = $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM member_point_record WHERE member_id IN (?,?)')->execute([$this->id, $this->other]);
        $this->pdo->prepare('DELETE FROM wechat_member WHERE nickname=?')->execute([$this->openid]);
        parent::tearDown();
    }

    private function rejects(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('应拒绝本次操作');
        } catch (ApiException $e) {
            $this->assertSame($status, $e->getHttpStatus(), $e->getMessage());
        }
    }

    public function testLevelSettingsAndSignInRate(): void
    {
        $snapshot = $this->pdo->query('SELECT * FROM member_level_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        try {
            $draft = MemberLevels::settings();
            $draft['tiers'][1]['upgradeThreshold'] = 10;
            $draft['tiers'][1]['multiplierHundredths'] = 155;
            $draft['tiers'][1]['discountPercent'] = 95;
            $draft['tiers'][1]['benefits'] = ['生日礼', '专属客服'];
            $saved = MemberLevels::save($this->actor, $draft);
            $this->assertSame($draft['revision'] + 1, $saved['revision']);
            $this->assertSame($saved['tiers'], MemberLevels::catalog());
            $this->rejects(409, fn () => MemberLevels::save($this->actor, $draft));
            foreach (['upgradeThreshold' => 500, 'multiplierHundredths' => 99, 'discountPercent' => 101,
                'benefits' => ['生日礼', '生日礼 '], 'id' => 1] as $key => $invalid) {
                $bad = $saved;
                $bad['tiers'][1][$key] = $invalid;
                $this->rejects(422, fn () => MemberLevels::save($this->actor, $bad));
            }
            $this->assertSame($saved, MemberLevels::settings());
            $first = $this->points->checkIn($this->id);
            $this->assertSame(10, $first['pointsAmount']);
            $this->assertSame('LV2', $first['levelCode']);
            $this->assertSame(15, $first['signInPoints']);
            $this->assertSame(95, $first['discountPercent']);
            $this->assertSame(['生日礼', '专属客服'], $first['benefits']);
            $this->clock->time++;
            $this->assertSame(15, $this->points->account($this->id)['signInPoints']);
            $this->assertSame(15, $this->points->checkIn($this->id)['pointsAmount']);
            $this->assertSame(0, $this->points->checkIn($this->id)['pointsAmount']);
            $adjust = $this->points->adjust($this->actor, $this->id, [
                'delta' => 20, 'reason' => '补发', 'request_key' => bin2hex(random_bytes(12)),
            ]);
            $this->assertSame(45, $adjust['balance']);
            $saved['tiers'][1]['upgradeThreshold'] = 100;
            MemberLevels::save($this->actor, $saved);
            $this->assertSame('LV1', $this->points->account($this->id)['levelCode']);
            $this->assertSame(45, $this->points->account($this->id)['balance']);
        } finally {
            $this->pdo->prepare('UPDATE member_level_settings SET revision=:revision,tiers=:tiers,updated_by=:updated_by,updated_at=:updated_at WHERE id=:id')->execute($snapshot);
        }
    }

    public function testLevelsFollowEffectiveEarningsAcrossAllTiers(): void
    {
        $adjust = fn (int $delta) => $this->points->adjust($this->actor, $this->id, [
            'delta' => $delta, 'request_key' => bin2hex(random_bytes(12)), 'reason' => '等级测试',
        ]);
        $adjust(90);
        $this->assertSame('LV1', $this->points->account($this->id)['levelCode']);
        $this->assertSame('白银会员', $this->points->checkIn($this->id)['levelName']);
        foreach ([3 => 400, 4 => 1000, 5 => 1500] as $level => $delta) {
            $this->assertSame($level, $this->points->account($this->id)['nextLevel']['id']);
            $credit = $adjust($delta);
            $this->assertSame('LV' . $level, $this->points->account($this->id)['levelCode']);
        }
        $debit = $adjust(-10);
        $account = $this->points->account($this->id);
        $this->assertNull($account['nextLevel']);
        $this->assertSame('黑金会员', $account['levelName']);
        $this->assertSame(2990, $account['balance']);
        $this->assertSame(3000, $account['totalEarned']);
        $members = app(\app\system\Service\MemberService::class);
        $this->assertSame('LV5', $members->detail($this->id)['levelCode']);
        $this->points->reverse($this->actor, $this->id, ['record_id' => $credit['recordNo'], 'reason' => '撤销发放']);
        $this->points->reverse($this->actor, $this->id, ['record_id' => $debit['recordNo'], 'reason' => '撤销扣减']);
        $this->assertSame('LV4', $this->points->account($this->id)['levelCode']);
        $rows = $members->search(['keyword' => $this->openid])['list'];
        $levels = array_column($rows, 'levelCode', 'id');
        $this->assertSame('LV4', $levels[$this->id]);
        $this->assertSame('LV1', $levels[$this->other]);
    }

    public function testMobileDailyRewardAndOwnership(): void
    {
        $wechat = new class($this->openid) extends WechatClient {
            public function __construct(private string $id) {}
            public function openid(string $code): string { return $this->id; }
        };
        $auth = new MemberAuth($wechat, $this->clock);
        $api = new PointController($auth, $this->points);
        $request = new \app\Request();
        $this->rejects(401, fn () => $api->account($request));
        $request->withHeader(['authorization' => 'Bearer ' . $auth->login('testCode')['accessToken']]);
        $controller = new \app\mobile\Controller\MemberController($auth);
        $this->assertSame(['普通会员', '白银会员', '黄金会员', '铂金会员', '黑金会员'],
            array_column($controller->levels($request)->getData()['data'], 'name'));
        $this->assertSame('LV1', $controller->profile($request)->getData()['data']['levelCode']);
        $request->withPost(['member_id' => $this->other, 'delta' => 9999]);
        $this->assertSame(10, $api->checkIn($request)->getData()['data']['pointsAmount']);
        $this->assertSame(0, $api->checkIn($request)->getData()['data']['pointsAmount']);
        $this->assertSame(0, $this->points->account($this->other)['balance']);
        $this->assertTrue($api->account($request)->getData()['data']['signedToday']);
        $record = $api->records($request)->getData()['data']['list'][0];
        $this->assertArrayNotHasKey('actorId', $record);
        $input = ['record_id' => $record['recordNo'], 'reason' => '签到纠错'];
        $this->points->reverse($this->actor, $this->id, $input);
        $this->assertSame(0, $this->points->checkIn($this->id)['balance']);
        $this->clock->time++;
        $this->assertFalse($this->points->account($this->id)['signedToday']);
        $this->assertSame(10, $this->points->checkIn($this->id)['balance']);
        $this->assertSame(10, $this->points->account($this->id)['totalEarned']);
        $this->assertSame(3, $this->points->records($this->id, [])['total']);
    }

    public function testAdjustAndReverse(): void
    {
        $s = $this->points;
        $input = ['delta' => 75, 'reason' => '补发', 'request_key' => bin2hex(random_bytes(12))];
        $adjust = fn (array $fields) => $s->adjust($this->actor, $this->id, $fields + $input);
        $first = $adjust([]);
        $this->assertSame($first, $adjust([]));
        $this->rejects(409, fn () => $adjust(['delta' => 10]));
        $this->rejects(422, fn () => $adjust(['delta' => 0]));
        $this->rejects(422, fn () => $adjust(['reason' => ' ']));
        $debit = $adjust(['delta' => -60, 'request_key' => bin2hex(random_bytes(12))]);
        $this->assertSame(15, $debit['balance']);
        $this->assertSame(60, $s->account($this->id)['totalUsed']);
        $reverse = fn ($id, $source) => $s->reverse($this->actor, $id, ['record_id' => $source['recordNo'], 'reason' => '撤销']);
        $this->rejects(409, fn () => $reverse($this->id, $first));
        $this->rejects(409, fn () => $reverse($this->other, $debit));
        $refund = $reverse($this->id, $debit);
        $this->assertSame(75, $refund['balance']);
        $this->rejects(409, fn () => $reverse($this->id, $debit));
        $this->rejects(409, fn () => $reverse($this->id, $refund));
        $this->assertSame(0, $s->account($this->id)['totalUsed']);
        $records = $s->records($this->id, ['page' => 2, 'page_size' => 1], true);
        $this->assertTrue($records['list'][0]['reversed']);
        $this->assertSame(3, $records['total']);
        $this->assertSame(0, $reverse($this->id, $first)['balance']);
        $this->pdo->prepare('UPDATE wechat_member SET status=0 WHERE id=?')->execute([$this->id]);
        $this->rejects(409, fn () => $s->checkIn($this->id));
    }
}
