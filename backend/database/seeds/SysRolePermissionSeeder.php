<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/** 超管 ↔ 全部 sys.* 权限（缺失补齐，不删除人工绑定）。 */
class SysRolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        Db::startTrans();
        try {
            $roleId = b1_id('sys_role', ['code' => 'super_admin']);
            $perms  = Db::name('sys_permission')->whereLike('code', 'sys.%')->column('id');
            $added  = 0;
            foreach ($perms as $pid) {
                if (!b1_exists('sys_role_permission', ['role_id' => $roleId, 'permission_id' => $pid])) {
                    Db::name('sys_role_permission')->insert([
                        'role_id'       => $roleId,
                        'permission_id' => $pid,
                    ]);
                    $added++;
                }
            }
            echo "  [role_permission] super_admin total=" . count($perms) . " added={$added}\n";
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
