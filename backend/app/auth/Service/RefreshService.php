<?php

namespace app\auth\Service;

use app\auth\Repository\PendingOpRepository;
use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\Clock;
use app\auth\Support\Errors;
use app\auth\Support\JwtIssuer;
use app\auth\Support\RefreshToken;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * Refresh 状态机（T04 §2.4）。
 *
 * 锁顺序（全项目统一）：用户锁 -> Session 锁。
 * 锁外读取只用于定位会话；最终判定一律使用事务内 lockById() 快照。
 */
final class RefreshService
{
    public function __construct(
        private SessionRepository $sessions,
        private UserRepository $users,
        private JwtIssuer $issuer,
        private Breaker $breaker,
        private PendingOpRepository $pending,
        private AuditWriter $audit,
        private Clock $clock
    ) {
    }

    public function refresh(string $token, string $ip, string $ua, string $requestId): array
    {
        if (!RefreshToken::formatOk($token)) {
            throw $this->invalid();
        }

        $hash = RefreshToken::hash($token);
        $matches = $this->sessions->findByHash($hash);
        if (count($matches) === 0) {
            throw $this->invalid();
        }
        if (count($matches) > 1) {
            $this->replay($matches, $hash, $requestId, $ip, $ua, 'ambiguous_slot');
            throw new ApiException(Errors::REFRESH_REPLAY, '检测到刷新令牌重放', 401);
        }

        $sid = (string) $matches[0]['id'];
        $userId = (int) $matches[0]['user_id'];
        $timeoutPhase = false;

        Db::startTrans();
        try {
            // B4 / B5：用户锁（必须在 Session 锁之前）
            $user = $this->users->lockById($userId);
            if ($user === null || (int) $user['status'] !== 1) {
                throw new ApiException(Errors::SESSION_REVOKED, '会话已失效', 401);
            }

            // Session 锁：锁内最新快照
            $s = $this->sessions->lockById($sid);
            if ($s === null) {
                throw $this->invalid();
            }
            if ($s['status'] !== 'active') {
                throw new ApiException(Errors::SESSION_REVOKED, '会话已失效', 401);
            }

            // T04 §1.3：锁内重新取得 UTC 时间，不得复用进锁前快照
            $now = $this->clock->now();
            $utc = gmdate('Y-m-d H:i:s', $now);

            $absolute = strtotime($s['absolute_expires_at'] . ' UTC');
            $idle = $now - strtotime($s['last_seen_at'] . ' UTC');
            if ($absolute <= $now || $idle >= (int) config('auth.idle_ttl')) {
                $reason = $absolute <= $now ? 'absolute_timeout' : 'idle_timeout';
                $timeoutPhase = true;
                $this->sessions->expire($sid, $reason, $utc);
                $this->audit->write(array_merge(
                    $this->auditRow($userId, $sid, 'session_timeout', $requestId, $ip, $ua),
                    ['meta' => json_encode(['reason' => $reason], JSON_UNESCAPED_UNICODE)]
                ));
                Db::commit();
                throw new ApiException(Errors::SESSION_REVOKED, '会话已超时', 401);
            }

            // 旧 Cookie 也必须遵守续期时限。拒绝续期不提前终止 Session。
            if ($idle >= (int) config('auth.refresh_ttl')) {
                throw new ApiException(Errors::TOKEN_EXPIRED, '刷新令牌已过期，请重新登录', 401);
            }

            // T04 §14 AE：prev 存在但 rotated_at 为 NULL → 503，不判重放
            if ($s['prev_token_hash'] !== null && $s['rotated_at'] === null) {
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证数据异常', 503);
            }

            $currentHash = (string) $s['current_token_hash'];

            // S1：current 命中 → 正常轮换
            if (hash_equals($currentHash, $hash)) {
                $newRefresh = RefreshToken::generate();
                $this->sessions->rotate($sid, RefreshToken::hash($newRefresh), $utc);
                $tokens = $this->issuer->issue($userId, $sid);
                $this->audit->write($this->auditRow($userId, $sid, 'refresh_success', $requestId, $ip, $ua));
                Db::commit();
                return ['tokens' => $tokens, 'refresh' => $newRefresh];
            }

            // S2：prev 命中且在宽限窗口 → 完整轮换（current := N2，prev 不变）
            if ($s['prev_token_hash'] !== null && hash_equals((string) $s['prev_token_hash'], $hash)) {
                $rotatedAt = $s['rotated_at'] !== null ? strtotime($s['rotated_at'] . ' UTC') : 0;
                $within = $rotatedAt > 0
                    && $now <= $rotatedAt + (int) config('auth.grace_seconds')
                    && (int) $s['grace_used'] === 0;

                if ($within) {
                    $newRefresh = RefreshToken::generate();
                    $rows = $this->sessions->rotateGrace(
                        $sid,
                        $currentHash,
                        (string) $s['prev_token_hash'],
                        RefreshToken::hash($newRefresh),
                        $utc
                    );
                    if ($rows !== 1) {
                        throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证状态并发冲突', 503);
                    }

                    $tokens = $this->issuer->issue($userId, $sid);
                    $this->audit->write($this->auditRow($userId, $sid, 'refresh_success', $requestId, $ip, $ua));
                    Db::commit();
                    return ['tokens' => $tokens, 'refresh' => $newRefresh];
                }
            }
        } catch (ApiException $e) {
            $this->safeRollback();
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            if ($timeoutPhase) {
                // 超时审计失败：回滚终止，返回 503；不进入 pending/持久熔断
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证服务暂时不可用', 503, null, $e);
            }
            $this->trip($sid, $userId, $hash, 'current', $matches[0]['rotated_at'] ?? null, (int) ($matches[0]['grace_used'] ?? 0), $requestId, 'refresh_audit_failed');
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证服务暂时不可用', 503, null, $e);
        }

        // 锁内事实未能匹配任何合法分支：prev 复用且超宽限/已用宽限 → 确认重放
        $this->replay($matches, $hash, $requestId, $ip, $ua, 'prev_slot_reuse');
        throw new ApiException(Errors::REFRESH_REPLAY, '检测到刷新令牌重放', 401);
    }

    private function safeRollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }

    private function auditRow(int $userId, string $sid, string $event, string $requestId, string $ip, string $ua): array
    {
        return [
            'event_type'    => $event,
            'actor_user_id' => $userId,
            'target_type'   => 'session',
            'target_id'     => $sid,
            'result'        => 'success',
            'request_id'    => $requestId,
            'ip'            => $ip,
            'user_agent'    => substr($ua, 0, 255),
        ];
    }

    private function replay(array $sessions, string $hash, string $requestId, string $ip, string $ua, string $why): void
    {
        $sid = (string) $sessions[0]['id'];
        $userId = (int) $sessions[0]['user_id'];
        $rotation = $sessions[0]['rotated_at'] ?? null;

        $this->trip($sid, $userId, $hash, 'prev', $rotation, (int) ($sessions[0]['grace_used'] ?? 0), $requestId, 'replay_detected');

        Db::startTrans();
        try {
            foreach ($sessions as $s) {
                if ($s['status'] === 'active') {
                    $this->sessions->revoke((string) $s['id'], 'replay_detected', gmdate('Y-m-d H:i:s', $this->clock->now()));
                }
            }
            $this->audit->write([
                'event_type'    => 'refresh_replay',
                'actor_user_id' => $userId,
                'target_type'   => 'session',
                'target_id'     => $sid,
                'result'        => 'success',
                'request_id'    => $requestId,
                'operation_id'  => $this->operationId($sid, $hash, 'prev', $rotation),
                'ip'            => $ip,
                'user_agent'    => substr($ua, 0, 255),
                'meta'          => json_encode(['reason' => 'replay_detected'], JSON_UNESCAPED_UNICODE),
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证服务暂时不可用', 503, null, $e);
        }

        $this->pending->delete($this->operationId($sid, $hash, 'prev', $rotation));
    }

    private function trip(string $sid, int $userId, string $hash, string $slot, ?string $rotation, int $graceUsed, string $requestId, string $reason): void
    {
        $this->breaker->trip([
            'operation_id'         => $this->operationId($sid, $hash, $slot, $rotation),
            'intent_type'          => 'replay_candidate',
            'request_id'           => $requestId,
            'session_id'           => $sid,
            'user_id'              => $userId,
            'actor_user_id'        => $userId,
            'end_reason'           => $reason,
            'event_type'           => 'refresh_replay',
            'presented_token_hash' => $hash,
            'observed_hash_slot'   => $slot,
            'observed_rotated_at'  => $rotation,
            'observed_grace_used'  => $graceUsed,
            'created_at'           => gmdate('Y-m-d H:i:s', $this->clock->now()),
            'attempts'             => 0,
        ]);
    }

    private function operationId(string $sid, string $hash, string $slot, ?string $rotation): string
    {
        return hash('sha256', implode('|', [$sid, $hash, 'replay_candidate', $slot, (string) $rotation]));
    }

    private function invalid(): ApiException
    {
        return new ApiException(Errors::TOKEN_INVALID, '刷新令牌无效', 401);
    }
}
