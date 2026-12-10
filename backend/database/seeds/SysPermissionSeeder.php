<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 权限字典：21 个权限码（T03 的 20 个 + T04 的 sys.audit.read）。
 * 已存在时只更新 name / module（系统定义字段），不改 is_deprecated。
 */
class SysPermissionSeeder extends Seeder
{
    private const CODES = [
        'sys.user.read'          => '查看用户',
        'sys.user.create'        => '创建用户',
        'sys.user.update'        => '编辑用户',
        'sys.user.disable'       => '禁用/启用用户',
        'sys.user.assign_role'   => '分配角色',
        'sys.role.read'          => '查看角色',
        'sys.role.create'        => '创建角色',
        'sys.role.update'        => '编辑角色',
        'sys.role.delete'        => '删除角色',
        'sys.role.bind_permission' => '绑定权限',
        'sys.role.bind_menu'     => '绑定菜单',
        'sys.permission.read'    => '查看权限清单',
        'sys.menu.read'          => '查看菜单',
        'sys.menu.create'        => '创建菜单',
        'sys.menu.update'        => '编辑菜单',
        'sys.menu.delete'        => '删除菜单',
        'sys.session.read'       => '查看他人会话',
        'sys.session.revoke'     => '强制下线他人会话',
        'auth.session.read'      => '查看自己的会话',
        'auth.session.revoke'    => '撤销自己的会话',
        'sys.audit.read'         => '查看审计日志',
    ];

    public function run(): void
    {
        Db::startTrans();
        try {
            $created = 0;
            $updated = 0;
            foreach (self::CODES as $code => $name) {
                $module = explode('.', $code)[0];
                $row = Db::name('sys_permission')->where('code', $code)->find();
                if ($row === null) {
                    Db::name('sys_permission')->insert([
                        'code'   => $code,
                        'name'   => $name,
                        'module' => $module,
                    ]);
                    $created++;
                    continue;
                }
                if ($row['name'] !== $name || $row['module'] !== $module) {
                    Db::name('sys_permission')->where('id', $row['id'])->update([
                        'name'   => $name,
                        'module' => $module,
                    ]);
                    $updated++;
                }
            }
            echo "  [permission] created={$created} updated={$updated} total=" . count(self::CODES) . "\n";
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
