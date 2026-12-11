<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Support\KeyStore;
use app\auth\Support\Permissions;

#[CoversNothing]
final class KeyStoreTest extends BaseTestCase
{
    private string $dir;
    private string $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $base = sys_get_temp_dir() . '/ms_keystore_' . bin2hex(random_bytes(6));
        $this->dir = $base . '/keys';
        $this->registry = $base . '/registry.json';
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree(dirname($this->dir));
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function entryCount(): int
    {
        $data = json_decode((string) @file_get_contents($this->registry), true);
        return is_array($data) ? count($data['keys'] ?? []) : 0;
    }

    public function testGeneratesRsa3072AndRegistersKey(): void
    {
        $result = (new KeyStore())->generate('2026-12-a', $this->dir, $this->registry);

        $this->assertFileExists($result['private']);
        $this->assertFileExists($result['public']);
        $this->assertSame(1, $this->entryCount());

        $pem = (string) file_get_contents($result['private']);
        $key = openssl_pkey_get_private($pem);
        $this->assertNotFalse($key);
        $this->assertSame(3072, openssl_pkey_get_details($key)['bits']);

        $data = json_decode((string) file_get_contents($this->registry), true);
        $this->assertSame('signing', $data['keys'][0]['status']);
        $this->assertSame('2026-12-a.key.pem', $data['keys'][0]['private_key']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', hash('sha256', (string) file_get_contents($result['private'])));
    }

    public function testRejectsInvalidKid(): void
    {
        $this->expectException(RuntimeException::class);
        (new KeyStore())->generate('../evil', $this->dir, $this->registry);
    }

    public function testRejectsDuplicateKid(): void
    {
        $store = new KeyStore();
        $store->generate('dup-kid', $this->dir, $this->registry);
        $before = $this->entryCount();

        try {
            $store->generate('dup-kid', $this->dir, $this->registry);
            $this->fail('重复 kid 必须被拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('已存在', $e->getMessage());
        }

        $this->assertSame($before, $this->entryCount(), 'Registry 不得新增条目');
    }

    public function testRefusesToOverwriteExistingKeyFile(): void
    {
        file_put_contents($this->dir . '/taken.key.pem', 'sentinel');
        $before = $this->entryCount();

        try {
            (new KeyStore())->generate('taken', $this->dir, $this->registry);
            $this->fail('已存在密钥文件时必须拒绝');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('拒绝覆盖', $e->getMessage());
        }

        $this->assertSame('sentinel', file_get_contents($this->dir . '/taken.key.pem'), '原文件不得被覆盖');
        $this->assertSame($before, $this->entryCount(), 'Registry 不得写入');
    }

    public function testDemotesPreviousSigningKey(): void
    {
        $store = new KeyStore();
        $store->generate('k1', $this->dir, $this->registry);
        $store->generate('k2', $this->dir, $this->registry);

        $data = json_decode((string) file_get_contents($this->registry), true);
        $this->assertSame('verify_only', $data['keys'][0]['status']);
        $this->assertSame('signing', $data['keys'][1]['status']);
    }

    public function testConcurrentSameKidOnlyOneSucceeds(): void
    {
        $runner = dirname(__DIR__, 2) . '/tests/Support/keygen_worker.php';
        $cmd = fn() => [PHP_BINARY, $runner, $this->dir, $this->registry, 'race-kid'];

        $a = proc_open($cmd(), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa, dirname(__DIR__, 2));
        $b = proc_open($cmd(), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb, dirname(__DIR__, 2));

        $outA = stream_get_contents($pa[1]) . stream_get_contents($pa[2]);
        $outB = stream_get_contents($pb[1]) . stream_get_contents($pb[2]);
        fclose($pa[1]); fclose($pa[2]); fclose($pb[1]); fclose($pb[2]);
        $codeA = proc_close($a);
        $codeB = proc_close($b);

        $success = (int) ($codeA === 0) + (int) ($codeB === 0);
        $this->assertSame(1, $success, "必须恰好一个成功（A={$codeA} B={$codeB}）\n{$outA}\n{$outB}");
        $this->assertSame(1, $this->entryCount(), 'Registry 只能有一条记录');
    }

    public function testConcurrentDifferentKidsKeepBothEntries(): void
    {
        $runner = dirname(__DIR__, 2) . '/tests/Support/keygen_worker.php';
        $spawn = function (string $kid) use ($runner): array {
            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, $runner, $this->dir, $this->registry, $kid],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );
            return [$proc, $pipes];
        };

        [$pa, $pipesA] = $spawn('kid-alpha');
        [$pb, $pipesB] = $spawn('kid-beta');

        $logs = '';
        foreach ([[$pa, $pipesA], [$pb, $pipesB]] as [$proc, $pipes]) {
            $logs .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }

        $data = json_decode((string) file_get_contents($this->registry), true);
        $kids = array_column($data['keys'] ?? [], 'kid');
        sort($kids);
        $this->assertSame(['kid-alpha', 'kid-beta'], $kids, '不同 kid 并发不得丢失记录');
        $signing = array_filter($data['keys'], fn ($k) => $k['status'] === 'signing');
        $this->assertCount(1, $signing, '只能有一条 signing');
    }

    public function testGeneratedKeysSatisfyPermissionPolicy(): void
    {
        $result = (new KeyStore())->generate('sec-kid', $this->dir, $this->registry);

        // 不抛异常即满足：POSIX 0700/0600；Windows ACL 无 Everyone/Users
        Permissions::assertSecure($this->dir, $result['private']);
        $this->assertTrue(true);
    }

    public function testWidePermissionsAreRejected(): void
    {
        $dir = $this->dir;
        if (DIRECTORY_SEPARATOR === '\\') {
            exec('icacls ' . escapeshellarg($dir) . ' /grant ' . escapeshellarg('Everyone:(OI)(CI)R') . ' 2>&1', $o, $c);
            if ($c !== 0) {
                $this->markTestSkipped('当前环境无法设置宽 ACL：' . implode(' | ', $o));
            }
        } else {
            chmod($dir, 0777);
        }

        $key = $dir . '/probe.key.pem';
        file_put_contents($key, 'sentinel');

        $this->expectException(RuntimeException::class);
        Permissions::assertSecure($dir, $key);
    }
}
