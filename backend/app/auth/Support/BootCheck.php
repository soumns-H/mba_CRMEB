<?php

namespace app\auth\Support;

use RuntimeException;

/** 启动自检：密钥目录与私钥权限必须满足 T04 §2.2.4（fail-closed）。 */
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
        $checked = 0;

        foreach ($data['keys'] as $item) {
            $status = (string) ($item['status'] ?? '');
            $priv = (string) ($item['private_key'] ?? '');
            if ($status === 'revoked' || $priv === '') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $priv;
            if (!is_file($path)) {
                throw new RuntimeException('私钥文件缺失：' . $priv);
            }
            Permissions::assertSecure($dir, $path);
            $checked++;
        }

        if ($checked === 0) {
            Permissions::assertSecure($dir, $dir . DIRECTORY_SEPARATOR . '.keep');
        }
    }
}
