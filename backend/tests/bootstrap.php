<?php
declare(strict_types=1);

/**
 * PHPUnit 引导：加载应用与测试基类。
 * 环境隔离断言在 BaseTestCase::setUp() 中执行。
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$app = new think\App($root);
$app->initialize();

abstract class BaseTestCase extends PHPUnit\Framework\TestCase
{
    protected const TEST_DB = 'ms_test';
    protected const TEST_REDIS_DB = 15;
    protected const REDIS_PREFIX = 'ms_batch2_test:';

    /** 仅清理这些认证表 */
    protected const CLEAN_TABLES = [
        'auth_session',
        'auth_audit_log',
        'auth_pending_op',
    ];

    protected PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = new PDO(
            'mysql:host=127.0.0.1;dbname=' . self::TEST_DB . ';charset=utf8mb4',
            'root',
            'root',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $actual = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($actual !== self::TEST_DB) {
            $this->fail('环境隔离失败：数据库不是 ' . self::TEST_DB);
        }

        $redisDb = (int) config('auth.test.redis_db');
        $select = (int) config('cache.stores.redis.select', 0);
        if ($redisDb !== self::TEST_REDIS_DB || $select !== self::TEST_REDIS_DB) {
            $this->fail('环境隔离失败：Redis DB 配置不是 ' . self::TEST_REDIS_DB . '（实际 select=' . $select . '）');
        }

        $this->cleanDatabase();
        $this->cleanRedis();
    }

    protected function tearDown(): void
    {
        $this->cleanRedis();
        parent::tearDown();
    }

    private function cleanDatabase(): void
    {
        foreach (self::CLEAN_TABLES as $table) {
            $this->pdo->exec('DELETE FROM ' . $table);
        }
        $this->pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'tu\\_%')");
        $this->pdo->exec("DELETE FROM sys_user WHERE username LIKE 'tu\\_%'");
        $this->pdo->exec("UPDATE auth_runtime_state SET state='healthy', tripped_at=NULL WHERE id=1");
    }

    private function cleanRedis(): void
    {
        $client = think\facade\Cache::store('redis')->handler();
        $cursor = '0';
        do {
            [$cursor, $keys] = $client->scan($cursor, ['MATCH' => self::REDIS_PREFIX . '*', 'COUNT' => 100]);
            foreach ((array) $keys as $key) {
                $client->del($key);
            }
        } while ((string) $cursor !== '0');
    }

    // ---------- fixtures ----------

    protected function createUser(string $username, string $password, bool $mustChange = false): int
    {
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $stmt = $this->pdo->prepare(
            'INSERT INTO sys_user (username, password_hash, nickname, status, must_change_password) VALUES (?,?,?,1,?)'
        );
        $stmt->execute([$username, $hash, $username, $mustChange ? 1 : 0]);
        return (int) $this->pdo->lastInsertId();
    }

    protected function createSession(int $userId, string $refreshToken, array $overrides = []): string
    {
        $sid = \app\auth\Support\Random::ulid();
        $now = gmdate('Y-m-d H:i:s');
        $row = array_merge([
            'id'                  => $sid,
            'user_id'             => $userId,
            'current_token_hash'  => hash('sha256', $refreshToken),
            'prev_token_hash'     => null,
            'rotated_at'          => null,
            'grace_used'          => 0,
            'last_seen_at'        => $now,
            'absolute_expires_at' => gmdate('Y-m-d H:i:s', time() + 28800),
            'status'              => 'active',
            'login_ip'            => '127.0.0.1',
            'user_agent'          => 'phpunit',
            'device_label'        => '',
            'created_at'          => $now,
            'updated_at'          => $now,
        ], $overrides);

        $cols = implode(',', array_keys($row));
        $marks = implode(',', array_fill(0, count($row), '?'));
        $this->pdo->prepare("INSERT INTO auth_session ({$cols}) VALUES ({$marks})")
            ->execute(array_values($row));
        return $sid;
    }

    protected function auditCount(string $eventType): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_audit_log WHERE event_type = ?');
        $stmt->execute([$eventType]);
        return (int) $stmt->fetchColumn();
    }
}
