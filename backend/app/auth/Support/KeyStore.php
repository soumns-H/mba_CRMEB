<?php

namespace app\auth\Support;

use RuntimeException;

/**
 * 密钥生成与 Registry 安全写入（R4）。
 *
 * 约束：
 *  - kid 白名单：小写字母/数字开头，仅 [a-z0-9._-]，长度 ≤64
 *  - 拒绝重复 kid；拒绝覆盖已存在的密钥文件（O_EXCL）
 *  - Registry 使用临时文件 + rename 原子替换
 *  - 任一步失败：删除已创建的密钥文件与临时文件，不留半成品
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
            $this->writeExclusive($privPath, $private, 0600);
            $created[] = $privPath;
            $this->writeExclusive($pubPath, $public, 0644);
            $created[] = $pubPath;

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

            $tmp = tempnam(dirname($registryFile), '.registry.');
            if ($tmp === false) {
                throw new RuntimeException('无法创建临时 Registry 文件');
            }
            $json = json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false || file_put_contents($tmp, $json) === false) {
                throw new RuntimeException('Registry 写入失败');
            }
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
    }

    /** @return array{keys: array<int, array<string,mixed>>} */
    private function readRegistry(string $registryFile): array
    {
        if (!is_file($registryFile)) {
            return ['keys' => []];
        }
        $data = json_decode((string) file_get_contents($registryFile), true);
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

    private function writeExclusive(string $path, string $content, int $mode): void
    {
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('文件已存在或无法创建：' . basename($path));
        }
        try {
            if (fwrite($handle, $content) === false) {
                throw new RuntimeException('写入失败：' . basename($path));
            }
        } finally {
            fclose($handle);
        }
        @chmod($path, $mode);
    }
}
