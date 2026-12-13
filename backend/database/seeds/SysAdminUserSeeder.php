<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 初始管理员：admin。
 * - 不存在：SEED_ADMIN_PASSWORD 或 CSPRNG 随机密码；随机密码需交互终端
 * - 已存在：不重置密码/状态/标记；绑定缺失则报错，不自动补
 * 明文密码不打印、不入日志、不入库（只存 Argon2id 哈希）。
 */
class SysAdminUserSeeder extends Seeder
{
    public function run(): void
    {
        SeederBatchRunner::runSingle($this);
    }

    /** @return string[] */
    public function executeSteps(SeedContext $ctx): array
    {
        $user = Db::name('sys_user')->where('username', 'admin')->find();
        $roleId = b1_id('sys_role', ['code' => 'super_admin']);

        if ($user !== null) {
            $bound = b1_exists('sys_user_role', ['user_id' => $user['id'], 'role_id' => $roleId]);
            if (!$bound) {
                throw new RuntimeException('管理员校验失败：admin 已存在但缺少 super_admin 绑定，Seeder 不会自动补绑定');
            }
            return ['  [admin] already exists, untouched'];
        }

        $envPassword = env('SEED_ADMIN_PASSWORD');
        $fromEnv = $envPassword !== null && $envPassword !== '' && $envPassword !== false;

        if ($fromEnv) {
            $password = (string) $envPassword;
            b1_assert_password_policy($password);
            $ctx->passwordSource = 'env';
        } else {
            // 创建账号之前确认可安全展示随机密码（T03 §6.3 / D25）
            if (!SeederBatchRunner::stdoutIsInteractive()) {
                throw new RuntimeException(
                    '无法安全展示随机密码，请通过 SEED_ADMIN_PASSWORD 提供初始密码后重试。'
                );
            }
            $password = b1_generate_admin_password();
            $ctx->passwordSource = 'random';
            $ctx->candidatePassword = $password;
        }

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

        $ctx->adminCreated = true;
        return $fromEnv
            ? ['  [admin] created (password from SEED_ADMIN_PASSWORD, not printed)']
            : ['  [admin] created (random initial password will be shown after commit)'];
    }
}
