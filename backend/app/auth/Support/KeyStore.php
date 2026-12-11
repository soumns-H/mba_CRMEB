<?php

namespace app\auth\Support;

use RuntimeException;

/**
 * 密钥生成与 Registry 安全写入（R4 / R4.1）。
 *
 * 约束：
 *  - kid 白名单；拒绝重复 kid；拒绝覆盖已有密钥文件（O_EXCL）
 *  - 跨进程互斥（flock），不同 kid 并发生成不丢失 Registry 记录
 *  - 完整写入校验（短写即失败）
 *  - 私钥创建后立即收紧权限（POSIX 0600 / Windows ACL），目录 0700
 *  - Registry 临时文件 + rename 原子替换；失败清理半成品
 */
final class KeyStore
{
    public const KID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

    /**
     * @return array{kid:string, private:string, public:string, registry:string}
     */
    public function generate(string $kid, string $dir, string $registryFile): array
    {
        if (preg_match(self::KID_PATTERN, $kid) !== 1) {
            throw new RuntimeException('kid 非法：仅允许 [a-z0-9._-]，长度 1–64');
        }

        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建密钥目录');
        }
        $dir = rtrim($dir, '/\\');
        Permissions::hardenDir($dir);

        $lock = $this->acquireLock($registryFile);
        try {
            $registry = $this->readRegistry($registryFile);
            foreach ($registry['keys'] as $item) {
                if ((string) ($item['kid'] ?? '') === $kid) {
                    throw new RuntimeException('kid 已存在：' . $kid);
                }
            }

            $privPath = $dir . '/' . $kid . '.key.pem';
            $pubPath = $dir . '/' . $kid . '.pub.pem';
            if (file_exists($privPath) || file_exists($pubPath)) {
                throw new RuntimeException('密钥文件已存在，拒绝覆盖：' . $kid);
            }

            $created = [];
            $tmp = null;
            try {
                [$private, $public] = $this->newRsa3072();

                $this->writeExclusive($privPath, $private, true);
                $created[] = $privPath;
                $this->writeExclusive($pubPath, $public, false);
                $created[] = $pubPath;

                // 权限检查必须在 Registry 替换之前；失败则走清理分支
                Permissions::assertDirSecure($dir);
                Permissions::assertPrivateKeySecure($privPath);

                foreach ($registry['keys'] as $i => $item) {
                    if (($item['status'] ?? '') === 'signing') {
                        $registry['keys'][$i]['status'] = 'verify_only';
                    }
                }
                $registry['keys'][] = [
                    'kid'         => $kid,
                    'status'      => 'signing',
                    'public_key'  => $kid . '.pub.pem',
                    'private_key' => $kid . '.key.pem',
                    'bits'        => 3072,
                    'not_before'  => gmdate('Y-m-d\TH:i:s\Z'),
                    'not_after'   => gmdate('Y-m-d\TH:i:s\Z', time() + 15552000),
                ];

                $json = json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($json === false) {
                    throw new RuntimeException('Registry 序列化失败');
                }

                $tmp = tempnam(dirname($registryFile), '.registry.');
                if ($tmp === false) {
                    throw new RuntimeException('无法创建临时 Registry 文件');
                }
                $this->writeAll($tmp, $json, 'Registry');
                if (!rename($tmp, $registryFile)) {
                    throw new RuntimeException('Registry 原子替换失败');
                }
                $tmp = null;
                @chmod($registryFile, 0644);
            } catch (\Throwable $e) {
                foreach ($created as $file) {
                    @unlink($file);
                }
                if ($tmp !== null) {
                    @unlink($tmp);
                }
                throw $e;
            }

            return ['kid' => $kid, 'private' => $privPath, 'public' => $pubPath, 'registry' => $registryFile];
        } finally {
            $this->releaseLock($lock);
        }
    }

    /** @return resource */
    private function acquireLock(string $registryFile)
    {
        $lockFile = $registryFile . '.lock';
        $handle = @fopen($lockFile, 'c');
        if ($handle === false) {
            throw new RuntimeException('无法创建密钥锁文件');
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new RuntimeException('无法获得密钥锁');
        }
        return $handle;
    }

    /** @param resource $handle */
    private function releaseLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** @return array{keys: array<int, array<string,mixed>>} */
    private function readRegistry(string $registryFile): array
    {
        clearstatcache(true, $registryFile);
        if (!is_file($registryFile)) {
            return ['keys' => []];
        }
        $raw = (string) file_get_contents($registryFile);
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
            throw new RuntimeException('Registry 结构非法，拒绝写入');
        }
        return $data;
    }

    /** @return array{0:string,1:string} */
    private function newRsa3072(): array
    {
        $conf = (string) (getenv('OPENSSL_CONF') ?: '');
        if ($conf === '' || !is_file($conf)) {
            $guess = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras'
                . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
            if (is_file($guess)) {
                $conf = $guess;
            }
        }
        $opts = ['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        if ($conf !== '' && is_file($conf)) {
            $opts['config'] = $conf;
        }

        $res = openssl_pkey_new($opts);
        if ($res === false || !openssl_pkey_export($res, $private, null, $opts)) {
            throw new RuntimeException('RSA 3072 密钥生成失败');
        }
        $public = (string) openssl_pkey_get_details($res)['key'];

        $check = openssl_pkey_get_private($private);
        if ($check === false || (int) (openssl_pkey_get_details($check)['bits'] ?? 0) !== 3072) {
            throw new RuntimeException('生成的私钥不是 3072 位');
        }

        return [$private, $public];
    }

    private function writeExclusive(string $path, string $content, bool $private): void
    {
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('文件已存在或无法创建：' . basename($path));
        }

        try {
            // 创建后、写入内容前立即收紧权限
            Permissions::hardenPrivateFile($path);
            $this->writeHandle($handle, $content, basename($path));
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($path);
            throw $e;
        }

        fclose($handle);
        @chmod($path, $private ? 0600 : 0644);
    }

    private function writeAll(string $path, string $content, string $label): void
    {
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException($label . ' 无法打开写入');
        }
        try {
            $this->writeHandle($handle, $content, $label);
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($path);
            throw $e;
        }
        fclose($handle);
    }

    /** @param resource $handle */
    private function writeHandle($handle, string $content, string $label): void
    {
        $len = strlen($content);
        $written = 0;
        while ($written < $len) {
            $n = fwrite($handle, substr($content, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException($label . ' 写入失败（短写）');
            }
            $written += $n;
        }
        if (fflush($handle) === false || $written !== $len) {
            throw new RuntimeException($label . ' 写入不完整');
        }
    }
}
