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
    /**
     * @throws RuntimeException
     */
    public static function assertKeyPermissions(): void
    {
        $registryFile = (string) config('jwt.registry');
        if (!is_file($registryFile)) {
            return; // 尚未初始化密钥，不阻断启动
        }

        $data = json_decode((string) file_get_contents($registryFile), true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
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
                Permissions::assertPrivateKeySecure($dir . DIRECTORY_SEPARATOR . $priv);
                continue;
            }

            throw new RuntimeException('密钥状态非法：' . $status);
        }
    }
}
