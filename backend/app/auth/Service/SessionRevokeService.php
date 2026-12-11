<?php

namespace app\auth\Service;

use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\Clock;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 管理员单会话撤销（T04 §7.5.2 / §10.3）。
 *
 * 意图先行：trip(pending + breaker) → 业务事务（User 锁 → Session 锁）→ 审计同事务 → 提交 → 删除 pending。
 * 失败保留 pending 与熔断，由 auth:audit-recover 收敛。
 */
final class SessionRevokeService
{
    public function __construct(
        private UserRepository $users,
        private SessionRepository $sessions,
        private Breaker $breaker,
        private PendingOpRepository $pending,
        private AuditWriter $audit,
        private Clock $clock
    ) {
    }

    public function adminRevoke(int $actorId, int $uid, string $sid, string $requestId, string $ip, string $ua): void
    {
        // 只读预检：明显无效直接 404，不登记 pending
        $user = $this->users->findById($uid);
        $session = $this->sessions->findById($sid);
        if ($user === null || $session === null || (int) $session['user_id'] !== $uid) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '目标用户或会话不存在', 404);
        }

        $operationId = $this->operationId($uid, $sid, $actorId, $requestId);

        $this->breaker->trip([
            'operation_id'         => $operationId,
            'intent_type'          => 'admin_revoke',
            'request_id'           => $requestId,
            'session_id'           => $sid,
            'user_id'              => $uid,
            'actor_user_id'        => $actorId,
            'end_reason'           => 'admin_revoked',
            'event_type'           => 'session_revoked',
            'presented_token_hash' => null,
            'observed_hash_slot'   => null,
            'observed_rotated_at'  => null,
            'observed_grace_used'  => null,
            'created_at'           => gmdate('Y-m-d H:i:s', $this->clock->now()),
            'attempts'             => 0,
        ]);

        $utc = gmdate('Y-m-d H:i:s', $this->clock->now());

        Db::startTrans();
        try {
            // 锁顺序：User -> Session
            $lockedUser = $this->users->lockById($uid);
            $lockedSession = $this->sessions->lockById($sid);

            if ($lockedUser === null || $lockedSession === null
                || (int) $lockedSession['user_id'] !== $uid) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '目标用户或会话不存在', 404);
            }

            if ($lockedSession['status'] === 'active') {
                $this->sessions->revoke($sid, 'admin_revoked', $utc);
                $this->audit->write($this->row($operationId, $actorId, $sid, 'admin_revoked', null, $requestId, $ip, $ua));
            } else {
                $fromReason = (string) ($lockedSession['end_reason'] ?? '');
                if ($fromReason === '' || !in_array($lockedSession['status'], ['revoked', 'expired'], true)) {
                    throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '会话状态异常', 503);
                }
                $this->audit->write($this->row($operationId, $actorId, $sid, 'already_terminated', $fromReason, $requestId, $ip, $ua));
            }

            Db::commit();
        } catch (ApiException $e) {
            $this->safeRollback();
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '管理员撤销失败', 503, null, $e);
        }

        // 业务已提交；删除 pending 失败也不回滚，交由恢复命令一致性核对清理
        try {
            $this->pending->delete($operationId);
        } catch (\Throwable $ignored) {
        }
    }

    public function operationId(int $uid, string $sid, int $actorId, string $requestId): string
    {
        return hash('sha256', implode('|', ['admin_revoke', $uid, $sid, $actorId, $requestId]));
    }

    private function row(
        string $operationId,
        int $actorId,
        string $sid,
        string $reason,
        ?string $fromReason,
        string $requestId,
        string $ip,
        string $ua
    ): array {
        $meta = ['reason' => $reason];
        if ($fromReason !== null) {
            $meta['from_reason'] = $fromReason;
        }

        return [
            'event_type'    => 'session_revoked',
            'actor_user_id' => $actorId,
            'target_type'   => 'session',
            'target_id'     => $sid,
            'result'        => 'success',
            'request_id'    => $requestId,
            'operation_id'  => $operationId,
            'ip'            => $ip,
            'user_agent'    => substr($ua, 0, 255),
            'meta'          => json_encode($meta, JSON_UNESCAPED_UNICODE),
        ];
    }

    private function safeRollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }
}
