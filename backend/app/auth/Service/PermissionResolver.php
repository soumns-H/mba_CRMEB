<?php

namespace app\auth\Service;

use app\auth\Contract\PermissionResolverInterface;

/**
 * 批次 2 最小实现：一律拒绝。
 * 批次 3 接入 RBAC 后替换绑定，不得在此实现权限逻辑。
 */
final class PermissionResolver implements PermissionResolverInterface
{
    public function isSuper(int $userId): bool
    {
        return false;
    }

    public function permissionsFor(int $userId): array
    {
        return [];
    }
}