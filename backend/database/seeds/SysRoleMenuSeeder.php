<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/** 超管 ↔ 全部基础菜单（缺失补齐，不删除人工绑定）。 */
class SysRoleMenuSeeder extends Seeder
{
    public function run(): void
    {
        SeederBatchRunner::runSingle($this);
    }

    /** @return string[] */
    public function executeSteps(SeedContext $ctx): array
    {
        $roleId = b1_id('sys_role', ['code' => 'super_admin']);
        $menus  = Db::name('sys_menu')->column('id');
        $added  = 0;
        foreach ($menus as $mid) {
            if (!b1_exists('sys_role_menu', ['role_id' => $roleId, 'menu_id' => $mid])) {
                Db::name('sys_role_menu')->insert(['role_id' => $roleId, 'menu_id' => $mid]);
                $added++;
            }
        }
        return ["  [role_menu] super_admin total=" . count($menus) . " added={$added}"];
    }
}
