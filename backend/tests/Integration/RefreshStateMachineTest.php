<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use app\support\ApiException;

#[CoversNothing]
final class RefreshStateMachineTest extends BaseTestCase
{
    private function svc(): \app\auth\Service\RefreshService
    {
        return app(\app\auth\Service\RefreshService::class);
    }

    private function sessionRow(string $sid): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM auth_session WHERE id = ?');
        $stmt->execute([$sid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return $row;
    }

    /** 构造处于 S2 宽限窗口的会话：prev=旧 token，current=新 token */
    private function graceSession(int $userId, string $oldToken, string $currentToken): string
    {
        return $this->createSession($userId, $currentToken, [
            'prev_token_hash' => hash('sha256', $oldToken),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 2),
            'grace_used'      => 0,
            'last_seen_at'    => gmdate('Y-m-d H:i:s', time() - 5),
        ]);
    }

    public function testD01D02GraceRotatesAndReturnsN2(): void
    {
        $user = $this->createUser('tu_s2_ok', 'Qa-Test-Pass-2026!');
        $old = str_repeat('a', 43);
        $currentToken = str_repeat('b', 43);
        $sid = $this->graceSession($user, $old, $currentToken);

        $before = $this->sessionRow($sid);
        $result = $this->svc()->refresh($old, '127.0.0.1', 'phpunit', 'it-d01');

        $this->assertIsString($result['refresh']);
        $n2 = $result['refresh'];
        $after = $this->sessionRow($sid);

        $this->assertSame(hash('sha256', $n2), $after['current_token_hash'], 'current 必须等于 N2 哈希');
        $this->assertSame($before['prev_token_hash'], $after['prev_token_hash'], 'prev 必须保持不变');
        $this->assertSame(1, (int) $after['grace_used'], 'grace_used 必须为 1');
        $this->assertNotNull($after['rotated_at'], 'rotated_at 必须更新');
        $this->assertNotSame($before['rotated_at'], $after['rotated_at'], 'rotated_at 应变化');
        $this->assertNotSame($before['last_seen_at'], $after['last_seen_at'], 'last_seen_at 应更新');
        $this->assertSame(1, $this->auditCount('refresh_success'));
    }

    public function testD03B4UserMissingRejectsWithoutRotation(): void
    {
        $old = str_repeat('c', 43);
        $currentToken = str_repeat('d', 43);
        $sid = $this->createSession(999999, $currentToken, [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => gmdate('Y-m-d H:i:s', time() - 2),
            'grace_used'      => 0,
        ]);
        $before = $this->sessionRow($sid);

        try {
            $this->svc()->refresh($old, '127.0.0.1', 'phpunit', 'it-d03a');
            $this->fail('用户不存在时必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
            $this->assertSame('AUTH_SESSION_REVOKED', $e->getErrorCode());
        }

        $this->assertSame($before, $this->sessionRow($sid), '拒绝时不得轮换');
    }

    public function testD03B5UserDisabledRejectsWithoutRotation(): void
    {
        $user = $this->createUser('tu_s2_disabled', 'Qa-Test-Pass-2026!');
        $old = str_repeat('e', 43);
        $currentToken = str_repeat('f', 43);
        $sid = $this->graceSession($user, $old, $currentToken);
        $this->pdo->exec("UPDATE sys_user SET status=0 WHERE id={$user}");
        $before = $this->sessionRow($sid);

        try {
            $this->svc()->refresh($old, '127.0.0.1', 'phpunit', 'it-d03b');
            $this->fail('用户禁用时必须拒绝');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getHttpStatus());
        }

        $this->assertSame($before, $this->sessionRow($sid), '拒绝时不得轮换');
        $this->assertSame(0, $this->auditCount('refresh_success'));
    }

    public function testD04NullRotatedAtReturns503WithoutSideEffects(): void
    {
        $user = $this->createUser('tu_s2_null', 'Qa-Test-Pass-2026!');
        $old = str_repeat('g', 43);
        $currentToken = str_repeat('h', 43);
        $sid = $this->createSession($user, $currentToken, [
            'prev_token_hash' => hash('sha256', $old),
            'rotated_at'      => null,
            'grace_used'      => 0,
        ]);
        $before = $this->sessionRow($sid);

        try {
            $this->svc()->refresh($old, '127.0.0.1', 'phpunit', 'it-d04');
            $this->fail('NULL rotated_at 必须 503');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
            $this->assertSame('COMMON_DEPENDENCY_UNAVAILABLE', $e->getErrorCode());
        }

        $this->assertSame($before, $this->sessionRow($sid), 'Session 状态不得变化');
        $this->assertSame(0, $this->auditCount('refresh_replay'), '不得写 replay 审计');
        $this->assertSame(0, $this->auditCount('refresh_success'), '不得写刷新成功审计');
        $pending = (int) $this->pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
        $this->assertSame(0, $pending, '不得登记重放 pending');
    }
}
