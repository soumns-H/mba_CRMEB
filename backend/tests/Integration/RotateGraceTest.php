<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class RotateGraceTest extends BaseTestCase
{
    private function stateOf(string $sid): array
    {
        $stmt = $this->pdo->prepare('SELECT current_token_hash, prev_token_hash, rotated_at, grace_used FROM auth_session WHERE id = ?');
        $stmt->execute([$sid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'Session 不存在');
        return $row;
    }

    public function testSuccessfulRotationKeepsPrevAndSetsGrace(): void
    {
        $userId = $this->createUser('tu_s2_ok', 'Qa-Test-Pass-2026!');
        $currentToken = str_repeat('c', 43);
        $prevToken = str_repeat('p', 43);
        $sid = $this->createSession($userId, $currentToken, [
            'prev_token_hash' => hash('sha256', $prevToken),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 2),
            'grace_used'      => 0,
        ]);

        $newHash = hash('sha256', str_repeat('n', 43));
        $rows = app(\app\auth\Repository\SessionRepository::class)->rotateGrace(
            $sid,
            hash('sha256', $currentToken),
            hash('sha256', $prevToken),
            $newHash,
            gmdate('Y-m-d H:i:s')
        );

        $this->assertSame(1, $rows, '条件更新应影响 1 行');
        $state = $this->stateOf($sid);
        $this->assertSame($newHash, $state['current_token_hash'], 'current 应更新为 N2');
        $this->assertSame(hash('sha256', $prevToken), $state['prev_token_hash'], 'prev 必须保持不变');
        $this->assertSame(1, (int) $state['grace_used'], 'grace_used 应为 1');
        $this->assertNotNull($state['rotated_at'], 'rotated_at 应更新');
    }

    public function testZeroRowsWhenGraceAlreadyUsed(): void
    {
        $userId = $this->createUser('tu_s2_used', 'Qa-Test-Pass-2026!');
        $currentToken = str_repeat('d', 43);
        $sid = $this->createSession($userId, $currentToken, [
            'prev_token_hash' => hash('sha256', str_repeat('q', 43)),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 2),
            'grace_used'      => 1,
        ]);
        $before = $this->stateOf($sid);

        $rows = app(\app\auth\Repository\SessionRepository::class)->rotateGrace(
            $sid,
            hash('sha256', $currentToken),
            (string) $before['prev_token_hash'],
            hash('sha256', str_repeat('m', 43)),
            gmdate('Y-m-d H:i:s')
        );

        $this->assertSame(0, $rows, 'grace_used=1 时必须 0 行');
        $this->assertSame($before, $this->stateOf($sid), '状态不得改变');
    }

    public function testZeroRowsWhenSnapshotIsStale(): void
    {
        $userId = $this->createUser('tu_s2_stale', 'Qa-Test-Pass-2026!');
        $currentToken = str_repeat('e', 43);
        $sid = $this->createSession($userId, $currentToken, [
            'prev_token_hash' => hash('sha256', str_repeat('r', 43)),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 2),
            'grace_used'      => 0,
        ]);
        $before = $this->stateOf($sid);

        // 锁外快照已过期：传入错误的 expected current
        $rows = app(\app\auth\Repository\SessionRepository::class)->rotateGrace(
            $sid,
            hash('sha256', 'stale-snapshot-token'),
            (string) $before['prev_token_hash'],
            hash('sha256', str_repeat('s', 43)),
            gmdate('Y-m-d H:i:s')
        );

        $this->assertSame(0, $rows, '快照过期时必须 0 行');
        $this->assertSame($before, $this->stateOf($sid), '并发冲突不得覆盖当前状态');
        $this->assertSame(0, (int) $this->stateOf($sid)['grace_used'], 'grace_used 不得改变');
    }
}
