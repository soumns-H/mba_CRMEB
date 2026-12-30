<?php

namespace app\system\Repository;

use think\facade\Db;

/** 菜单数据访问；不承载业务判断。 */
final class MenuRepository
{
    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        return Db::name('sys_menu')->whereNotIn('path', config('menu_components.retired_paths'))->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
    }

    public function findById(int $id): ?array
    {
        $row = Db::name('sys_menu')->where('id', $id)->find();
        return $row ?: null;
    }

    public function lockById(int $id): ?array
    {
        $row = Db::name('sys_menu')->where('id', $id)->lock(true)->find();
        return $row ?: null;
    }

    /** @return array<int,array<string,mixed>> 按 id 升序加锁 */
    public function lockByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        sort($ids);
        return Db::name('sys_menu')->whereIn('id', $ids)->order('id', 'asc')->lock(true)->select()->toArray();
    }

    public function findByPath(string $path): ?array
    {
        $row = Db::name('sys_menu')->where('path', $path)->find();
        return $row ?: null;
    }

    public function childrenCount(int $id): int
    {
        return (int) Db::name('sys_menu')->where('parent_id', $id)->count();
    }

    /** @return int[] 锁定直接子节点行（最新已提交数据） */
    public function lockChildren(int $id): array
    {
        return array_map('intval', Db::name('sys_menu')->where('parent_id', $id)->order('id', 'asc')->lock(true)->column('id'));
    }

    /** @return int[] 锁定角色绑定行，防止删除与绑定并发 */
    public function lockRoleBindings(int $menuId): array
    {
        return array_map('intval', Db::name('sys_role_menu')->where('menu_id', $menuId)->lock(true)->column('role_id'));
    }

    public function roleBindingCount(int $id): int
    {
        return (int) Db::name('sys_role_menu')->where('menu_id', $id)->count();
    }

    public function insert(array $row): int
    {
        return (int) Db::name('sys_menu')->insertGetId($row);
    }

    public function update(int $id, array $fields): void
    {
        Db::name('sys_menu')->where('id', $id)->update($fields);
    }

    public function delete(int $id): void
    {
        Db::name('sys_menu')->where('id', $id)->delete();
    }

    public function permissionByCode(string $code): ?array
    {
        $row = Db::name('sys_permission')->where('code', $code)->find();
        return $row ?: null;
    }

    /** @return array<int,array<string,mixed>> */
    public function permissionCatalog(): array
    {
        return Db::name('sys_permission')->where('is_deprecated', 0)->order('module', 'asc')->order('code', 'asc')->select()->toArray();
    }
}
