<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 内置角色：super_admin（内置） + ops（示例）。
 * 规则：已存在的角色只校验身份，不覆盖运营字段。
 */
class SysRoleSeeder extends Seeder
{
    public function run(): void
    {
        Db::startTrans();
        try {
            $supers = Db::name('sys_role')->where('is_super', 1)->select()->toArray();
            if (count($supers) > 1) {
                throw new RuntimeException('超管校验失败：存在多个 is_super=1 的角色，请人工修正');
            }

            $super = Db::name('sys_role')->where('code', 'super_admin')->find();
            if ($super === null) {
                if (count($supers) === 1) {
                    throw new RuntimeException('超管校验失败：已存在其他超管角色，不得再创建 super_admin');
                }
                Db::name('sys_role')->insert([
                    'code'     => 'super_admin',
                    'name'     => '超级管理员',
                    'is_super' => 1,
                    'status'   => 1,
                    'sort'     => 1,
                    'remark'   => '内置角色，不可删除',
                ]);
                echo "  [role] created super_admin\n";
            } else {
                if ((int)$super['is_super'] !== 1) {
                    throw new RuntimeException('超管校验失败：super_admin 的 is_super 不为 1，Seeder 不会自动修复');
                }
                if ((int)$super['status'] !== 1) {
                    throw new RuntimeException('超管校验失败：super_admin 已被禁用，Seeder 不会自动启用');
                }
                echo "  [role] super_admin ok\n";
            }

            b1_insert_if_missing('sys_role', ['code' => 'ops'], [
                'code'     => 'ops',
                'name'     => '运维',
                'is_super' => 0,
                'status'   => 1,
                'sort'     => 10,
                'remark'   => '示例角色',
            ]) && print("  [role] created ops\n");

            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
