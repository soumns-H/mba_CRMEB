<?php
declare(strict_types=1);

use app\auth\Support\BootCheck;
use app\auth\Support\JwtIssuer;
use app\auth\Support\JwtVerifier;
use app\auth\Support\KeyRegistry;
use app\auth\Support\KeyStore;
use app\auth\Support\Permissions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ManagedKeysTest extends TestCase
{
    private string $dir;
    private string $registry;
    private array $old;

    protected function setUp(): void
    {
        $this->old = config('jwt');
        $this->dir = sys_get_temp_dir() . '/managed-keys-' . bin2hex(random_bytes(10));
        $this->registry = $this->dir . '/registry.json';
        app('config')->set(['key_dir'=>$this->dir, 'registry'=>$this->registry], 'jwt');
    }

    protected function tearDown(): void
    {
        app('config')->set(['jwt'=>$this->old]);
        if (is_dir($this->dir)) {
            foreach (new FilesystemIterator($this->dir) as $file) {
                unlink($file->getPathname());
            }
            rmdir($this->dir);
        }
    }

    private function entries(): array
    {
        return json_decode(file_get_contents($this->registry), true, 512, JSON_THROW_ON_ERROR)['keys'];
    }

    public function testFreshInstallAndRepeatDeployment(): void
    {
        BootCheck::prepareManagedKeys();
        $key = $this->entries()[0];
        $path = $this->dir . '/' . $key['private_key'];
        Permissions::assertSecure($this->dir, $path);
        $hash = hash_file('sha256', $path);
        if (!Permissions::isWindows()) {
            chmod($this->dir, 0755);
            chmod($path, 0700);
            clearstatcache();
        }
        BootCheck::prepareManagedKeys();
        Permissions::assertSecure($this->dir, $path);
        self::assertSame([$key], $this->entries());
        self::assertSame($hash, hash_file('sha256', $path));
    }

    public function testMissingSigningKeyRotatesAndExistingSessionsStillVerify(): void
    {
        (new KeyStore())->generate('2026-12-a', $this->dir, $this->registry);
        $sid = str_repeat('A', 26);
        $old = app(JwtIssuer::class)->issue(33, $sid)['access_token'];
        unlink($this->dir . '/2026-12-a.key.pem');
        BootCheck::prepareManagedKeys();
        BootCheck::prepareManagedKeys();
        self::assertSame(['verify_only','signing'], array_column($this->entries(), 'status'));
        self::assertSame($sid, app(JwtVerifier::class)->verify($old)['sid']);
        $new = app(JwtIssuer::class)->issue(33, $sid)['access_token'];
        self::assertSame($sid, app(JwtVerifier::class)->verify($new)['sid']);
    }

    public function testRevocationAndVerifyOnlyArePreserved(): void
    {
        BootCheck::prepareManagedKeys();
        $key = $this->entries()[0];
        unlink($this->dir . '/' . $key['private_key']);
        foreach (['verify_only', 'revoked'] as $status) {
            $key['status'] = $status;
            file_put_contents($this->registry, json_encode(['keys'=>[$key]]));
            BootCheck::prepareManagedKeys();
            self::assertNull((new KeyRegistry())->signing());
            self::assertSame([$key], $this->entries());
        }
    }

    public function testBadRegistryIsNotOverwritten(): void
    {
        mkdir($this->dir, 0700);
        file_put_contents($this->registry, '{');
        try {
            BootCheck::prepareManagedKeys();
            self::fail('不应接受损坏的登记表');
        } catch (RuntimeException $error) {
            self::assertSame('{', file_get_contents($this->registry));
            self::assertStringContainsString('Registry', $error->getMessage());
        }
    }

    public function testOrphanedPemIsNotOverwritten(): void
    {
        mkdir($this->dir, 0700);
        file_put_contents($this->dir . '/orphan.key.pem', 'orphan');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('恢复原登记文件');
        BootCheck::prepareManagedKeys();
    }

    public function testConcurrentWorkersInitializeOnce(): void
    {
        $workers = [];
        for ($i = 0; $i < 3; ++$i) {
            $pipes = [];
            $p = proc_open([PHP_BINARY, '-r',
                'require "vendor/autoload.php"; (new \app\auth\Support\KeyStore())->provision($argv[1], $argv[2]);',
                $this->dir, $this->registry], [2=>['pipe','w']], $pipes, dirname(__DIR__, 2));
            $workers[] = [$p, $pipes[2]];
        }
        foreach ($workers as [$process, $stderr]) {
            $msg = stream_get_contents($stderr);
            fclose($stderr);
            self::assertSame(0, proc_close($process), $msg);
        }
        self::assertCount(1, $this->entries());
        self::assertCount(1, glob($this->dir . '/*.key.pem'));
    }
}
