<?php
declare(strict_types=1);

/** 独立进程创建 admin + super_admin 绑定（S2-c 密码竞争测试）。 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root);
$app->initialize();

use think\facade\Db;

$roleId = (int) ($argv[1] ?? 0);
Db::startTrans();
try {
    if (Db::name('sys_user')->where('username', 'admin')->find() !== null) {
        Db::commit();
        echo "exists\n";
        exit(0);
    }
    $uid = Db::name('sys_user')->insertGetId([
        'username' => 'admin',
        'password_hash' => password_hash('Concurrent-Pass-2026!', PASSWORD_ARGON2ID),
        'nickname' => 'admin',
        'status' => 1,
        'must_change_password' => 1,
    ]);
    Db::name('sys_user_role')->insert(['user_id' => $uid, 'role_id' => $roleId]);
    Db::commit();
    echo "created\n";
} catch (Throwable $e) {
    try {
        Db::rollback();
    } catch (Throwable $ignored) {
    }
    echo 'error:' . $e->getMessage() . "\n";
    exit(1);
}
