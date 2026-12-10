<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class SanityTest extends BaseTestCase
{
    public function testEnvironmentIsIsolated(): void
    {
        $this->assertSame('ms_test', $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $client = think\facade\Cache::store('redis')->handler();
        $params = $client->getConnection()->getParameters();
        $this->assertSame(15, (int) $params->database);
    }

    public function testFixturesAreRepeatable(): void
    {
        $first = $this->createUser('tu_sanity', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($first, str_repeat('a', 43));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_session WHERE id='{$sid}'")->fetchColumn());

        // 清理后再创建，结果一致
        $this->pdo->exec('DELETE FROM auth_session');
        $this->pdo->exec("DELETE FROM sys_user WHERE username='tu_sanity'");
        $second = $this->createUser('tu_sanity', 'Qa-Test-Pass-2026!');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE username='tu_sanity'")->fetchColumn());
        $this->assertGreaterThanOrEqual($first, $second);
    }

    public function testRedisCleanupUsesPrefixOnly(): void
    {
        $client = think\facade\Cache::store('redis')->handler();
        $client->set(self::REDIS_PREFIX . 'probe', '1');
        $client->set('untouched:probe', '1');

        $this->cleanRedisForTest();

        $this->assertNull($client->get(self::REDIS_PREFIX . 'probe'));
        $this->assertSame('1', $client->get('untouched:probe'));
        $client->del('untouched:probe');
    }

    private function cleanRedisForTest(): void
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
}
