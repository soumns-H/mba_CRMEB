<?php

namespace app\auth\Support;

use RuntimeException;

/**
 * 权限声明目录（唯一来源）。
 * 权限码：^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2}$
 * module 必须等于权限码首段。
 */
final class PermissionCatalog
{
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2}$/';

    /**
     * @return array<int, array{code:string, name:string, module:string}>
     */
    public static function all(): array
    {
        $raw = config('permissions.codes');
        if (!is_array($raw) || $raw === []) {
            throw new RuntimeException('权限目录为空，拒绝同步');
        }

        $result = [];
        $seen = [];
        foreach ($raw as $code => $name) {
            $code = (string) $code;
            $name = (string) $name;

            if (preg_match(self::CODE_PATTERN, $code) !== 1) {
                throw new RuntimeException('权限码格式非法：' . $code);
            }
            if (isset($seen[$code])) {
                throw new RuntimeException('权限码重复：' . $code);
            }
            if (trim($name) === '') {
                throw new RuntimeException('权限名称不得为空：' . $code);
            }

            $seen[$code] = true;
            $result[] = [
                'code'   => $code,
                'name'   => $name,
                'module' => explode('.', $code)[0],
            ];
        }

        return $result;
    }
}
