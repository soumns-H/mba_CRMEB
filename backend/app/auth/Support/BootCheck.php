<?php

namespace app\auth\Support;

use RuntimeException;

/**
 * 启动自检：目录与私钥权限（T04 §2.2.4，fail-closed）。
 *
 * 规则：
 *  - 目录权限始终校验（0700 / ACL）。
 *  - signing 密钥：私钥必须存在且权限合规。
 *  - verify_only 密钥：只要求公钥存在，不要求私钥。
 *  - 全部 revoked：只校验目录，不要求任何 PEM 文件。
 */
final class BootCheck
{
    /** 仅供单机默认目录。正常请求无写操作，后续请求只需检查权限。 */
    public static function prepareManagedKeys(): void
    {
        $dir = (string) config('jwt.key_dir');
        $file = (string) config('jwt.registry');
        if (is_link($dir) || is_link($file)) {
            throw new RuntimeException('自动管理密钥不支持符号链接，请使用独立目录');
        }
        if (is_file($file)) {
            try {
                self::assertKeyPermissions();
                return;
            } catch (RuntimeException) {
                // 目录、文件权限或登记的签名私钥需要检查，在锁内重读最新状态。
            }
        }
        (new KeyStore())->provision($dir, $file);
        self::assertKeyPermissions();
    }

    /**
     * @throws RuntimeException
     */
    public static function assertKeyPermissions(): void
    {
        $registryFile = (string) config('jwt.registry');
        if (!is_file($registryFile)) {
            return; // 尚未初始化密钥，不阻断启动
        }

        $raw = @file_get_contents($registryFile);
        if ($raw === false) {
            throw new RuntimeException('无法读取密钥登记文件，请核对 keys 目录属主');
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['keys']) || !is_array($data['keys'])) {
            throw new RuntimeException('密钥 Registry 结构非法');
        }

        $dir = rtrim((string) config('jwt.key_dir'), '/\\');
        Permissions::assertDirSecure($dir);

        foreach ($data['keys'] as $item) {
            $status = (string) ($item['status'] ?? '');

            if ($status === 'revoked') {
                continue;
            }

            if ($status === 'verify_only') {
                $pub = (string) ($item['public_key'] ?? '');
                if ($pub === '' || !is_file($dir . DIRECTORY_SEPARATOR . $pub)) {
                    throw new RuntimeException('verify_only 公钥文件缺失：' . $pub);
                }
                continue;
            }

            if ($status === 'signing') {
                $priv = (string) ($item['private_key'] ?? '');
                if ($priv === '' || !is_file($dir . DIRECTORY_SEPARATOR . $priv)) {
                    throw new RuntimeException('signing 私钥文件缺失：' . $priv);
                }
                $path = $dir . DIRECTORY_SEPARATOR . $priv;
                Permissions::assertPrivateKeySecure($path);
                if (!is_readable($path) || !($handle = @fopen($path, 'rb'))) {
                    throw new RuntimeException('签名私钥不可读，请核对 PHP 运行用户与文件属主');
                }
                fclose($handle);
                continue;
            }

            throw new RuntimeException('密钥状态非法：' . $status);
        }
    }
}
