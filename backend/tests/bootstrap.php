<?php
declare(strict_types=1);

/**
 * PHPUnit 引导与测试基类。
 * 隔离原则：所有校验通过后才允许清理；连接参数来自 .env，不使用硬编码回退。
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$app = new think\App($root);
$app->initialize();

/** 需要“空认证表”的测试：快照并在 tearDown 精确恢复，禁止污染共享 ms_test。 */
trait AuthTableSnapshot
{
    /** @var string[] 子表在前，恢复时反向 */
    private array $authSnapshotTables = [
        'sys_role_permission',
        'sys_role_menu',
        'sys_user_role',
        'sys_role',
        'sys_permission',
        'sys_menu',
    ];

    protected function snapshotAuthTables(): void
    {
        foreach ($this->authSnapshotTables as $table) {
            $this->pdo->exec("DROP TEMPORARY TABLE IF EXISTS tstsnap_{$table}");
            $this->pdo->exec("CREATE TEMPORARY TABLE tstsnap_{$table} AS SELECT * FROM {$table}");
        }
    }

    protected function clearAuthTables(): void
    {
        foreach (['sys_role_permission', 'sys_role_menu', 'sys_user_role', 'sys_role', 'sys_permission', 'sys_menu'] as $table) {
            $this->pdo->exec('DELETE FROM ' . $table);
        }
    }

    protected function restoreAuthTables(): void
    {
        $this->clearAuthTables();
        foreach (['sys_permission', 'sys_role', 'sys_menu', 'sys_user_role', 'sys_role_menu', 'sys_role_permission'] as $table) {
            if ($table === 'sys_role') {
                $columns = 'id,code,name,is_super,status,sort,remark,created_at,updated_at';
                $this->pdo->exec("INSERT INTO {$table} ({$columns}) SELECT {$columns} FROM tstsnap_{$table}");
            } else {
                $this->pdo->exec("INSERT INTO {$table} SELECT * FROM tstsnap_{$table}");
            }
        }
        foreach ($this->authSnapshotTables as $table) {
            $this->pdo->exec("DROP TEMPORARY TABLE IF EXISTS tstsnap_{$table}");
        }
    }
}

abstract class BaseTestCase extends PHPUnit\Framework\TestCase
{
    protected const TEST_DB = 'ms_test';
    protected const TEST_REDIS_DB = 15;
    protected const REDIS_PREFIXES = ['ms_batch2_test:', 'rl:login:'];
    protected const CLEAN_TABLES = ['auth_session', 'auth_audit_log', 'auth_pending_op'];

    protected PDO $pdo;
    protected array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = $this->readEnv();

        $this->assertDatabaseIsolation();
        $this->assertRedisIsolation();
        $this->cleanDatabase();
        $this->cleanRedis();
    }

    protected function tearDown(): void
    {
        $this->cleanRedis();
        parent::tearDown();
    }

    private function readEnv(): array
    {
        $file = dirname(__DIR__) . '/.env';
        $env = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $env[trim($k)] = trim(trim($v), "\"'");
        }
        foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'REDIS_HOST', 'REDIS_PORT'] as $k) {
            if (!array_key_exists($k, $env)) {
                $this->fail("环境隔离失败：.env 缺少 {$k}，禁止使用默认连接");
            }
        }
        return $env;
    }

    private function assertDatabaseIsolation(): void
    {
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $this->env['DB_HOST'], $this->env['DB_PORT'], self::TEST_DB),
            $this->env['DB_USER'],
            $this->env['DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        if ($this->pdo->query('SELECT DATABASE()')->fetchColumn() !== self::TEST_DB) {
            $this->fail('环境隔离失败：PDO 未连接到 ' . self::TEST_DB);
        }

        // ThinkPHP 实际连接（应用初始化后建立），不是读配置
        $rows = think\facade\Db::query('SELECT DATABASE() AS db');
        $db = $rows[0]['db'] ?? null;
        if ($db !== self::TEST_DB) {
            $this->fail('环境隔离失败：ThinkPHP Db 指向 ' . var_export($db, true) . '，不是 ' . self::TEST_DB);
        }
    }

    private function assertRedisIsolation(): void
    {
        if ((int) config('auth.test.redis_db') !== self::TEST_REDIS_DB
            || (int) config('cache.stores.redis.select', 0) !== self::TEST_REDIS_DB) {
            $this->fail('环境隔离失败：Redis 配置未指向 DB ' . self::TEST_REDIS_DB);
        }

        $appClient = think\facade\Cache::store('redis')->handler();
        $raw = new Predis\Client([
            'scheme'   => 'tcp',
            'host'     => $this->env['REDIS_HOST'],
            'port'     => (int) $this->env['REDIS_PORT'],
            'database' => self::TEST_REDIS_DB,
        ]);

        $probe = self::REDIS_PREFIXES[0] . 'isolation:' . bin2hex(random_bytes(8));
        try {
            $appClient->set($probe, '1');
            if ((string) $raw->get($probe) !== '1') {
                $this->fail('环境隔离失败：应用 Redis 连接与 DB ' . self::TEST_REDIS_DB . ' 不是同一实例/库');
            }
        } finally {
            $appClient->del($probe);
            $raw->del($probe);
        }
    }

    private function cleanDatabase(): void
    {
        // 清理前再次确认
        $this->assertDatabaseIsolation();
        foreach (self::CLEAN_TABLES as $table) {
            $this->pdo->exec('DELETE FROM ' . $table);
        }
        $this->pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'tu\\_%')");
        $this->pdo->exec("DELETE FROM sys_user WHERE username LIKE 'tu\\_%'");
        $this->pdo->exec("UPDATE auth_runtime_state SET state='healthy', tripped_at=NULL WHERE id=1");
    }

    private function cleanRedis(): void
    {
        $this->assertRedisIsolation();
        $client = think\facade\Cache::store('redis')->handler();
        foreach (self::REDIS_PREFIXES as $prefix) {
            $cursor = '0';
            do {
                [$cursor, $keys] = $client->scan($cursor, ['MATCH' => $prefix . '*', 'COUNT' => 100]);
                foreach ((array) $keys as $key) {
                    $client->del($key);
                }
            } while ((string) $cursor !== '0');
        }
    }

    // ---------- fixtures ----------

    protected function createUser(string $username, string $password, bool $mustChange = false): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sys_user (username, password_hash, nickname, status, must_change_password) VALUES (?,?,?,1,?)'
        );
        $stmt->execute([$username, password_hash($password, PASSWORD_ARGON2ID), $username, $mustChange ? 1 : 0]);
        return (int) $this->pdo->lastInsertId();
    }

    protected function createSession(int $userId, string $refreshToken, array $overrides = []): string
    {
        $sid = \app\auth\Support\Random::ulid();
        $now = gmdate('Y-m-d H:i:s');
        $row = array_merge([
            'id' => $sid, 'user_id' => $userId,
            'current_token_hash' => hash('sha256', $refreshToken),
            'prev_token_hash' => null, 'rotated_at' => null, 'grace_used' => 0,
            'last_seen_at' => $now,
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', time() + 28800),
            'status' => 'active', 'login_ip' => '127.0.0.1', 'user_agent' => 'phpunit',
            'device_label' => '', 'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        $cols = implode(',', array_keys($row));
        $marks = implode(',', array_fill(0, count($row), '?'));
        $this->pdo->prepare("INSERT INTO auth_session ({$cols}) VALUES ({$marks})")->execute(array_values($row));
        return $sid;
    }

    protected function auditCount(string $eventType): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_audit_log WHERE event_type = ?');
        $stmt->execute([$eventType]);
        return (int) $stmt->fetchColumn();
    }
}
