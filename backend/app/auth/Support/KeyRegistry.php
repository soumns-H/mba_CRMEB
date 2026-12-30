<?php

namespace app\auth\Support;

use app\support\ApiException;
use app\support\ErrorCode;

/**
 * 本地受信任 Key Registry：kid → 密钥材料。
 * 规则（T04 §2.2.4）：路径必须在 key_dir 内；非 revoked 必须存在且 RSA 3072；
 * 允许全部 revoked（紧急停用）；按内容摘要缓存，变更即重载。
 */
final class KeyRegistry
{
    private static ?string $digest = null;
    /** @var array<string, array{status:string, public:?string, private:?string}> */
    private static array $keys = [];

    /**
     * @return array<string, array{status:string, public:?string, private:?string}>
     */
    public function all(): array
    {
        $file = (string) config('jwt.registry');
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            throw new ApiException(
                ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE,
                '密钥 Registry 不可用',
                503
            );
        }

        $digest = hash('sha256', $file . "\0" . config('jwt.key_dir') . "\0" . $raw);
        if (self::$digest === $digest && self::$keys !== []) {
            return self::$keys;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys']) || $data['keys'] === []) {
            throw $this->bad('密钥 Registry 结构非法');
        }

        $dir = rtrim((string) config('jwt.key_dir'), '/\\');
        $dirReal = realpath($dir);
        if ($dirReal === false) {
            throw $this->bad('密钥目录不存在');
        }

        $keys = [];
        foreach ($data['keys'] as $item) {
            if (!is_array($item)) {
                throw $this->bad('Registry 条目非法');
            }
            $kid = (string) ($item['kid'] ?? '');
            $status = (string) ($item['status'] ?? '');
            if ($kid === '' || isset($keys[$kid])) {
                throw $this->bad('Registry kid 缺失或重复');
            }
            if (!in_array($status, ['signing', 'verify_only', 'revoked'], true)) {
                throw $this->bad('Registry 密钥状态非法：' . $status);
            }

            $entry = ['status' => $status, 'public' => null, 'private' => null];
            if ($status !== 'revoked') {
                $pubPath = $this->resolve($dirReal, (string) ($item['public_key'] ?? ''));
                $pub = @file_get_contents($pubPath);
                if ($pub === false) {
                    throw $this->bad('公钥文件缺失：' . $kid);
                }
                $entry['public'] = $pub;
                $bits = $this->bits($pub, false);
                if ($bits !== 3072) {
                    throw $this->bad('公钥位数必须为 3072：' . $kid);
                }

                if ($status === 'signing') {
                    $privPath = $this->resolve($dirReal, (string) ($item['private_key'] ?? ''));
                    $priv = @file_get_contents($privPath);
                    if ($priv === false) {
                        throw $this->bad('签名私钥不可读，请检查文件属主及 PHP 运行用户：' . $kid);
                    }
                    $entry['private'] = $priv;
                    if ($this->bits($priv, true) !== 3072) {
                        throw $this->bad('私钥位数必须为 3072：' . $kid);
                    }
                }
            }

            $keys[$kid] = $entry;
        }

        self::$digest = $digest;
        self::$keys = $keys;
        return $keys;
    }

    /** 当前用于签发的签名密钥；无则 null。 */
    public function signing(): ?array
    {
        foreach ($this->all() as $kid => $key) {
            if ($key['status'] === 'signing') {
                return ['kid' => $kid] + $key;
            }
        }
        return null;
    }

    public function publicKey(string $kid): ?string
    {
        $keys = $this->all();
        return $keys[$kid]['public'] ?? null;
    }

    public function privateKey(string $kid): ?string
    {
        $keys = $this->all();
        return $keys[$kid]['private'] ?? null;
    }

    public function statusOf(string $kid): ?string
    {
        $keys = $this->all();
        return $keys[$kid]['status'] ?? null;
    }

    private function resolve(string $dirReal, string $relative): string
    {
        if ($relative === '') {
            throw $this->bad('密钥路径为空');
        }
        $candidate = realpath($dirReal . DIRECTORY_SEPARATOR . $relative);
        if ($candidate === false || !str_starts_with($candidate, $dirReal . DIRECTORY_SEPARATOR)) {
            throw $this->bad('密钥路径越界：' . $relative);
        }
        return $candidate;
    }

    private function bits(string $pem, bool $private): int
    {
        $res = $private ? openssl_pkey_get_private($pem) : openssl_pkey_get_public($pem);
        if ($res === false) {
            throw $this->bad('密钥无法解析');
        }
        $details = openssl_pkey_get_details($res);
        return (int) ($details['bits'] ?? 0);
    }

    private function bad(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, $message, 503);
    }
}
