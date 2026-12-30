<?php
declare(strict_types=1);

use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\system\Service\PointService;
use app\system\Service\PointsProductService;
use app\system\Service\PointsOrderService;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class PointsOrderTest extends BaseTestCase
{
    private int $actor;
    private string $a;
    private string $b;
    private array $input;
    private PointsOrderService $orders;
    private PointsProductService $products;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->createUser('tu_exchange', 'Qa-Test-Pass-2026!');
        app()->instance(AuditContext::class, new AuditContext('exchange-test', '127.0.0.1', 'phpunit'));
        $this->orders = app(PointsOrderService::class);
        $this->products = app(PointsProductService::class);
        foreach (['a','b'] as $who) {
            $this->pdo->exec("INSERT INTO wechat_member(nickname,points) VALUES ('test_order_$who',300)");
            $this->$who = $this->pdo->lastInsertId();
        }
        $p = $this->products->create($this->actor, [
            'name'=>'积分礼品', 'specification'=>'一盒', 'points'=>100, 'stock'=>4, 'per_member_limit'=>2,
        ]);
        $this->products->update($this->actor, $p['id'], ['revision'=>1,'status'=>1], true);
        $this->input = ['goodsId'=>$p['id'],'quantity'=>2,'unitPoints'=>100];
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach (['marketing_points_order', 'member_point_record'] as $table) {
            $this->pdo->prepare("DELETE FROM $table WHERE member_id IN (?,?)")->execute([$this->a,$this->b]);
        }
        $this->pdo->prepare('DELETE FROM wechat_member WHERE id IN (?,?)')->execute([$this->a,$this->b]);
        $this->pdo->prepare('DELETE FROM marketing_points_product WHERE id=?')->execute([$this->input['goodsId']]);
        parent::tearDown();
    }

    private function rejects(int $status, callable $action): void
    {
        try {
            $action();
            self::fail('应当被拒绝');
        } catch (ApiException $e) {
            self::assertSame($status, $e->getHttpStatus(), $e->getMessage());
        }
    }

    public function testExchange(): void
    {
        $s = $this->orders;
        $id = $this->input['goodsId'];
        $create = fn ($overrides=[], $key='test_exchange_111') => $s->create($this->a, $overrides + $this->input, $key);
        $this->rejects(422, fn () => $create(['quantity'=>-1]));
        $this->rejects(409, fn () => $create(['unitPoints'=>1]));
        $o = $create();
        $no = $o['orderNo'];
        $code = $o['verifyCode'];
        self::assertSame(100, $o['balance']);
        self::assertSame($o, $create());
        self::assertSame(2, $this->products->detail($id)['stock']);
        self::assertSame(2, $this->products->exchanged($this->a, [$id])[$id]);
        $this->rejects(409, fn () => $create(['quantity'=>1]));
        $this->rejects(409, fn () => $create(['quantity'=>1], 'test_exchange_222'));
        $this->rejects(404, fn () => $s->detail($this->b, $no));
        $this->rejects(404, fn () => $s->cancel($this->b, $no));
        self::assertArrayNotHasKey('verifyCode', $s->page([], $this->a)['list'][0]);
        self::assertSame(0, $s->page([], $this->b)['total']);
        $admin = $s->page(['keyword'=>$no,'status'=>2])['list'][0];
        self::assertSame($admin, $s->preview(strtolower($code)));
        self::assertArrayNotHasKey('verifyCode', $admin);
        $this->rejects(409, fn () => app(PointService::class)->reverse($this->actor, $this->a,
            ['record_id'=>$admin['recordNo'], 'reason'=>'不能直接退分']));
        $this->products->update($this->actor, $id, ['name'=>'新名称','revision'=>3]);
        $this->rejects(404, fn () => $s->verify($this->actor, $code, 'EX'.str_repeat('0',20)));
        $verified = $s->verify($this->actor, $code, $no);
        self::assertSame('积分礼品', $verified['items'][0]['goodsName']);
        self::assertSame(3, $verified['status']);
        self::assertSame('tu_exchange', $verified['verifier']);
        self::assertArrayNotHasKey('verifyCode', $s->detail($this->a, $no));
        $this->rejects(409, fn () => $s->verify($this->actor, $code, $no));
        $this->rejects(409, fn () => $s->cancel($this->a, $no));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='points_order_verified'")->fetchColumn());
    }

    public function testRefundAndBalance(): void
    {
        $id = $this->input['goodsId'];
        $this->products->update($this->actor, $id, ['revision'=>2,'per_member_limit'=>0]);
        $s = $this->orders;
        $o = $s->create($this->a, $this->input, 'test_refund_1111');
        $this->rejects(409, fn () => $s->create($this->a, $this->input, 'test_refund_2222'));
        $this->products->update($this->actor, $id, ['status'=>0,'revision'=>4], true);
        $this->rejects(409, fn () => $this->products->delete($this->actor, $id));
        $cancel = $s->cancel($this->a, $o['orderNo']);
        self::assertSame(300, $cancel['balance']);
        self::assertSame($cancel, $s->cancel($this->a, $o['orderNo']));
        self::assertSame(4, $this->products->detail($id)['stock']);
        self::assertSame(2, app(PointService::class)->records($this->a, [])['total']);
        $this->rejects(409, fn () => $s->preview($o['verifyCode']));
        $this->products->delete($this->actor, $id);
        self::assertSame(4, $s->detail($this->a, $o['orderNo'])['status']);
    }

    public function testThumbnailAndOffShelf(): void
    {
        $id = $this->input['goodsId'];
        $this->rejects(422, fn () => $this->products->update($this->actor, $id, [
            'thumbnail'=>'data:image/jpeg;base64,ZmFrZQ==', 'revision'=>2,
        ]));
        $this->products->update($this->actor, $id, ['revision'=>2,'status'=>0], true);
        $this->rejects(409, fn () => $this->orders->create($this->a, $this->input, 'test_off_sale_111'));
        self::assertSame(0, $this->orders->page([], $this->a)['total']);
        if (extension_loaded('gd')) {
            ob_start();
            imagejpeg(imagecreatetruecolor(100,75));
            $image = 'data:image/jpeg;base64,' . base64_encode(ob_get_clean());
            $p = $this->products->update($this->actor, $id, ['revision'=>3, 'thumbnail'=>$image]);
            $info = getimagesizefromstring(base64_decode(explode(',', $p['thumbnail'])[1]));
            self::assertSame([288,216], array_slice($info,0,2));
            $p = $this->products->update($this->actor, $id, ['revision'=>4, 'thumbnail'=>null]);
            self::assertNull($p['thumbnail']);
        }
    }

    public function testLastItem(): void
    {
        $id = $this->input['goodsId'];
        $this->products->update($this->actor, $id, ['stock'=>1,'revision'=>2]);
        $script = <<<'PHP'
require 'vendor/autoload.php';
(new think\App(getcwd()))->initialize();
try {
    app(\app\system\Service\PointsOrderService::class)->create($argv[1],
        ['goodsId'=>$argv[2],'quantity'=>1,'unitPoints'=>100], 'test_last_item_111');
    echo 'ok';
} catch (\app\support\ApiException $e) {echo $e->getMessage();}
PHP;
        $this->pdo->beginTransaction();
        $this->pdo->query("SELECT id FROM marketing_points_product WHERE id=$id FOR UPDATE");
        $workers = [];
        foreach ([$this->a, $this->b] as $member) {
            $proc = proc_open([PHP_BINARY,'-r',$script,$member,$id], [1=>['pipe','w'],2=>['redirect',1]], $pipes, dirname(__DIR__,2));
            $workers[] = [$proc,$pipes[1]];
        }
        usleep(500000);
        $this->pdo->commit();
        foreach ($workers as [$proc,$pipe]) {
            $results[] = stream_get_contents($pipe);
            fclose($pipe);
            proc_close($proc);
        }
        self::assertEqualsCanonicalizing(['ok','商品已下架或库存不足'], $results);
        self::assertSame(0, $this->products->detail($id)['stock']);
        self::assertSame(500, (int)$this->pdo->query("SELECT SUM(points) FROM wechat_member WHERE id IN ($this->a,$this->b)")->fetchColumn());
    }
}
