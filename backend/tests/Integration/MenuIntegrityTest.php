<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\MenuResolver;
use app\system\Service\MenuIntegrityService;

#[CoversNothing]
final class MenuIntegrityTest extends BaseTestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = '/intg/' . bin2hex(random_bytes(3));
        $this->pdo->exec("DELETE FROM sys_menu WHERE path LIKE '/intg/%'");
    }

    protected function tearDown(): void
    {
        $this->pdo->exec("DROP TRIGGER IF EXISTS trg_intg_block");
        $this->pdo->exec("DELETE FROM sys_menu WHERE path LIKE '/intg/%'");
        parent::tearDown();
    }

    private function svc(): MenuIntegrityService
    {
        return app(MenuIntegrityService::class);
    }

    private function insert(string $path, string $type, int $parentId, string $name = 'T'): int
    {
        $this->pdo->prepare('INSERT INTO sys_menu (parent_id,type,name,path,component,icon,sort,status,visible) VALUES (?,?,?,?,?,?,1,1,1)')
            ->execute([$parentId, $type, $name, $path, $type === 'menu' ? 'system/users' : '', '']);
        return (int) $this->pdo->lastInsertId();
    }

    private function selfRefRoot(): int
    {
        $id = $this->insert($this->prefix . '/root', 'directory', 0);
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$id} WHERE id={$id}");
        return $id;
    }

    private function anomaliesFor(int $id): array
    {
        return array_values(array_filter(
            $this->svc()->inspect()['anomalies'],
            fn (array $a): bool => $a['menu_id'] === (string) $id
        ));
    }

    private function parentOf(int $id): string
    {
        return (string) $this->pdo->query("SELECT parent_id FROM sys_menu WHERE id={$id}")->fetchColumn();
    }

    public function testDetectsSelfReference(): void
    {
        $id = $this->selfRefRoot();
        $this->assertContains('self_reference', array_column($this->anomaliesFor($id), 'type'));
    }

    public function testDetectsOrphan(): void
    {
        $id = $this->insert($this->prefix . '/orphan', 'directory', 999999);
        $this->assertContains('orphan', array_column($this->anomaliesFor($id), 'type'));
    }

    public function testDetectsTwoNodeCycle(): void
    {
        $a = $this->insert($this->prefix . '/a', 'directory', 0);
        $b = $this->insert($this->prefix . '/b', 'directory', $a);
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$b} WHERE id={$a}");
        $types = array_unique(array_merge(
            array_column($this->anomaliesFor($a), 'type'),
            array_column($this->anomaliesFor($b), 'type')
        ));
        $this->assertContains('cycle', $types);
    }

    public function testDetectsMultiNodeCycle(): void
    {
        $a = $this->insert($this->prefix . '/c1', 'directory', 0);
        $b = $this->insert($this->prefix . '/c2', 'directory', $a);
        $c = $this->insert($this->prefix . '/c3', 'directory', $b);
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$c} WHERE id={$a}");
        $this->assertContains('cycle', array_column($this->anomaliesFor($a), 'type'));
        $this->assertContains('cycle', array_column($this->anomaliesFor($b), 'type'));
    }

    public function testDetectsDepthExceeded(): void
    {
        $d1 = $this->insert($this->prefix . '/d1', 'directory', 0);
        $d2 = $this->insert($this->prefix . '/d2', 'directory', $d1);
        $d3 = $this->insert($this->prefix . '/d3', 'directory', $d2);
        $d4 = $this->insert($this->prefix . '/d4', 'directory', $d3);
        $this->assertContains('depth_exceeded', array_column($this->anomaliesFor($d4), 'type'));
    }

    public function testNormalTreeNotReported(): void
    {
        $d1 = $this->insert($this->prefix . '/ok', 'directory', 0);
        $d2 = $this->insert($this->prefix . '/ok/child', 'directory', $d1);
        $m = $this->insert($this->prefix . '/ok/child/page', 'menu', $d2);
        foreach ([$d1, $d2, $m] as $id) {
            $this->assertSame([], $this->anomaliesFor($id));
        }
    }

    public function testPreviewDoesNotWriteAndShowsFix(): void
    {
        $id = $this->selfRefRoot();
        $preview = $this->svc()->preview($id);
        $this->assertNotEmpty($preview['changes']);
        $this->assertSame((string) $id, $preview['changes'][0]['menu_id']);
        $this->assertSame((string) $id, $this->parentOf($id));
    }

    public function testRepairSelfReferencedRoot(): void
    {
        $id = $this->selfRefRoot();
        $result = $this->svc()->repairSelfReference($id, $id);
        $this->assertTrue($result['changed']);
        $this->assertSame('0', $this->parentOf($id));
    }

    public function testAlreadyRepairedIsNotModified(): void
    {
        $id = $this->selfRefRoot();
        $this->svc()->repairSelfReference($id, $id);
        $this->expectException(RuntimeException::class);
        $this->svc()->repairSelfReference($id, $id);
    }

    public function testConcurrentChangeRejected(): void
    {
        $id = $this->selfRefRoot();
        $this->assertNotEmpty($this->svc()->preview($id)['changes']);
        $this->pdo->exec("UPDATE sys_menu SET parent_id=0 WHERE id={$id}");
        try {
            $this->svc()->repairSelfReference($id, $id);
            $this->fail('并发变化后必须拒绝修复');
        } catch (RuntimeException $e) {
            $this->assertSame('0', $this->parentOf($id));
        }
    }

    public function testFailureRollsBack(): void
    {
        $id = $this->selfRefRoot();
        $this->pdo->exec("CREATE TRIGGER trg_intg_block BEFORE UPDATE ON sys_menu FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            $this->svc()->repairSelfReference($id, $id);
            $this->fail('触发器阻断时必须失败');
        } catch (Throwable $e) {
            $this->assertSame((string) $id, $this->parentOf($id));
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_intg_block');
        }
    }

    public function testOtherMenusAndBindingsUnchanged(): void
    {
        $id = $this->selfRefRoot();
        $other = $this->insert($this->prefix . '/other', 'directory', 0);
        $before = $this->pdo->query('SELECT id,parent_id FROM sys_menu ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $bindingsBefore = $this->pdo->query('SELECT role_id,menu_id FROM sys_role_menu ORDER BY role_id,menu_id')->fetchAll(PDO::FETCH_NUM);
        $this->svc()->repairSelfReference($id, $id);
        $after = $this->pdo->query('SELECT id,parent_id FROM sys_menu ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $bindingsAfter = $this->pdo->query('SELECT role_id,menu_id FROM sys_role_menu ORDER BY role_id,menu_id')->fetchAll(PDO::FETCH_NUM);

        unset($before[$id], $after[$id]);
        $this->assertSame($before, $after, '除目标根节点外不得修改其他 parent_id');
        $this->assertSame($bindingsBefore, $bindingsAfter, '角色菜单绑定不得变化');
        $this->assertSame('0', $this->parentOf($other));
    }

    public function testResolverWorksAfterRepair(): void
    {
        $id = $this->selfRefRoot();
        $this->svc()->repairSelfReference($id, $id);
        $this->assertIsArray(app(MenuResolver::class)->treeFor(1));
        $this->assertSame([], $this->anomaliesFor($id));
    }
}
