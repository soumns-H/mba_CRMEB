<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class SanityTest extends BaseTestCase
{
    public function testEnvironmentIsIsolated(): void
    {
        // setUp 已完成 PDO / ThinkPHP Db / Redis 三方实连校验
        $this->assertSame('ms_test', $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $rows = think\facade\Db::query('SELECT DATABASE() AS db');
        $this->assertSame('ms_test', $rows[0]['db'] ?? null);
    }

    public function testFixturesAreRepeatable(): void
    {
        $user = $this->createUser('tu_sanity', 'Qa-Test-Pass-2026!');
        $sid = $this->createSession($user, str_repeat('a', 43));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM auth_session WHERE id='{$sid}'")->fetchColumn());

        $this->pdo->exec('DELETE FROM auth_session');
        $this->pdo->exec("DELETE FROM sys_user WHERE username='tu_sanity'");
        $this->createUser('tu_sanity', 'Qa-Test-Pass-2026!');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sys_user WHERE username='tu_sanity'")->fetchColumn());
    }

    public function testRedisCleanupOnlyTouchesAuthPrefixes(): void
    {
        $client = think\facade\Cache::store('redis')->handler();
        $client->set('ms_batch2_test:probe', '1');
        $client->set('rl:login:probe', '1');
        $client->set('untouched:probe', '1');

        $this->cleanRedisByReflection();

        $this->assertNull($client->get('ms_batch2_test:probe'));
        $this->assertNull($client->get('rl:login:probe'));
        $this->assertSame('1', $client->get('untouched:probe'));
        $client->del('untouched:probe');
    }

    private function cleanRedisByReflection(): void
    {
        $m = new ReflectionMethod(BaseTestCase::class, 'cleanRedis');
        $m->setAccessible(true);
        $m->invoke($this);
    }
}
