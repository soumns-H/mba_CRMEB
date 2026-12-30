<?php
declare(strict_types=1);

use app\auth\Service\AuditWriter;
use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\system\Repository\MemberRepository;
use app\system\Service\MemberService;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class MemberManagementTest extends BaseTestCase
{
    private MemberService $service;
    private int $actor;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'test-' . bin2hex(random_bytes(6));
        $this->actor = $this->createUser('tu_member_actor', 'Qa-Test-Pass-2026!');
        $this->service = new MemberService(new MemberRepository(), app(AuditWriter::class),
            new AuditContext('req-member-test', '127.0.0.1', 'phpunit'));
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM wechat_member WHERE nickname LIKE ?')->execute([$this->prefix . '%']);
        parent::tearDown();
    }

    private function rejected(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail("应返回 {$status}");
        } catch (ApiException $e) {
            $this->assertSame($status, $e->getHttpStatus(), $e->getMessage());
        }
    }

    public function testLifecycleSearchAndAudit(): void
    {
        $s = $this->service;
        $input = ['nickname' => $this->prefix . '小李', 'mobile' => '13900000021', 'openid' => $this->prefix . '_wx'];
        $member = $s->create($this->actor, $input);
        $id = $member['id'];
        $this->assertIsString($id);
        $this->assertSame($id, $s->search(['keyword' => $input['nickname']])['list'][0]['id']);
        $this->assertSame(1, $member['status']);
        $this->assertSame(0, $member['points']);
        $this->assertSame(0, $s->update($this->actor, $id, ['points' => 9999])['points']);
        $this->assertSame($input['openid'], $s->detail($id)['openid']);
        $this->assertSame('139****0021', $s->search(['keyword' => $input['openid']])['list'][0]['mobile']);
        $s->update($this->actor, $id, ['remark' => '会员备注', 'status' => 0]);
        $this->assertSame(0, $s->search(['keyword' => $input['mobile'], 'status' => '1'])['total']);
        $this->assertSame(1, $s->search(['keyword' => $this->prefix, 'status' => '0'])['total']);
        $this->assertSame('会员备注', $s->detail($id)['remark']);
        $s->delete($this->actor, $id);
        $this->rejected(404, fn () => $s->detail($id));
        $this->rejected(404, fn () => $s->delete($this->actor, $id));
        $stmt = $this->pdo->prepare("SELECT event_type,meta FROM auth_audit_log WHERE target_type='member' AND target_id=? ORDER BY id");
        $stmt->execute([$id]);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['member_created','member_updated','member_deleted'], array_column($events, 'event_type'));
        $this->assertSame(['changed_fields'=>'status,remark'], json_decode($events[1]['meta'], true));
    }

    public function testAuditFailureRollsBackDeletion(): void
    {
        $member = $this->service->create($this->actor, ['nickname' => $this->prefix, 'openid' => $this->prefix]);
        $this->pdo->exec("CREATE TRIGGER trg_member_audit BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
        try {
            $this->rejected(503, fn () => $this->service->delete($this->actor, $member['id']));
            $this->assertSame($member, $this->service->detail($member['id']));
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_member_audit');
        }
    }

    public function testValidationAndUniqueContacts(): void
    {
        $s = $this->service;
        $data = ['nickname' => $this->prefix];
        foreach ([[], ['mobile'=>'123'], ['openid'=>'a b'], ['openid'=>[]], ['status'=>2, 'openid'=>'wx']] as $payload) {
            $this->rejected(422, fn () => $s->create($this->actor, $data + $payload));
        }
        $this->rejected(422, fn () => $s->search(['page_size'=>101]));
        $this->rejected(422, fn () => $s->detail('9999999999999999999999'));
        $mobile = ['mobile' => '13800000019'];
        $openid = ['openid' => $this->prefix . '_A'];
        $first = $s->create($this->actor, $data + $mobile);
        $second = $s->create($this->actor, $data + $openid);
        $s->create($this->actor, $data + ['openid' => $this->prefix . '_a']);
        $this->assertCount(1, $s->search(['keyword'=>$this->prefix, 'page_size'=>2, 'page'=>2])['list']);
        $this->rejected(409, fn () => $s->create($this->actor, $data + $openid));
        $this->rejected(409, fn () => $s->update($this->actor, $second['id'], $mobile));
        $this->rejected(422, fn () => $s->update($this->actor, $first['id'], ['mobile'=>'']));
        $this->assertSame('', $s->detail($second['id'])['mobile']);
    }
}
