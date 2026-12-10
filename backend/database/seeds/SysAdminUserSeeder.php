<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 初始管理员：admin。
 * - 不存在：读取 SEED_ADMIN_PASSWORD（必填、过策略），创建并绑定 super_admin，must_change_password=1
 * - 已存在：不重置密码/状态/标记；绑定缺失则报错，不自动补
 * 明文密码不打印、不入日志、不入库（只存 Argon2id 哈希）。
 */
class SysAdminUserSeeder extends Seeder
{
    public function run(): void
    {
        Db::startTrans();
        try {
            $user = Db::name('sys_user')->where('username', 'admin')->find();
            $roleId = b1_id('sys_role', ['code' => 'super_admin']);

            if ($user !== null) {
                $bound = b1_exists('sys_user_role', ['user_id' => $user['id'], 'role_id' => $roleId]);
                if (!$bound) {
                    throw new RuntimeException('管理员校验失败：admin 已存在但缺少 super_admin 绑定，Seeder 不会自动补绑定');
                }
                echo "  [admin] already exists, untouched\n";
                Db::commit();
                return;
            }

            $password = b1_env_required('SEED_ADMIN_PASSWORD');
            b1_assert_password_policy($password);

            $hash = password_hash($password, PASSWORD_ARGON2ID);
            if ($hash === false || $hash === '') {
                throw new RuntimeException('密码哈希失败，Seed 中止');
            }

            $userId = Db::name('sys_user')->insertGetId([
                'username'             => 'admin',
                'password_hash'        => $hash,
                'nickname'             => '系统管理员',
                'email'                => '',
                'status'               => 1,
                'must_change_password' => 1,
            ]);

            Db::name('sys_user_role')->insert([
                'user_id' => $userId,
                'role_id' => $roleId,
            ]);

            echo "  [admin] created (password not printed)\n";
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
