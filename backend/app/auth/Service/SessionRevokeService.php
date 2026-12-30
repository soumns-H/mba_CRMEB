<?php

namespace app\auth\Service;

use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\Clock;
use app\auth\Support\SystemAccount;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 管理员单会话撤销（T04 §7.5.2 / §10.3）。
 *
 * 撤销与审计在同一事务内提交。只有事务失败才登记待恢复操作并熔断。
 */
final class SessionRevokeService
{
    public function __construct(
        private UserRepository $users,
        private SessionRepository $sessions,
        private Breaker $breaker,
        private AuditWriter $audit,
        private Clock $clock
    ) {
    }

    public function adminRevoke(int $actorId, int $uid, string $sid, string $requestId, string $ip, string $ua): void
    {
        $operationId = $this->operationId($uid, $sid, $actorId, $requestId);

        $utc = gmdate('Y-m-d H:i:s', $this->clock->now());

        $validated = false;
        Db::startTrans();
        try {
            // 锁顺序：User -> Session
            $lockedUser = $this->users->lockById($uid);
            $lockedSession = $this->sessions->lockById($sid);

            if ($lockedUser === null || $lockedSession === null
                || (int) $lockedSession['user_id'] !== $uid) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '目标用户或会话不存在', 404);
            }

            if (SystemAccount::isAdmin($lockedUser['username'])) {
                throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '系统管理员 admin 不可强制下线', 422);
            }

            $validated = true;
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
        } catch (\Throwable $e) {
            $this->safeRollback();
            // 无效目标或受保护账号不产生撤销意图。
            if ($e instanceof ApiException && $e->getHttpStatus() < 500) {
                throw $e;
            }
            if (!$validated) {
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '无法核实会话归属', 503, null, $e);
            }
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
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '管理员撤销失败', 503, null, $e);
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
