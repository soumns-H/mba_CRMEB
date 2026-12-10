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
use think\facade\Db;

/** Refresh 双阶段：宽限重试、轮换、重放识别（含 pending/熔断）。 */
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

        $s = $matches[0];
        $sid = (string) $s['id'];
        $now = $this->clock->now();
        $utc = gmdate('Y-m-d H:i:s', $now);

        if ($s['status'] !== 'active') {
            throw new ApiException(Errors::SESSION_REVOKED, '会话已失效', 401);
        }
        if (strtotime($s['absolute_expires_at'] . ' UTC') <= $now) {
            $this->sessions->revoke($sid, 'timeout', $utc);
            throw new ApiException(Errors::SESSION_REVOKED, '会话已过期', 401);
        }
        if ($now - strtotime($s['last_seen_at'] . ' UTC') > (int) config('auth.idle_ttl')) {
            $this->sessions->revoke($sid, 'timeout', $utc);
            throw new ApiException(Errors::SESSION_REVOKED, '会话已超时', 401);
        }

        $isCurrent = hash_equals((string) $s['current_token_hash'], $hash);

        if (!$isCurrent) {
            $rotatedAt = $s['rotated_at'] !== null ? strtotime($s['rotated_at'] . ' UTC') : 0;
            $withinGrace = $rotatedAt > 0
                && $now <= $rotatedAt + (int) config('auth.grace_seconds')
                && (int) $s['grace_used'] === 0;

            if ($withinGrace) {
                $this->sessions->useGrace($sid, $utc);
                $this->audit->write([
                    'event_type'    => 'refresh_grace',
                    'actor_user_id' => (int) $s['user_id'],
                    'target_type'   => 'session',
                    'target_id'     => $sid,
                    'result'        => 'success',
                    'request_id'    => $requestId,
                    'ip'            => $ip,
                    'user_agent'    => substr($ua, 0, 255),
                ]);
                return ['tokens' => $this->issuer->issue((int) $s['user_id'], $sid), 'refresh' => null];
            }

            $this->replay([$s], $hash, $requestId, $ip, $ua, 'prev_slot_reuse');
            throw new ApiException(Errors::REFRESH_REPLAY, '检测到刷新令牌重放', 401);
        }

        Db::startTrans();
        try {
            $user = $this->users->lockById((int) $s['user_id']);
            if ($user === null || (int) $user['status'] !== 1) {
                Db::rollback();
                throw new ApiException(Errors::SESSION_REVOKED, '会话已失效', 401);
            }

            $locked = $this->sessions->lockById($sid);
            if ($locked === null || $locked['status'] !== 'active'
                || !hash_equals((string) $locked['current_token_hash'], $hash)) {
                Db::rollback();
                throw $this->invalid();
            }

            $newRefresh = RefreshToken::generate();
            $this->sessions->rotate($sid, RefreshToken::hash($newRefresh), $utc);

            $tokens = $this->issuer->issue((int) $s['user_id'], $sid);
            $this->audit->write([
                'event_type'    => 'refresh_success',
                'actor_user_id' => (int) $s['user_id'],
                'target_type'   => 'session',
                'target_id'     => $sid,
                'result'        => 'success',
                'request_id'    => $requestId,
                'ip'            => $ip,
                'user_agent'    => substr($ua, 0, 255),
            ]);

            Db::commit();
        } catch (ApiException $e) {
            Db::rollback();
            throw $e;
        } catch (\Throwable $e) {
            Db::rollback();
            $this->trip($sid, (int) $s['user_id'], $hash, 'current_slot', $s['rotated_at'] ?? null, (int) ($s['grace_used'] ?? 0), $requestId, 'refresh_audit_failed');
            throw new ApiException(\app\support\ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证服务暂时不可用', 503, null, $e);
        }

        return ['tokens' => $tokens, 'refresh' => $newRefresh];
    }

    private function replay(array $sessions, string $hash, string $requestId, string $ip, string $ua, string $why): void
    {
        $sid = (string) $sessions[0]['id'];
        $userId = (int) $sessions[0]['user_id'];
        $rotation = $sessions[0]['rotated_at'] ?? null;
        $slot = 'prev';
        $this->trip($sid, $userId, $hash, $slot, $rotation, (int) ($sessions[0]['grace_used'] ?? 0), $requestId, 'refresh_replay');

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
                'result'        => 'failure',
                'request_id'    => $requestId,
                'operation_id'  => $this->operationId($sid, $hash, $slot, $rotation),
                'ip'            => $ip,
                'user_agent'    => substr($ua, 0, 255),
                'meta'          => json_encode(['reason' => $why], JSON_UNESCAPED_UNICODE),
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw new ApiException(\app\support\ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '认证服务暂时不可用', 503, null, $e);
        }

        $this->pending->delete($this->operationId($sid, $hash, $slot, $rotation));
    }

    private function trip(string $sid, int $userId, string $hash, string $slot, ?string $rotation, int $graceUsed, string $requestId, string $reason): void
    {
        $this->breaker->trip([
            'operation_id'        => $this->operationId($sid, $hash, $slot, $rotation),
            'intent_type'         => 'replay_candidate',
            'request_id'          => $requestId,
            'session_id'          => $sid,
            'user_id'             => $userId,
            'end_reason'          => $reason,
            'event_type'          => 'refresh_replay',
            'presented_token_hash' => $hash,
            'observed_hash_slot'  => $slot,
            'observed_rotated_at' => $rotation,
            'observed_grace_used' => $graceUsed,
            'created_at'          => gmdate('Y-m-d H:i:s', $this->clock->now()),
            'attempts'            => 0,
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