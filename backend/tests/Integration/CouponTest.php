<?php
declare(strict_types=1);

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\auth\Support\Clock;
use app\mobile\Controller\CouponController;
use app\mobile\Service\MemberAuth;
use app\mobile\Service\WechatClient;
use app\support\ApiException;
use app\system\Service\CouponService;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class CouponTest extends BaseTestCase
{
    private CouponService $service;
    private Clock $clock;
    private int $actor;
    private array $members = [];
    private array $input;
    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->name = 'test_coupon_' . bin2hex(random_bytes(6));
        $this->actor = $this->createUser('tu_coupon_actor', 'Qa-Test-Pass-2026!');
        app()->instance(AuditContext::class, new AuditContext('coupon-test', '127.0.0.1', 'phpunit'));
        $this->clock = new class extends Clock {
            public int $time = 1797408000;
            public function now(): int { return $this->time; }
        };
        $this->service = new CouponService($this->clock, app(AuditWriter::class));
        foreach ([1, 1, 1, 0] as $status) {
            $this->pdo->prepare('INSERT INTO wechat_member(nickname,status) VALUES(?,?)')->execute([$this->name, $status]);
            $this->members[] = (int) $this->pdo->lastInsertId();
        }
        $this->input = ['name' => $this->name, 'amount' => 1500, 'min_spend' => 5000, 'stock' => 2,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'];
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE h FROM coupon_redemption_reversal h JOIN member_coupon c ON c.id=h.ticket_id WHERE c.name=?')->execute([$this->name]);
        foreach (['member_coupon' => 'name', 'marketing_coupon' => 'name', 'wechat_member' => 'nickname'] as $table => $key) {
            $this->pdo->prepare("DELETE FROM {$table} WHERE {$key}=?")->execute([$this->name]);
        }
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

    public function testMobileWalletFollowsLoginThroughRedemption(): void
    {
        [$a, $b] = $this->members;
        $this->pdo->prepare('UPDATE wechat_member SET openid=? WHERE id=?')->execute([$this->name, $a]);
        $wechat = new class($this->name) extends WechatClient {
            public function __construct(private string $id) {}
            public function openid(string $code): string { return $this->id; }
        };
        $auth = new MemberAuth($wechat, $this->clock);
        $api = new CouponController($auth, $this->service);
        $request = new \app\Request();
        $this->rejects(401, fn () => $api->wallet($request));
        $request->withHeader(['authorization' => 'Bearer ' . $auth->login('testCode')['accessToken']]);
        $id = $this->service->save($this->actor, $this->input)['id'];
        $request->withPost(['templateId' => $id, 'member_id' => $b]);
        $ticket = $api->claim($request)->getData()['data'];
        $this->assertMatchesRegularExpression('/^[A-F0-9]{16}$/', $ticket['code']);
        $this->assertSame($ticket['id'], $api->offers($request)->getData()['data']['list'][0]['ticket_id']);
        $this->assertSame(0, $this->service->wallet($b, [])['total']);
        $other = $this->service->issue($this->actor, $id, [$b]);
        $request->withGet(['id' => $other['ticket_id'], 'member_id' => $b]);
        $this->rejects(404, fn () => $api->show($request));
        $this->service->redeem($this->actor, $ticket['code'], 5600);
        $request->withGet(['id' => $ticket['id'], 'state' => 'used']);
        $used = $api->show($request)->getData()['data'];
        $this->assertSame('used', $used['state']);
        $this->assertSame(5600, $used['spend']);
        $this->assertSame($used, $api->wallet($request)->getData()['data']['list'][0]);
        foreach (['code', 'member_id', 'issued_by', 'redeemed_by'] as $private) {
            $this->assertArrayNotHasKey($private, $used);
        }
    }

    public function testClaimIssueAndRedeem(): void
    {
        $s = $this->service;
        [$a, $b, $c, $disabled] = $this->members;
        $id = $s->save($this->actor, $this->input)['id'];
        $this->assertSame(1, $s->search(['keyword' => $this->name])['total']);
        $this->assertSame(3, $s->recipients(['keyword' => $this->name])['total']);
        $ticket = $s->claim($a, $id);
        $this->assertSame($ticket, $s->claim($a, $id));
        $this->assertSame($ticket['id'], $s->offers($a, [])['list'][0]['ticket_id']);
        $this->assertArrayNotHasKey('code', $s->wallet($a, [])['list'][0]);
        $this->rejects(404, fn () => $s->owned($b, $ticket['id']));
        $this->rejects(409, fn () => $s->issue($this->actor, $id, [$b, $c]));
        $this->rejects(409, fn () => $s->issue($this->actor, $id, [$b, $disabled]));
        $this->assertSame(1, $s->detail($id)['issued']);
        $result = $s->issue($this->actor, $id, [$a, $b, $b]);
        $this->assertSame(1, $result['issued']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(2, $s->records($id, [])['total']);
        $this->rejects(409, fn () => $s->claim($c, $id));
        $this->rejects(409, fn () => $s->save($this->actor, ['stock' => 1], $id));
        $s->save($this->actor, ['amount' => 2000, 'status' => 0], $id);
        $this->assertSame(1500, $s->preview($ticket['code'])['amount']);
        $this->rejects(422, fn () => $s->redeem($this->actor, $ticket['code'], 4999));
        $used = $s->redeem($this->actor, $ticket['code'], 5000);
        $this->assertSame('used', $used['state']);
        $this->assertSame(1, $s->detail($id)['redeemed']);
        $this->assertArrayNotHasKey('code', $s->owned($a, $ticket['id']));
        $this->rejects(409, fn () => $s->redeem($this->actor, $ticket['code'], 5000));
        $this->assertSame(1, $s->wallet($a, ['state' => 'used'])['total']);
        $s->delete($this->actor, $id);
        $this->rejects(404, fn () => $s->detail($id));
        $this->assertSame(1, $s->wallet($b, [])['total']);
        $this->clock->time += 32 * 86400;
        $this->assertSame(1, $s->wallet($b, ['state' => 'expired'])['total']);
        $this->assertSame(0, $s->wallet($b, [])['total']);
    }

    public function testPrivateAndExpiredCoupon(): void
    {
        $s = $this->service;
        [$a, $b] = $this->members;
        foreach ([['amount' => '1.5'], ['stock' => 0], ['ends_on' => '2026-02-31'], ['starts_on' => '2027-01-01']] as $bad) {
            $this->rejects(422, fn () => $s->save($this->actor, $bad + $this->input));
        }
        $id = $s->save($this->actor, ['public_claim' => 0] + $this->input)['id'];
        $this->rejects(409, fn () => $s->claim($a, $id));
        $this->assertNotContains($id, array_column($s->offers($a, [])['list'], 'id'));
        $issued = $s->issue($this->actor, $id, [$a]);
        $ticket = $s->owned($a, $issued['ticket_id']);
        $this->clock->time += 32 * 86400;
        $this->rejects(409, fn () => $s->redeem($this->actor, $ticket['code'], 5000));
        $this->rejects(409, fn () => $s->issue($this->actor, $id, [$b]));
        $this->assertArrayNotHasKey('code', $s->owned($a, $ticket['id']));
    }

    public function testMemberCouponReversal(): void
    {
        $s = $this->service;
        [$a, $b] = array_map('strval', $this->members);
        $id = $s->save($this->actor, ['public_claim' => 0] + $this->input)['id'];
        $options = fn () => $s->optionsForMember($a, ['keyword' => $this->name])['list'];
        $this->assertSame($id, $options()[0]['id']);
        $issued = $s->issue($this->actor, $id, [$a]);
        $this->assertSame([], $options());
        $ticket = $s->owned((int) $a, $issued['ticket_id']);
        $used = $s->redeem($this->actor, $ticket['code'], 5300);
        $input = ['ticket_id' => $ticket['id'], 'redemption_version' => $used['redemption_version'], 'reason' => '误操作'];
        $this->rejects(404, fn () => $s->undoRedemption($this->actor, $b, $input));
        $this->rejects(422, fn () => $s->undoRedemption($this->actor, $a, ['reason' => ''] + $input));
        $result = $s->undoRedemption($this->actor, $a, $input);
        $this->assertSame('available', $result['state']);
        $this->assertArrayNotHasKey('code', $result);
        $this->assertSame(0, $s->detail($id)['redeemed']);
        $this->assertSame(1, $s->detail($id)['issued']);
        $this->rejects(404, fn () => $s->preview($ticket['code']));
        $admin = $s->memberTickets($a, [])['list'][0];
        $this->assertArrayNotHasKey('code', $admin);
        $this->assertSame(5300, $admin['reversals'][0]['spend']);
        $this->assertSame('误操作', $admin['reversals'][0]['reason']);
        $again = $s->owned((int) $a, $ticket['id']);
        $this->assertNotSame($ticket['code'], $again['code']);
        $s->redeem($this->actor, $again['code'], 8000);
        $this->rejects(409, fn () => $s->undoRedemption($this->actor, $a, $input));
        $this->clock->time += 32 * 86400;
        $input['redemption_version']++;
        $this->assertSame('expired', $s->undoRedemption($this->actor, $a, $input)['state']);
        $this->assertCount(2, $s->memberTickets($a, [])['list'][0]['reversals']);
    }
}
