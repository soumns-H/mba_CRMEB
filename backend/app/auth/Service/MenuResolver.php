<?php

namespace app\auth\Service;

use think\facade\Db;
use think\facade\Log;

/**
 * 菜单树（T02/T03/T04 §10.3）。
 *
 * 规则：启用角色绑定菜单 → 合并去重 → 状态/可见性/权限码过滤 → 补齐父级链 → 三层封顶。
 * 菜单不参与 API 授权；本类只负责导航下发。
 */
final class MenuResolver
{
    private const MAX_DEPTH = 3;

    public function __construct(private PermissionResolver $resolver)
    {
    }

    /** @return array<int, array<string,mixed>> */
    public function treeFor(int $userId): array
    {
        $roleIds = $this->resolver->activeRoleIds($userId);
        return $this->treeForRoles($roleIds, $this->resolver->permissionsForRoles($roleIds));
    }

    /**
     * 与 /auth/me 共用同一次解析结果，避免重复读角色和权限。仅用于导航。
     * @param list<int> $roleIds
     * @param string[] $permissions
     */
    public function treeForRoles(array $roleIds, array $permissions): array
    {
        if ($roleIds === []) {
            return [];
        }

        $menuIds = Db::name('sys_role_menu')->whereIn('role_id', $roleIds)->column('menu_id');
        if ($menuIds === []) {
            return [];
        }

        $rows = Db::name('sys_menu')->whereNotIn('path', config('menu_components.retired_paths'))->select()->toArray();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $allowed = [];
        foreach (array_unique(array_map('intval', $menuIds)) as $id) {
            $this->resolve($id, $byId, $permissions, $allowed);
        }

        $children = [];
        foreach ($allowed as $id => $ok) {
            if ($ok && isset($byId[$id])) {
                $children[(int) $byId[$id]['parent_id']][] = $id;
            }
        }

        return $this->build(0, $children, $byId, 1);
    }

    /**
     * @param array<int, array<string,mixed>> $byId
     * @param string[] $permissions
     * @param array<int,bool> $allowed
     * @param array<int,bool> $path
     */
    private function resolve(int $id, array $byId, array $permissions, array &$allowed, array $path = []): bool
    {
        if (array_key_exists($id, $allowed)) {
            return $allowed[$id];
        }
        if (!isset($byId[$id])) {
            Log::warning('menu parent missing: menu_id=' . $id);
            return $allowed[$id] = false; // 父节点缺失
        }
        if (isset($path[$id])) {
            Log::warning('menu cycle detected: menu_id=' . $id);
            return $allowed[$id] = false; // 环
        }

        $menu = $byId[$id];
        if ((int) $menu['status'] !== 1 || (int) $menu['visible'] !== 1) {
            return $allowed[$id] = false;
        }

        $code = (string) ($menu['permission_code'] ?? '');
        if ($code !== '' && !in_array($code, $permissions, true)) {
            return $allowed[$id] = false;
        }

        $parentId = (int) $menu['parent_id'];
        if ($parentId !== 0) {
            $path[$id] = true;
            if (!$this->resolve($parentId, $byId, $permissions, $allowed, $path)) {
                return $allowed[$id] = false;
            }
        }

        if ($this->depthOf($id, $byId) > self::MAX_DEPTH) {
            return $allowed[$id] = false;
        }

        return $allowed[$id] = true;
    }

    /** @param array<int, array<string,mixed>> $byId */
    private function depthOf(int $id, array $byId): int
    {
        $depth = 1;
        $seen = [];
        while (isset($byId[$id]) && (int) $byId[$id]['parent_id'] !== 0) {
            $parent = (int) $byId[$id]['parent_id'];
            if (isset($seen[$parent])) {
                return PHP_INT_MAX; // 环
            }
            $seen[$parent] = true;
            $depth++;
            $id = $parent;
            if ($depth > self::MAX_DEPTH + 1) {
                return $depth;
            }
        }
        return $depth;
    }

    /**
     * @param array<int, int[]> $children
     * @param array<int, array<string,mixed>> $byId
     * @return array<int, array<string,mixed>>
     */
    private function build(int $parentId, array $children, array $byId, int $depth): array
    {
        if ($depth > self::MAX_DEPTH || !isset($children[$parentId])) {
            return [];
        }

        $ids = $children[$parentId];
        usort($ids, function (int $a, int $b) use ($byId): int {
            $sa = (int) $byId[$a]['sort'];
            $sb = (int) $byId[$b]['sort'];
            return $sa === $sb ? $a <=> $b : $sa <=> $sb;
        });

        $result = [];
        foreach ($ids as $id) {
            $menu = $byId[$id];
            $result[] = [
                'id'        => (string) $id,
                'parent_id' => (string) $menu['parent_id'],
                'type'      => (string) $menu['type'],
                'name'      => (string) $menu['name'],
                'path'      => (string) $menu['path'],
                'component' => (string) $menu['component'],
                'icon'      => (string) $menu['icon'],
                'sort'      => (int) $menu['sort'],
                'visible'   => true,
                'children'  => $this->build($id, $children, $byId, $depth + 1),
            ];
        }
        return $result;
    }
}
