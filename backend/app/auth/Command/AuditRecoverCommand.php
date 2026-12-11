<?php

namespace app\auth\Command;

use app\auth\Repository\AuditRepository;
use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Service\Breaker;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

/**
 * Pending 恢复（T04 §7.5.3 / R84 / R88）。
 *
 * 顺序：pending 行锁 → 审计行锁与一致性核对 → intent 分派 → User 锁 → Session 锁 → 锁内事实复核。
 * 缺失/归属异常/时间异常 → 保留 pending 并保持熔断；已终止/禁用/摘要换代/超期/宽限有效 → 取消候选。
 * 只有确认 B9 才撤销 + 写 refresh_replay 审计（result=success, meta.reason=end_reason）。
 */
final class AuditRecoverCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('auth:audit-recover')->setDescription('Recover pending auth operations (T04 R84/R88)');
    }

    protected function execute(Input $input, Output $output): int
    {
        $pendingRepo = app(PendingOpRepository::class);
        $auditRepo = app(AuditRepository::class);
        $sessions = app(SessionRepository::class);
        $users = app(UserRepository::class);

        $revoked = 0;
        $cancelled = 0;
        $blocked = 0;
        $failed = 0;

        foreach ($pendingRepo->all() as $row) {
            Db::startTrans();
            try {
                $op = $pendingRepo->lockOp((string) $row['operation_id']);
                if ($op === null) {
                    Db::commit();
                    continue;
                }

                $operationId = (string) $op['operation_id'];

                // 1) 先确定是否本轮处理范围；未知 intent 不得被顺手清理
                if ((string) $op['intent_type'] !== 'replay_candidate') {
                    Db::rollback();
                    $blocked++;
                    continue;
                }

                // 2) 已有审计 → 一致性核对
                $existing = $auditRepo->byOperation($operationId, true);
                if ($existing !== null) {
                    if ($this->consistencyOk($op, $existing, $sessions)) {
                        $pendingRepo->delete($operationId);
                        Db::commit();
                        $cancelled++;
                    } else {
                        Db::rollback();
                        $blocked++;
                    }
                    continue;
                }

                // 3) 业务锁：User → Session
                $userId = (int) $op['user_id'];
                $sid = (string) $op['session_id'];
                $user = $users->lockById($userId);
                $session = $sessions->lockById($sid);

                $verdict = $this->judgeReplay($op, $user, $session);

                if ($verdict === 'confirmed') {
                    $nowUtc = gmdate('Y-m-d H:i:s');
                    $sessions->revoke($sid, 'replay_detected', $nowUtc);
                    $auditRepo->insert([
                        'event_type'    => 'refresh_replay',
                        'actor_user_id' => $userId,
                        'target_type'   => 'session',
                        'target_id'     => $sid,
                        'result'        => 'success',
                        'request_id'    => (string) $op['request_id'],
                        'operation_id'  => $operationId,
                        'ip'            => '',
                        'user_agent'    => '',
                        'meta'          => json_encode(['reason' => (string) $op['end_reason']], JSON_UNESCAPED_UNICODE),
                    ]);
                    Db::commit();
                    $pendingRepo->delete($operationId);
                    $revoked++;
                    continue;
                }

                if ($verdict === 'invalid') {
                    Db::commit();
                    $pendingRepo->delete($operationId);
                    $cancelled++;
                    continue;
                }

                Db::rollback();
                $blocked++;
            } catch (\Throwable $e) {
                Db::rollback();
                $failed++;
                $output->writeln('<error>failed: ' . $row['operation_id'] . ' ' . $e->getMessage() . '</error>');
            }
        }

        $remaining = $pendingRepo->count();
        $released = false;
        if ($remaining === 0 && $blocked === 0 && $failed === 0) {
            $released = app(Breaker::class)->tryRelease();
        }

        $output->writeln(
            "revoked={$revoked} cancelled={$cancelled} blocked={$blocked} failed={$failed} "
            . "remaining={$remaining} released=" . ($released ? 'yes' : 'no')
        );

        return ($blocked === 0 && $failed === 0 && $remaining === 0 && $released) ? 0 : 1;
    }

    /**
     * 锁内事实复核（R88 顺序）。
     * @return string confirmed|invalid|blocked
     */
    private function judgeReplay(array $op, ?array $user, ?array $session): string
    {
        // 1) Session 存在性 / 归属 / 既有终态
        if ($session === null) {
            return 'blocked';
        }
        if ((int) $session['user_id'] !== (int) $op['user_id']) {
            return 'blocked';
        }
        if ($session['status'] !== 'active') {
            return 'invalid';
        }

        // 2) 用户存在性 / 启用
        if ($user === null) {
            return 'blocked';
        }
        if ((int) $user['status'] !== 1) {
            return 'invalid';
        }

        // 3) 摘要定位：仍须是 prev
        $presented = (string) ($op['presented_token_hash'] ?? '');
        if ($presented === '') {
            return 'invalid';
        }
        if (hash_equals((string) $session['current_token_hash'], $presented)) {
            return 'invalid';
        }
        if ($session['prev_token_hash'] === null
            || !hash_equals((string) $session['prev_token_hash'], $presented)) {
            return 'invalid';
        }

        // 4) 绝对 / 空闲超期：CLI 不做业务清理
        $now = time();
        if (strtotime($session['absolute_expires_at'] . ' UTC') <= $now) {
            return 'invalid';
        }
        if ($now - strtotime($session['last_seen_at'] . ' UTC') >= (int) config('auth.idle_ttl')) {
            return 'invalid';
        }

        // 5) rotated_at / Δ
        if ($session['rotated_at'] === null) {
            return 'blocked';
        }
        $rotatedAt = strtotime($session['rotated_at'] . ' UTC');
        if ($rotatedAt === false) {
            return 'blocked';
        }
        $delta = $now - $rotatedAt;
        if ($delta < 0) {
            return 'blocked';
        }

        // 6) 宽限仍有效 → 候选不成立
        if ((int) $session['grace_used'] === 0 && $delta <= (int) config('auth.grace_seconds')) {
            return 'invalid';
        }

        return 'confirmed';
    }

    /** 已有审计的一致性核对（R61/R77/R89）。 */
    private function consistencyOk(array $op, array $audit, SessionRepository $sessions): bool
    {
        $expected = [
            'operation_id'  => (string) $op['operation_id'],
            'event_type'    => 'refresh_replay',
            'target_type'   => 'session',
            'target_id'     => (string) $op['session_id'],
            'actor_user_id' => (int) ($op['actor_user_id'] ?? $op['user_id']),
            'request_id'    => (string) $op['request_id'],
            'result'        => 'success',
        ];
        foreach ($expected as $field => $value) {
            $actual = $audit[$field] ?? null;
            if ($field === 'actor_user_id' || $field === 'operation_id') {
                if ((string) $actual !== (string) $value) {
                    return false;
                }
                continue;
            }
            if ((string) $actual !== (string) $value) {
                return false;
            }
        }

        $meta = json_decode((string) ($audit['meta'] ?? ''), true);
        if (!is_array($meta) || (string) ($meta['reason'] ?? '') !== (string) $op['end_reason']) {
            return false;
        }

        $session = $sessions->findById((string) $op['session_id']);
        if ($session === null || $session['status'] !== 'revoked' || $session['end_reason'] !== 'replay_detected') {
            return false;
        }

        return true;
    }
}
