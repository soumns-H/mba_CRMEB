<?php
declare(strict_types=1);

use app\auth\Service\Breaker;
use app\auth\Support\KeyRegistry;
use app\auth\Support\RateLimiter;
use think\facade\Cache;
use think\facade\Db;

// 仅在服务器终端运行。不得输出密钥、连接串、账号、原始异常或调用栈。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
chdir(__DIR__);
ini_set('display_errors', '0');
$fresh = ($argv[1] ?? '') === '--fresh';
if ($argc > 1 && (!$fresh || $argc > 2)) {
    echo "用法 php check-auth.php [--fresh]\n";
    exit(2);
}

function authCheckHint(Throwable $e): string
{
    $message = $e->getMessage();
    while ($e->getPrevious()) {
        $e = $e->getPrevious();
        $message .= ' ' . $e->getMessage();
    }
    $hints = [
        'could not find driver' => '当前 PHP 缺少 pdo_mysql',
        '1045|1044|Access denied' => '检查 DB_USER、DB_PASS 及该账户的数据库授权',
        '1049|Unknown database' => 'DB_NAME 对应的库不存在，先在面板创建空库',
        '1146|doesn.t exist' => '认证表缺失，请核对 DB_NAME 和迁移状态',
        'NOAUTH|WRONGPASS|AUTH failed|AUTH .*password' => '检查 REDIS_PASSWORD 和 Redis 认证配置',
        'NOPERM' => 'Redis 账号缺少缓存读写或 EVAL 权限',
        'DB index|SELECT is not allowed' => '检查 REDIS_SELECT',
        'refused|拒绝|10061|111\)' => '连接被拒绝，检查服务是否启动、地址和端口',
        'timed out|timeout' => '连接超时，检查地址、端口和网络',
        'getaddrinfo|php_network_getaddresses' => '主机名无法解析',
        'No such file|2002' => '检查连接地址和端口，本机 TCP 可用 127.0.0.1',
        '0700|0600|私钥|密钥|Registry' => '检查 keys 目录、密钥文件、属主和权限',
        'Permission denied|open_basedir' => '检查目录访问权限和 PHP open_basedir',
    ];
    foreach ($hints as $pattern => $hint) {
        if (preg_match('~' . $pattern . '~i', $message)) {
            return $hint;
        }
    }
    if ($e instanceof \Predis\Connection\ConnectionException) {
        return 'Redis 连接失败，检查服务、REDIS_HOST 和 REDIS_PORT';
    }
    return '请检查该项服务和服务器本地错误日志';
}

function authCheck(string $label, callable $task): bool
{
    try {
        $failure = $task();
        echo ($failure ? '[失败] ' : '[通过] ') . $label . ($failure ? ' — ' . $failure : '') . PHP_EOL;
        return !$failure;
    } catch (Throwable $e) {
        echo '[失败] ' . $label . ' — ' . authCheckHint($e) . PHP_EOL;
        return false;
    }
}

echo 'PHP ' . PHP_VERSION . ' · ' . ($fresh ? '空库安装前检查' : '认证检查') . PHP_EOL;
if (!is_readable('.env') || !is_readable('vendor/autoload.php')) {
    echo "[失败] 请在含有 think 的后端根目录部署本文件，确认 .env 与 vendor/autoload.php 可读。\n";
    exit(1);
}
if (!authCheck('ThinkPHP 启动', static function () {
    require __DIR__ . '/vendor/autoload.php';
    $app = new think\App(__DIR__ . DIRECTORY_SEPARATOR);
    $app->initialize();
    ini_set('display_errors', '0');
    return null;
})) {
    exit(1);
}
if (app()->isDebug()) {
    echo "[提醒] 线上 .env 请设置 APP_DEBUG = false 并重载 PHP-FPM。\n";
}
$ok = authCheck('登录环境', static function () {
    if (!defined('PASSWORD_ARGON2ID')) {
        return 'PHP 缺少 Argon2id 支持';
    }
    if (!extension_loaded('openssl') || !extension_loaded('mbstring')) {
        return '请启用 openssl 和 mbstring';
    }
    return is_writable('runtime') ? null : '当前用户不可写 runtime 目录';
});
$ok = authCheck('JWT 签名密钥', static function () {
    if (!is_readable((string) config('jwt.registry'))) {
        return '尚未读取到登记文件。默认单机部署请先通过站点访问 /api/health，再检查 PHP 用户对 keys 的访问权限。';
    }
    return app(KeyRegistry::class)->signing() ? null : '没有启用的签名密钥';
}) && $ok;

$db = authCheck('MySQL', static function () {
    if (!extension_loaded('pdo_mysql')) {
        return '当前 PHP 未启用 pdo_mysql';
    }
    if (!config('database.connections.mysql.database')) {
        return '未读取到 DB_NAME，请检查 .env 格式和权限';
    }
    if (config('database.connections.mysql.prefix') !== '') {
        return 'DB_PREFIX 必须留空';
    }
    $db = Db::query('SELECT DATABASE() AS db')[0]['db'] ?? null;
    return $db === config('database.connections.mysql.database') ? null : '当前数据库与 DB_NAME 不一致';
});
$ok = $db && $ok;
if ($db && $fresh) {
    $ok = authCheck('空数据库', static function () {
        return Db::query('SHOW TABLES') ? '库中已有表，停止全新安装。先执行 php think migrate:status 核实' : null;
    }) && $ok;
    $ok = authCheck('管理员初始化条件', static function () {
        $password = (string) env('SEED_ADMIN_PASSWORD', '');
        if ($password === '' && function_exists('stream_isatty') && stream_isatty(STDOUT)) {
            echo "[提示] 交互终端将由 seed:bootstrap 一次性显示随机初始密码，请私下保存。\n";
            return null;
        }
        return strlen($password) >= 12 && !preg_match('/\s/', $password) ? null
            : '请临时设置 SEED_ADMIN_PASSWORD，至少 12 位且不含空白字符';
    }) && $ok;
} elseif ($db) {
    $ok = authCheck('认证表与状态', static function () {
        $tables = array_map(static fn ($row) => reset($row), Db::query('SHOW TABLES'));
        $missing = array_diff(['auth_runtime_state', 'auth_pending_op', 'auth_session', 'sys_user', 'sys_role'], $tables);
        if ($missing) {
            return '缺少 ' . implode(', ', $missing) . '，请核对目标库和迁移状态';
        }
        $state = Db::name('auth_runtime_state')->where('id', 1)->value('state');
        if (!$state || !Db::name('sys_user')->where('username', 'admin')->count()) {
            return '缺少初始状态或管理员，确认目标库后核对 seed:bootstrap 是否成功';
        }
        if ($state !== 'healthy' || Db::name('auth_pending_op')->count()) {
            return '存在熔断状态或待处理审计操作，请检查认证审计记录，不要直接修改状态表';
        }
        app(Breaker::class)->assertHealthy();
        return null;
    }) && $ok;
}

$redis = authCheck('Redis 读写', static function () {
    if ((string) config('cache.stores.redis.prefix') !== '') {
        return 'REDIS_PREFIX 必须留空';
    }
    $store = Cache::store('redis');
    $key = 'health:setup:' . bin2hex(random_bytes(12));
    if (!$store->set($key, 'ok', 30)) {
        return '临时键写入失败，检查 REDIS_PASSWORD 和写入权限';
    }
    try {
        return $store->get($key) === 'ok' ? null : '临时键读回不一致';
    } finally {
        $store->delete($key);
    }
});
$ok = $redis && $ok;
if ($redis) {
    $ok = authCheck('Redis 登录限流', static function () {
        $key = 'setup:' . bin2hex(random_bytes(12));
        $limiter = app(RateLimiter::class);
        try {
            return $limiter->attempt($key) ? null : '限流脚本返回异常';
        } finally {
            $limiter->clear($key);
        }
    }) && $ok;
}
echo $ok ? "检查通过。\n" : "检查未通过，未更改数据库或密钥。\n";
exit($ok ? 0 : 1);
