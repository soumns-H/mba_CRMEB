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
        return $this->store($kid, $dir, $registryFile, false);
    }

    public function provision(string $dir, string $registryFile): void
    {
        $result = $this->store('auto-' . bin2hex(random_bytes(12)), $dir, $registryFile, true);
        if ($result !== null) {
            error_log('[auth] 自动配置签名密钥，当前 kid=' . $result['kid']);
        }
    }

    private function store(string $kid, string $dir, string $registryFile, bool $automatic): ?array
    {
        if (preg_match(self::KID_PATTERN, $kid) !== 1) {
            throw new RuntimeException('kid 非法：仅允许 [a-z0-9._-]，长度 1–64');
        }

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建 keys 目录，请让站点 PHP 用户拥有该目录的写入权限');
        }
        $dir = rtrim($dir, '/\\');
        if ($automatic && (is_link($dir) || is_link($registryFile) || is_link($registryFile . '.lock')
            || realpath($dir) !== realpath(dirname($registryFile)) || basename($registryFile) !== 'registry.json')) {
            throw new RuntimeException('自动管理只允许本地 keys/registry.json');
        }
        if ($automatic) {
            try {
                Permissions::assertDirSecure($dir);
            } catch (RuntimeException) {
                Permissions::hardenDir($dir);
            }
        } else {
            Permissions::hardenDir($dir);
        }
        clearstatcache(true);
        Permissions::assertDirSecure($dir);

        $lock = $this->acquireLock($registryFile);
        try {
            clearstatcache(true);
            $registry = $this->readRegistry($registryFile);
            if ($automatic && !$this->needsSigningKey($dir, $registryFile, $registry)) {
                return null;
            }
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

    /** 已撤销、仅验签、损坏或来源不明的登记表都不允许开启签发。 */
    private function needsSigningKey(string $dir, string $file, array $registry): bool
    {
        if (!file_exists($file)) {
            $files = scandir($dir);
            if ($files === false || preg_grep('/\.pem$/i', $files)) {
                throw new RuntimeException('密钥目录已有 PEM 文件但缺少 registry.json，请恢复原登记文件');
            }
            return true;
        }
        if (!$registry['keys'] || !array_is_list($registry['keys'])) {
            throw new RuntimeException('密钥登记表为空或结构异常，已停止自动初始化');
        }
        $seen = [];
        $signer = null;
        foreach ($registry['keys'] as $item) {
            $kid = $item['kid'] ?? '';
            $status = $item['status'] ?? '';
            if (!is_string($kid) || !preg_match(self::KID_PATTERN, $kid) || isset($seen[$kid])
                || !in_array($status, ['signing', 'verify_only', 'revoked'], true)) {
                throw new RuntimeException('密钥登记条目异常，已停止自动初始化');
            }
            $seen[$kid] = true;
            if ($status === 'revoked') {
                continue;
            }
            $pub = $dir . '/' . $kid . '.pub.pem';
            if (($item['public_key'] ?? '') !== $kid . '.pub.pem' || is_link($pub) || !is_file($pub)) {
                throw new RuntimeException('请恢复登记的公钥：' . $kid);
            }
            $key = openssl_pkey_get_public((string) @file_get_contents($pub));
            $details = $key ? openssl_pkey_get_details($key) : false;
            if (!$details || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] !== 3072) {
                throw new RuntimeException('登记的公钥无效：' . $kid);
            }
            if ($status === 'signing') {
                if ($signer !== null || ($item['private_key'] ?? '') !== $kid . '.key.pem') {
                    throw new RuntimeException('签名密钥登记异常，已停止自动初始化');
                }
                $signer = $kid;
            }
        }
        if ($signer === null) {
            return false;
        }
        $path = $dir . '/' . $signer . '.key.pem';
        if (is_link($path) || (file_exists($path) && (!is_file($path) || (stat($path)['nlink'] ?? 0) !== 1))) {
            throw new RuntimeException('拒绝自动修改链接或非普通密钥文件');
        }
        if (is_file($path)) {
            if (!Permissions::isWindows() && !is_readable($path) && (fileperms($path) & 0077) === 0
                && !@chmod($path, 0600)) {
                // 旧文件仅属主可读，但属主不是实际的 PHP 用户。保留旧文件，使用新 kid。
                error_log('[auth] 签名私钥属主与站点用户不符，准备轮换 kid=' . $signer);
                return true;
            }
            clearstatcache(true, $path);
            try {
                Permissions::assertPrivateKeySecure($path);
            } catch (RuntimeException) {
                Permissions::hardenPrivateFile($path);
                clearstatcache(true, $path);
                Permissions::assertPrivateKeySecure($path);
            }
            if (is_readable($path)) {
                $handle = @fopen($path, 'rb');
                if (!$handle) {
                    throw new RuntimeException('私钥读取异常，已停止自动轮换，请检查站点文件系统');
                }
                fclose($handle);
                return false;
            }
        }
        // 不覆盖原文件。已有公钥降为仅验签，已签发的令牌可以正常过渡。
        error_log('[auth] 登记的签名私钥缺失或不可读，准备轮换 kid=' . $signer);
        return true;
    }

    /** @return resource */
    private function acquireLock(string $registryFile)
    {
        $lockFile = $registryFile . '.lock';
        $handle = @fopen($lockFile, 'c');
        if ($handle === false && is_file($lockFile) && !Permissions::isWindows()) {
            // 旧版部署可能由其他用户创建锁文件。Linux 本地 flock 可锁定只读句柄。
            $handle = @fopen($lockFile, 'r');
        }
        if ($handle === false) {
            throw new RuntimeException('无法锁定 keys 目录，请核对该目录的属主与 PHP 运行用户');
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
        $raw = @file_get_contents($registryFile);
        if ($raw === false) {
            throw new RuntimeException('密钥登记文件不可读，已停止自动初始化');
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
            throw new RuntimeException('Registry 结构非法，拒绝写入');
        }
        return $data;
    }

    /** @return array{0:string,1:string} */
    private function newRsa3072(): array
    {
        // 站点可能只允许读取项目目录。生成和导出共用随包发布的配置，不探测系统路径。
        $conf = dirname(__DIR__, 3) . '/config/auth-openssl.cnf';
        if (!is_file($conf) || !is_readable($conf)) {
            throw new RuntimeException('请确认后端 config/auth-openssl.cnf 已部署且站点用户可读');
        }
        $opts = [
            'config' => $conf,
            'private_key_bits' => 3072,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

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
