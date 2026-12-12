<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 基础菜单：1 个目录 + 4 个页面。
 * 已存在时只更新 component / permission_code 等系统定义字段；
 * name / icon / sort / visible / status 属运营配置，不覆盖。
 * 同 path 但 type 不一致 → 视为结构冲突，抛错退出。
 */
class SysMenuSeeder extends Seeder
{
    public function run(): void
    {
        Db::startTrans();
        try {
            $root = $this->ensure('directory', '系统管理', '/system', '', '', null, 0, 1);

            $children = [
                ['用户管理', '/system/users', 'system/users', 'users', 'sys.user.read', 1],
                ['角色管理', '/system/roles', 'system/roles', 'roles', 'sys.role.read', 2],
                ['菜单管理', '/system/menus', 'system/menus', 'menus', 'sys.menu.read', 3],
                ['权限清单', '/system/permissions', 'system/permissions', 'permissions', 'sys.permission.read', 4],
            ];

            foreach ($children as $c) {
                $this->ensure('menu', $c[0], $c[1], $c[2], $c[3], $c[4], $root, $c[5]);
            }
            echo "  [menu] ensured 5 menus\n";
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    private function ensure(
        string $type,
        string $name,
        string $path,
        string $component,
        string $icon,
        ?string $permissionCode,
        int $parentId,
        int $sort
    ): int {
        $row = Db::name('sys_menu')->where('path', $path)->find();

        if ($row === null) {
            $id = Db::name('sys_menu')->insertGetId([
                'parent_id'       => $parentId,
                'type'            => $type,
                'name'            => $name,
                'path'            => $path,
                'component'       => $component,
                'icon'            => $icon,
                'sort'            => $sort,
                'permission_code' => $permissionCode,
                'status'          => 1,
                'visible'         => 1,
            ]);
            echo "  [menu] created {$path}\n";
            return (int)$id;
        }

        if ($row['type'] !== $type) {
            throw new RuntimeException("菜单结构冲突：{$path} 已存在且 type={$row['type']}，Seeder 不自动转换");
        }

        $update = [];
        // parent_id 属结构字段：根节点必须是 0，子节点必须挂在正确父级下（幂等校正历史错误数据）
        if ((int) $row['parent_id'] !== $parentId) {
            $update['parent_id'] = $parentId;
        }
        if ($row['component'] !== $component) {
            $update['component'] = $component;
        }
        if ($row['permission_code'] !== $permissionCode) {
            $update['permission_code'] = $permissionCode;
        }
        if ($update !== []) {
            Db::name('sys_menu')->where('id', $row['id'])->update($update);
        }
        return (int)$row['id'];
    }
}
