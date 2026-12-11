<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\auth\Support\BootCheck;
use app\auth\Support\KeyRegistry;

#[CoversNothing]
final class BootCheckTest extends BaseTestCase
{
    private string $dir;
    private string $registry;
    private string $oldKeyDir;
    private string $oldRegistry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldKeyDir = (string) config('jwt.key_dir');
        $this->oldRegistry = (string) config('jwt.registry');

        $base = sys_get_temp_dir() . '/ms_boot_' . bin2hex(random_bytes(6));
        $this->dir = $base . '/keys';
        $this->registry = $base . '/registry.json';
        mkdir($this->dir, 0700, true);
        \app\auth\Support\Permissions::hardenDir($this->dir);

        app('config')->set(['jwt' => array_merge((array) config('jwt'), [
            'key_dir'  => $this->dir,
            'registry' => $this->registry,
        ])]);
    }

    protected function tearDown(): void
    {
        app('config')->set(['jwt' => array_merge((array) config('jwt'), [
            'key_dir'  => $this->oldKeyDir,
            'registry' => $this->oldRegistry,
        ])]);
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

    private function writeRegistry(array $keys): void
    {
        file_put_contents($this->registry, json_encode(['keys' => $keys], JSON_PRETTY_PRINT));
    }

    /** 生成一对 RSA 3072，返回 [privatePem, publicPem] */
    private function keypair(): array
    {
        $conf = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
        $opts = ['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        if (is_file($conf)) {
            $opts['config'] = $conf;
        }
        $res = openssl_pkey_new($opts);
        openssl_pkey_export($res, $private, null, $opts);
        $public = (string) openssl_pkey_get_details($res)['key'];
        return [$private, $public];
    }

    public function testAllRevokedStartsWithNoPemFiles(): void
    {
        $this->writeRegistry([
            ['kid' => 'old-a', 'status' => 'revoked', 'public_key' => 'old-a.pub.pem', 'private_key' => 'old-a.key.pem'],
        ]);

        // 目录合规、文件全不存在，也应正常启动
        BootCheck::assertKeyPermissions();
        $this->assertTrue(true);

        // 撤销密钥不可用于验签
        $registry = new KeyRegistry();
        $this->assertNull($registry->publicKey('old-a'));
        $this->assertNull($registry->signing());
    }

    public function testVerifyOnlyWithoutPrivateKeyStartsAndVerifies(): void
    {
        [, $public] = $this->keypair();
        file_put_contents($this->dir . '/vo.pub.pem', $public);
        $this->writeRegistry([
            ['kid' => 'vo', 'status' => 'verify_only', 'public_key' => 'vo.pub.pem', 'private_key' => ''],
        ]);

        BootCheck::assertKeyPermissions();

        $registry = new KeyRegistry();
        $this->assertNotNull($registry->publicKey('vo'), 'verify_only 公钥应可加载');
        $this->assertNull($registry->signing(), '无 signing 密钥时 signing() 必须为 null');
    }

    public function testSigningWithoutPrivateKeyFailsClosed(): void
    {
        $this->writeRegistry([
            ['kid' => 'sg', 'status' => 'signing', 'public_key' => 'sg.pub.pem', 'private_key' => 'sg.key.pem'],
        ]);

        $this->expectException(RuntimeException::class);
        BootCheck::assertKeyPermissions();
    }
}
