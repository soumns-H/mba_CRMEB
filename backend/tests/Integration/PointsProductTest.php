<?php
declare(strict_types=1);

use app\auth\Support\AuditContext;
use app\support\ApiException;
use app\system\Service\PointsProductService;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class PointsProductTest extends BaseTestCase
{
    private function rejects(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('操作本应被拒绝');
        } catch (ApiException $e) {
            $this->assertSame($status, $e->getHttpStatus(), $e->getMessage());
        }
    }

    public function testProductLifecycle(): void
    {
        $actor = $this->createUser('tu_product_actor', 'Qa-Test-Pass-2026!');
        app()->instance(AuditContext::class, new AuditContext('product-test', '127.0.0.1', 'phpunit'));
        $service = app(PointsProductService::class);
        $name = 'test_product_' . bin2hex(random_bytes(6));
        $input = ['name' => $name, 'stock' => 0, 'points' => 200, 'status' => 1];
        try {
            foreach ([['name'=>' '], ['points'=>0], ['stock'=>-1], ['image_url'=>'javascript:void(0)']] as $bad) {
                $this->rejects(422, fn () => $service->create($actor, $bad + $input));
            }
            $row = $service->create($actor, $input);
            $id = $row['id'];
            $this->assertSame(0, $row['status']);
            $this->rejects(409, fn () => $service->update($actor, $id, ['status'=>1,'revision'=>1], true));
            $updated = $service->update($actor, $id, ['stock'=>3,'points'=>120,'status'=>1,'revision'=>1]);
            $this->assertSame(0, $updated['status']);
            $this->assertSame(120, $updated['points']);
            $this->rejects(409, fn () => $service->update($actor, $id, ['revision'=>1]));
            $service->update($actor, $id, ['status'=>1,'revision'=>2], true);
            $catalog = $service->catalog(['status'=>0]);
            $this->assertContains($id, array_column($catalog['list'], 'id'));
            $this->assertArrayNotHasKey('revision', $catalog['list'][0]);
            $this->assertSame($id, $service->search(['keyword'=>$name,'status'=>'1'])['list'][0]['id']);
            $this->rejects(409, fn () => $service->delete($actor, $id));
            $this->rejects(409, fn () => $service->update($actor, $id, ['stock'=>0,'revision'=>3]));
            $service->update($actor, $id, ['status'=>0,'revision'=>3], true);
            $this->assertNotContains($id, array_column($service->catalog([])['list'], 'id'));
            $service->delete($actor, $id);
            $this->assertSame(0, $service->search(['keyword'=>$name])['total']);
            $this->rejects(404, fn () => $service->detail($id));
            $this->assertSame(5, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE target_type='points_product'")->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM marketing_points_product WHERE name=?')->execute([$name]);
        }
    }
}
