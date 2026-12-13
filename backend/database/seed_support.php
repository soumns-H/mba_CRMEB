<?php
declare(strict_types=1);

/**
 * 批次 1 Seeder 支撑函数。
 * 放在 seeds 目录之外，避免被 seed:run 当作 Seeder 类扫描。
 */

use think\facade\Db;

require_once __DIR__ . '/SeederBatchRunner.php';

/** 生成随机管理员初始密码：≥16 位，覆盖大小写/数字/符号，使用 CSPRNG。 */
function b1_generate_admin_password(): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $symbols = '!@#$%^&*()-_=+[]{}:,.?';
    $all = $upper . $lower . $digits . $symbols;

    $pick = static fn (string $chars): string => $chars[random_int(0, strlen($chars) - 1)];
    $chars = [
        $pick($upper),
        $pick($lower),
        $pick($digits),
        $pick($symbols),
    ];
    for ($i = count($chars); $i < 20; $i++) {
        $chars[] = $pick($all);
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/** 读取必填环境变量（不打印内容）。 */
function b1_env_required(string $name): string
{
    $v = env($name);
    if ($v === null || $v === '' || $v === false) {
        throw new RuntimeException("缺少环境变量 {$name}，Seeder 拒绝使用默认值");
    }
    return (string)$v;
}

/** 校验管理员初始密码策略；不返回、不打印密码本身。 */
function b1_assert_password_policy(string $password): void
{
    if (strlen($password) < 12) {
        throw new RuntimeException('SEED_ADMIN_PASSWORD 长度不足 12，拒绝初始化');
    }
    if (preg_match('/\s/', $password) === 1) {
        throw new RuntimeException('SEED_ADMIN_PASSWORD 不允许包含空白字符');
    }
}

/** 按唯一键判断是否存在。 */
function b1_exists(string $table, array $where): bool
{
    return Db::name($table)->where($where)->count() > 0;
}

/** 不存在才插入；返回是否插入。 */
function b1_insert_if_missing(string $table, array $where, array $row): bool
{
    if (b1_exists($table, $where)) {
        return false;
    }
    Db::name($table)->insert($row);
    return true;
}

/** 按主键查 id。 */
function b1_id(string $table, array $where): int
{
    $v = Db::name($table)->where($where)->value('id');
    if ($v === null) {
        throw new RuntimeException("记录不存在：{$table} " . json_encode($where, JSON_UNESCAPED_UNICODE));
    }
    return (int)$v;
}
