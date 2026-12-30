<?php

namespace app\auth\Service;

use app\auth\Contract\PermissionResolverInterface;
use think\facade\Db;

/**
 * RBAC 权限解析（T02 / T03）。
 *
 * 规则：
 *  - 只统计 status=1 的角色
 *  - 汇总角色权限并排除 is_deprecated=1
 *  - 多角色取并集去重
 *  - 菜单表不参与 API 授权
 *  - 超管仅当绑定 is_super=1 且 status=1 的角色
 */
final class PermissionResolver implements PermissionResolverInterface
{
    public function isSuper(int $userId): bool
    {
        $roleIds = Db::name('sys_user_role')->where('user_id', $userId)->column('role_id');
        if ($roleIds === []) {
            return false;
        }
        return Db::name('sys_role')
            ->whereIn('id', $roleIds)
            ->where('is_super', 1)
            ->where('status', 1)
            ->count() > 0;
    }

    public function permissionsFor(int $userId): array
    {
        return $this->permissionsForRoles($this->activeRoleIds($userId));
    }

    /** @return list<int> */
    public function activeRoleIds(int $userId): array
    {
        $roleIds = Db::name('sys_user_role')
            ->alias('ur')
            ->join('sys_role r', 'r.id = ur.role_id')
            ->where('ur.user_id', $userId)
            ->where('r.status', 1)
            ->column('ur.role_id');

        return array_map('intval', $roleIds);
    }

    /** @param list<int> $roleIds 已启用的角色 */
    public function permissionsForRoles(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $codes = Db::name('sys_role_permission')
            ->alias('rp')
            ->join('sys_permission p', 'p.id = rp.permission_id')
            ->whereIn('rp.role_id', $roleIds)
            ->where('p.is_deprecated', 0)
            ->column('p.code');

        $codes = array_values(array_unique(array_map('strval', $codes)));
        sort($codes);
        return $codes;
    }
}
