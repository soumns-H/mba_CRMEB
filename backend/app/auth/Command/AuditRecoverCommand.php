<?php

namespace app\auth\Command;

use app\auth\Repository\AuditRepository;
use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Service\Breaker;
use app\auth\Support\SystemAccount;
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
        $auditWriter = app(\app\auth\Service\AuditWriter::class);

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

                $intent = (string) $op['intent_type'];
                if (!in_array($intent, ['replay_candidate', 'admin_revoke'], true)) {
                    Db::rollback();
                    $blocked++;
                    continue;
                }

                // 重试上限：单条连续失败 5 次后停止机会式重试
                if ((int) ($op['attempts'] ?? 0) >= 5) {
                    Db::rollback();
                    $blocked++;
                    continue;
                }

                $existing = $auditRepo->byOperation($operationId, true);

                if ($intent === 'admin_revoke') {
                    $verdict = $this->recoverAdminRevoke($op, $existing, $users, $sessions, $auditWriter);
                    if ($verdict === 'done') {
                        Db::commit();
                        $pendingRepo->delete($operationId);
                        $revoked++;
                    } elseif ($verdict === 'cancelled') {
                        $pendingRepo->delete($operationId);
                        Db::commit();
                        $cancelled++;
                    } else {
                        Db::rollback();
                        $pendingRepo->incrementAttempts($operationId);
                        $blocked++;
                    }
                    continue;
                }

                // 2) replay_candidate：已有审计 → 一致性核对
                if ($existing !== null) {
                    if ($this->consistencyOk($op, $existing, $sessions)) {
                        $pendingRepo->delete($operationId);
                        Db::commit();
                        $cancelled++;
                    } else {
                        Db::rollback();
                        $pendingRepo->incrementAttempts($operationId);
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
                    $auditWriter->write([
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
                // 异常路径同样累计 attempts（T04 §7.5.3）；计数失败不得删除 pending 或释放熔断
                try {
                    $pendingRepo->incrementAttempts((string) $row['operation_id']);
                } catch (\Throwable $countError) {
                    $output->writeln('<error>attempts update failed: ' . $row['operation_id'] . '</error>');
                }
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

    /**
     * admin_revoke 恢复：锁内复核后决定撤销 / already_terminated / blocked。
     * @return string done|cancelled|blocked
     */
    private function recoverAdminRevoke(
        array $op,
        ?array $audit,
        \app\auth\Repository\UserRepository $users,
        \app\auth\Repository\SessionRepository $sessions,
        \app\auth\Service\AuditWriter $auditWriter
    ): string {
        $uid = (int) $op['user_id'];
        $sid = (string) $op['session_id'];
        $actor = $op['actor_user_id'];

        if ($actor === null || (int) $actor <= 0) {
            return 'blocked';
        }

        // 锁顺序：User -> Session（操作者与目标用户都需锁定时按 ID 升序，避免死锁）
        $ids = [(int) $actor, $uid];
        sort($ids);
        $locked = [];
        foreach (array_unique($ids) as $id) {
            $locked[$id] = $users->lockById($id);
        }
        if ($locked[(int) $actor] === null || $locked[$uid] === null) {
            return 'blocked';
        }

        $session = $sessions->lockById($sid);
        if ($session === null || (int) $session['user_id'] !== $uid) {
            return 'blocked';
        }

        $status = (string) $session['status'];
        $endReason = (string) ($session['end_reason'] ?? '');
        if (!in_array($status, ['active', 'revoked', 'expired'], true)) {
            return 'blocked';
        }

        // pending 自身声明校验：无论是否存在审计都必须先通过
        if (!$this->adminPendingValid($op, $session)) {
            return 'blocked';
        }

        if ($audit !== null) {
            return $this->adminConsistencyOk($op, $audit, $session) ? 'done' : 'blocked';
        }

        if ($status === 'active') {
            // 旧版尚未执行的管理员强制下线请求也要遵守内置账号保护。
            if (SystemAccount::isAdmin($locked[$uid]['username'])) {
                return 'cancelled';
            }
            $sessions->revoke($sid, 'admin_revoked', gmdate('Y-m-d H:i:s'));
            $auditWriter->write($this->adminAuditRow($op, 'admin_revoked', null));
            return 'done';
        }

        if ($endReason === '') {
            return 'blocked';
        }
        $auditWriter->write($this->adminAuditRow($op, 'already_terminated', $endReason));
        return 'done';
    }

    private function adminAuditRow(array $op, string $reason, ?string $fromReason): array
    {
        $meta = ['reason' => $reason];
        if ($fromReason !== null) {
            $meta['from_reason'] = $fromReason;
        }

        return [
            'event_type'    => 'session_revoked',
            'actor_user_id' => (int) $op['actor_user_id'],
            'target_type'   => 'session',
            'target_id'     => (string) $op['session_id'],
            'result'        => 'success',
            'request_id'    => (string) $op['request_id'],
            'operation_id'  => (string) $op['operation_id'],
            'ip'            => '',
            'user_agent'    => '',
            'meta'          => json_encode($meta, JSON_UNESCAPED_UNICODE),
        ];
    }

    /** pending 自身声明校验（有审计/无审计两条路径共用）。 */
    private function adminPendingValid(array $op, array $session): bool
    {
        return (string) $op['intent_type'] === 'admin_revoke'
            && (string) ($op['event_type'] ?? '') === 'session_revoked'
            && (string) ($op['end_reason'] ?? '') === 'admin_revoked'
            && $op['actor_user_id'] !== null && (int) $op['actor_user_id'] > 0
            && (string) $op['session_id'] === (string) $session['id']
            && (int) $op['user_id'] === (int) $session['user_id']
            && preg_match('/^[0-9a-f]{64}$/', (string) $op['operation_id']) === 1
            && preg_match('/^[A-Za-z0-9_-]{8,64}$/', (string) ($op['request_id'] ?? '')) === 1;
    }

    /** admin_revoke 已有审计的一致性核对。 */
    private function adminConsistencyOk(array $op, array $audit, array $session): bool
    {
        // pending 自身声明的完整性（T04 §7.5.3）
        if ((string) $op['intent_type'] !== 'admin_revoke'
            || (string) ($op['event_type'] ?? '') !== 'session_revoked'
            || (string) ($op['end_reason'] ?? '') !== 'admin_revoked'
            || $op['actor_user_id'] === null || (int) $op['actor_user_id'] <= 0
            || (string) $op['session_id'] !== (string) $session['id']
            || (int) $op['user_id'] !== (int) $session['user_id']) {
            return false;
        }

        $expected = [
            'operation_id'  => (string) $op['operation_id'],
            'event_type'    => 'session_revoked',
            'target_type'   => 'session',
            'target_id'     => (string) $op['session_id'],
            'actor_user_id' => (int) $op['actor_user_id'],
            'request_id'    => (string) $op['request_id'],
            'result'        => 'success',
        ];
        foreach ($expected as $field => $value) {
            if ((string) ($audit[$field] ?? '') !== (string) $value) {
                return false;
            }
        }

        $meta = json_decode((string) ($audit['meta'] ?? ''), true);
        if (!is_array($meta)) {
            return false;
        }
        $reason = (string) ($meta['reason'] ?? '');
        $status = (string) $session['status'];
        $endReason = (string) ($session['end_reason'] ?? '');

        if ($reason === 'admin_revoked') {
            return $status === 'revoked' && $endReason === 'admin_revoked';
        }
        if ($reason === 'already_terminated') {
            return in_array($status, ['revoked', 'expired'], true)
                && (string) ($meta['from_reason'] ?? '') === $endReason;
        }

        return false;
    }
}
