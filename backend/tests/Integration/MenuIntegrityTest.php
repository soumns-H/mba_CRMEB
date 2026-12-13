<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Service\MenuResolver;
use app\system\Service\MenuIntegrityService;

#[CoversNothing]
final class MenuIntegrityTest extends BaseTestCase
{
    use AuthTableSnapshot;

    private string $prefix;
    private ?array $rootBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->snapshotAuthTables();
        $this->clearAuthTables();
        $this->prefix = '/intg/' . bin2hex(random_bytes(3));
        $this->rootBackup = null;
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS trg_intg_block');
        $this->restoreSystemRoot();
        $this->pdo->exec("DELETE FROM sys_menu WHERE path LIKE '/intg/%'");
        $this->restoreAuthTables();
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

    /** 用测试根替换 id=1，并记录原行以便恢复 */
    private function replaceSystemRoot(string $path = '/system', int $parentId = 1): void
    {
        if ($this->rootBackup === null) {
            $row = $this->pdo->query('SELECT * FROM sys_menu WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            $this->rootBackup = $row === false ? [] : $row;
        }
        $this->pdo->exec('DELETE FROM sys_menu WHERE id=1');
        $this->pdo->prepare('INSERT INTO sys_menu (id,parent_id,type,name,path,component,icon,sort,permission_code,status,visible) VALUES (1,?,?,?,?,?,?,1,NULL,1,1)')
            ->execute([$parentId, 'directory', '系统管理', $path, '', '']);
    }

    private function restoreSystemRoot(): void
    {
        if ($this->rootBackup === null) {
            return;
        }
        $this->pdo->exec('DELETE FROM sys_menu WHERE id=1');
        if ($this->rootBackup !== []) {
            $row = $this->rootBackup;
            $this->pdo->prepare('INSERT INTO sys_menu (id,parent_id,type,name,path,component,icon,sort,permission_code,status,visible) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    $row['id'], $row['parent_id'], $row['type'], $row['name'], $row['path'], $row['component'],
                    $row['icon'], $row['sort'], $row['permission_code'], $row['status'], $row['visible'],
                ]);
        }
        $this->rootBackup = null;
    }

    private function removeSystemRoot(): void
    {
        if ($this->rootBackup === null) {
            $row = $this->pdo->query('SELECT * FROM sys_menu WHERE path="/system"')->fetch(PDO::FETCH_ASSOC);
            $this->rootBackup = $row === false ? [] : $row;
        }
        $this->pdo->exec('DELETE FROM sys_menu WHERE path="/system"');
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
        $id = $this->insert($this->prefix . '/self', 'directory', 0);
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$id} WHERE id={$id}");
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
        $this->replaceSystemRoot('/system', 1);
        $preview = $this->svc()->preview(1);
        $this->assertNotEmpty($preview['changes']);
        $this->assertSame('1', $preview['changes'][0]['menu_id']);
        $this->assertSame('1', $this->parentOf(1));
    }

    public function testRepairSystemRoot(): void
    {
        $this->replaceSystemRoot('/system', 1);
        $result = $this->svc()->repairSelfReference(1, 1);
        $this->assertTrue($result['changed']);
        $this->assertSame('0', $this->parentOf(1));
    }

    public function testAlreadyRepairedIsNotModified(): void
    {
        $this->replaceSystemRoot('/system', 0);
        $this->expectException(RuntimeException::class);
        $this->svc()->repairSelfReference(1, 1);
    }

    public function testWrongPathRejected(): void
    {
        $this->replaceSystemRoot($this->prefix . '/not-system', 1);
        try {
            $this->svc()->repairSelfReference(1, 1);
            $this->fail('非 /system 根节点必须拒绝');
        } catch (RuntimeException $e) {
            $this->assertSame('1', $this->parentOf(1));
        }
        $anomaly = $this->anomaliesFor(1);
        $this->assertContains('self_reference', array_column($anomaly, 'type'));
        $this->assertFalse($anomaly[0]['fixable']);
    }

    public function testNonIdOneSelfReferenceRejected(): void
    {
        $id = $this->insert($this->prefix . '/nonroot', 'directory', 0);
        $this->pdo->exec("UPDATE sys_menu SET parent_id={$id} WHERE id={$id}");
        $this->expectException(RuntimeException::class);
        $this->svc()->repairSelfReference($id, $id);
    }

    public function testConcurrentChangeRejected(): void
    {
        $this->replaceSystemRoot('/system', 1);
        $this->assertNotEmpty($this->svc()->preview(1)['changes']);
        $this->pdo->exec('UPDATE sys_menu SET parent_id=0 WHERE id=1');
        try {
            $this->svc()->repairSelfReference(1, 1);
            $this->fail('并发变化后必须拒绝修复');
        } catch (RuntimeException $e) {
            $this->assertSame('0', $this->parentOf(1));
        }
    }

    public function testFailureRollsBack(): void
    {
        $this->replaceSystemRoot('/system', 1);
        $this->pdo->exec("CREATE TRIGGER trg_intg_block BEFORE UPDATE ON sys_menu FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='blocked'");
        try {
            $this->svc()->repairSelfReference(1, 1);
            $this->fail('触发器阻断时必须失败');
        } catch (Throwable $e) {
            $this->assertSame('1', $this->parentOf(1));
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS trg_intg_block');
        }
    }

    public function testOtherMenusAndBindingsUnchanged(): void
    {
        $this->replaceSystemRoot('/system', 1);
        $other = $this->insert($this->prefix . '/other', 'directory', 0);
        $before = $this->pdo->query('SELECT id,parent_id FROM sys_menu ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $bindingsBefore = $this->pdo->query('SELECT role_id,menu_id FROM sys_role_menu ORDER BY role_id,menu_id')->fetchAll(PDO::FETCH_NUM);
        $this->svc()->repairSelfReference(1, 1);
        $after = $this->pdo->query('SELECT id,parent_id FROM sys_menu ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $bindingsAfter = $this->pdo->query('SELECT role_id,menu_id FROM sys_role_menu ORDER BY role_id,menu_id')->fetchAll(PDO::FETCH_NUM);

        unset($before[1], $after[1]);
        $this->assertSame($before, $after, '除根节点外不得修改其他 parent_id');
        $this->assertSame($bindingsBefore, $bindingsAfter, '角色菜单绑定不得变化');
        $this->assertSame('0', $this->parentOf($other));
    }

    public function testResolverWorksAfterRepair(): void
    {
        $this->replaceSystemRoot('/system', 1);
        $this->svc()->repairSelfReference(1, 1);
        $this->assertIsArray(app(MenuResolver::class)->treeFor(1));
        $this->assertSame([], $this->anomaliesFor(1));
    }

    public function testRootMissingIsAbnormal(): void
    {
        $this->removeSystemRoot();
        $report = $this->svc()->inspect();
        $types = array_column($report['anomalies'], 'type');
        $this->assertContains('root_missing', $types);
        $this->assertGreaterThan(0, $report['abnormal']);
        $this->assertSame([], $this->svc()->preview(1)['changes']);
    }

    public function testCommandExitNonZeroWhenRootMissing(): void
    {
        $this->removeSystemRoot();
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, 'think', 'menu:integrity', '--json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $this->assertNotSame(0, $code, '根缺失时命令必须非零退出：' . $out);
        $this->assertStringContainsString('root_missing', $out);
    }
}
