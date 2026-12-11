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
 * Pending 恢复（T04 R84）。
 *
 * 规则：
 *  - 只处理 replay_candidate；其他意图保持 pending（批次 3 再处理 admin_revoke）。
 *  - 锁顺序：User -> Session。
 *  - 锁内重读事实，重跑 B1–B11 相关判定；只有 B9 仍成立才撤销 + 写 refresh_replay 审计。
 *  - 候选不成立：仅删除 pending，不写重放审计、不撤销。
 *  - 异常/数据异常/审计失败：保留 pending，保持 tripped。
 *  - 幂等：已存在同 operation_id 审计时，仅清理 pending。
 */
final class AuditRecoverCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('auth:audit-recover')->setDescription('Recover pending auth operations (T04 R84)');
    }

    protected function execute(Input $input, Output $output): int
    {
        $pendingRepo = app(PendingOpRepository::class);
        $auditRepo = app(AuditRepository::class);
        $sessions = app(SessionRepository::class);
        $users = app(UserRepository::class);

        $rows = $pendingRepo->all();
        $revoked = 0;
        $cancelled = 0;
        $blocked = 0;
        $failed = 0;

        foreach ($rows as $row) {
            Db::startTrans();
            try {
                $op = $pendingRepo->lockOp((string) $row['operation_id']);
                if ($op === null) {
                    Db::commit();
                    continue;
                }

                $operationId = (string) $op['operation_id'];

                // 幂等：审计已存在 → 已完成，仅清理 pending
                if ($auditRepo->byOperation($operationId, true) !== null) {
                    $pendingRepo->delete($operationId);
                    Db::commit();
                    $cancelled++;
                    continue;
                }

                if ((string) $op['intent_type'] !== 'replay_candidate') {
                    Db::rollback();
                    $blocked++;
                    continue;
                }

                $userId = (int) $op['user_id'];
                $sid = (string) $op['session_id'];

                // 锁顺序：User -> Session
                $user = $users->lockById($userId);
                $session = $sessions->lockById($sid);

                $verdict = $this->judgeReplay($op, $user, $session);

                if ($verdict === 'confirmed') {
                    $nowUtc = gmdate('Y-m-d H:i:s');
                    if ($session['status'] === 'active') {
                        $sessions->revoke($sid, 'replay_detected', $nowUtc);
                    }
                    $auditRepo->insert([
                        'event_type'    => 'refresh_replay',
                        'actor_user_id' => $userId,
                        'target_type'   => 'session',
                        'target_id'     => $sid,
                        'result'        => 'failure',
                        'request_id'    => (string) $op['request_id'],
                        'operation_id'  => $operationId,
                        'ip'            => '',
                        'user_agent'    => '',
                        'meta'          => json_encode(['recovered' => true], JSON_UNESCAPED_UNICODE),
                    ]);
                    $pendingRepo->delete($operationId);
                    Db::commit();
                    $revoked++;
                    continue;
                }

                if ($verdict === 'invalid') {
                    $pendingRepo->delete($operationId);
                    Db::commit();
                    $cancelled++;
                    continue;
                }

                // blocked：数据异常，保留 pending 与熔断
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
     * 锁内事实判定。
     * @return string confirmed|invalid|blocked
     */
    private function judgeReplay(array $op, ?array $user, ?array $session): string
    {
        if ($session === null || $user === null) {
            return 'invalid';   // 会话或用户已不存在：事实已不成立
        }
        if ((int) $user['status'] !== 1) {
            return 'invalid';   // B5 用户禁用
        }
        if ($session['status'] !== 'active') {
            return 'invalid';   // 会话已终止
        }

        $presented = (string) ($op['presented_token_hash'] ?? '');
        $prev = $session['prev_token_hash'];
        if ($presented === '' || $prev === null || !hash_equals((string) $prev, $presented)) {
            return 'invalid';   // 呈现的令牌已不是 prev 槽
        }

        if ($session['rotated_at'] === null) {
            return 'blocked';   // T04 §14 AE：数据异常，保留待人工处理
        }

        $rotatedAt = strtotime($session['rotated_at'] . ' UTC');
        $grace = (int) config('auth.grace_seconds');
        $now = time();

        // 仍在宽限窗口且未使用 grace → 候选不成立（合法 S2 重试）
        if ((int) $session['grace_used'] === 0 && $now <= $rotatedAt + $grace) {
            return 'invalid';
        }

        return 'confirmed';
    }
}
