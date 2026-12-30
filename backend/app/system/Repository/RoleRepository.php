<?php

namespace app\system\Repository;

use think\facade\Db;

/** 角色与绑定数据访问；不承载业务判断。 */
final class RoleRepository
{
    /** @return array{rows: array<int,array<string,mixed>>, total:int} */
    public function search(?string $keyword, ?int $status, int $page, int $pageSize): array
    {
        $build = function () use ($keyword, $status) {
            $q = Db::name('sys_role');
            if ($keyword !== null && $keyword !== '') {
                $q->where(function ($query) use ($keyword): void {
                    $query->whereLike('code', '%' . $keyword . '%')
                        ->whereOr('name', 'like', '%' . $keyword . '%');
                });
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            return $q;
        };

        $total = (int) $build()->count();
        $rows = $build()->order('id', 'asc')->page($page, $pageSize)->select()->toArray();

        return ['rows' => $rows, 'total' => $total];
    }

    public function findById(int $id): ?array
    {
        $row = Db::name('sys_role')->where('id', $id)->find();
        return $row ?: null;
    }

    public function lockById(int $id): ?array
    {
        $row = Db::name('sys_role')->where('id', $id)->lock(true)->find();
        return $row ?: null;
    }

    public function findByCode(string $code): ?array
    {
        $row = Db::name('sys_role')->where('code', $code)->find();
        return $row ?: null;
    }

    public function delete(int $id): void
    {
        Db::name('sys_user_role')->where('role_id', $id)->delete();
        $this->replacePermissions($id, []);
        $this->replaceMenus($id, []);
        Db::name('sys_role')->where('id', $id)->delete();
    }

    public function insert(array $row): int
    {
        return (int) Db::name('sys_role')->insertGetId($row);
    }

    public function update(int $id, array $fields): void
    {
        Db::name('sys_role')->where('id', $id)->update($fields);
    }

    public function permissionCodes(int $roleId): array
    {
        return Db::name('sys_role_permission')
            ->alias('rp')
            ->join('sys_permission p', 'p.id = rp.permission_id')
            ->where('rp.role_id', $roleId)
            ->order('p.code', 'asc')
            ->column('p.code');
    }

    /** @return string[] */
    public function menuIds(int $roleId): array
    {
        return array_map('strval', Db::name('sys_role_menu')->where('role_id', $roleId)->order('menu_id', 'asc')->column('menu_id'));
    }

    /** @return array<int,array<string,mixed>> */
    public function lockPermissionsByCodes(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        return Db::name('sys_permission')->whereIn('code', $codes)->order('id', 'asc')->lock(true)->select()->toArray();
    }

    public function existingMenuCount(array $menuIds): int
    {
        if ($menuIds === []) {
            return 0;
        }
        return (int) Db::name('sys_menu')->whereIn('id', $menuIds)->count();
    }

    /** @return array<int,array<string,mixed>> 按 id 升序锁定菜单行 */
    public function lockMenusByIds(array $menuIds): array
    {
        if ($menuIds === []) {
            return [];
        }
        sort($menuIds);
        return Db::name('sys_menu')->whereIn('id', $menuIds)->order('id', 'asc')->lock(true)->select()->toArray();
    }

    public function replacePermissions(int $roleId, array $permissionIds): void
    {
        Db::name('sys_role_permission')->where('role_id', $roleId)->delete();
        if ($permissionIds !== []) {
            $rows = [];
            foreach ($permissionIds as $pid) {
                $rows[] = ['role_id' => $roleId, 'permission_id' => (int) $pid];
            }
            Db::name('sys_role_permission')->insertAll($rows);
        }
    }

    public function replaceMenus(int $roleId, array $menuIds): void
    {
        Db::name('sys_role_menu')->where('role_id', $roleId)->delete();
        if ($menuIds !== []) {
            $rows = [];
            foreach ($menuIds as $mid) {
                $rows[] = ['role_id' => $roleId, 'menu_id' => (int) $mid];
            }
            Db::name('sys_role_menu')->insertAll($rows);
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function permissionCatalog(): array
    {
        return Db::name('sys_permission')
            ->order('module', 'asc')
            ->order('code', 'asc')
            ->select()
            ->toArray();
    }

    /** @return array<int,array<string,mixed>> 完整菜单目录（绑定选项，不按角色过滤） */
    public function menuCatalog(): array
    {
        return Db::name('sys_menu')->whereNotIn('path', config('menu_components.retired_paths'))
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
    }
}
