<?php
declare(strict_types=1);

/** 独立连接只允许使用本项目配置的 ms_test，避免脚本误连默认端口的其他实例。 */
final class TestDatabase
{
    public static function environment(): array
    {
        $env = parse_ini_file(dirname(__DIR__, 2) . '/.env', false, INI_SCANNER_RAW);
        if (($env['DB_NAME'] ?? '') !== 'ms_test' || (int) ($env['REDIS_SELECT'] ?? -1) !== 15) {
            throw new RuntimeException('测试必须配置 DB_NAME=ms_test 且 REDIS_SELECT=15');
        }
        foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS'] as $key) {
            if (!isset($env[$key])) {
                throw new RuntimeException("缺少测试连接配置 {$key}");
            }
        }
        return $env;
    }

    public static function connect(): PDO
    {
        $env = self::environment();
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=ms_test;charset=utf8mb4', $env['DB_HOST'], $env['DB_PORT']),
            $env['DB_USER'],
            $env['DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
            throw new RuntimeException('数据库不是 ms_test');
        }
        return $pdo;
    }
}
