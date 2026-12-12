<?php

namespace app\auth\Service;

use app\auth\Repository\SessionRepository;
use app\auth\Repository\UserRepository;
use app\auth\Support\Clock;
use app\auth\Support\Errors;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/** 密码：自助改密（撤全部会话）/ 管理员重置（强制改密标记）。 */
final class PasswordService
{
    public function __construct(
        private UserRepository $users,
        private SessionRepository $sessions,
        private AuditWriter $audit,
        private Clock $clock
    ) {
    }

    public function change(int $userId, string $old, string $new, string $requestId, string $ip, string $ua): void
    {
        $this->assertPolicy($new, $old);
        $utc = gmdate('Y-m-d H:i:s', $this->clock->now());

        Db::startTrans();
        try {
            $user = $this->users->lockById($userId);
            if ($user === null || !password_verify($old, (string) $user['password_hash'])) {
                Db::rollback();
                throw new ApiException(Errors::INVALID_CREDENTIALS, '原密码错误', 401);
            }
            if (password_verify($new, (string) $user['password_hash'])) {
                Db::rollback();
                throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '新密码不能与原密码相同', 422);
            }

            $this->users->updatePassword($userId, password_hash($new, PASSWORD_ARGON2ID), false, true, $utc);
            $this->sessions->revokeAllForUser($userId, 'password_changed', $utc);
            $this->audit->write([
                'event_type'    => 'password_changed',
                'actor_user_id' => $userId,
                'target_type'   => 'user',
                'target_id'     => (string) $userId,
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
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '密码修改失败', 503, null, $e);
        }
    }

    public function reset(int $actorId, int $userId, string $new, string $requestId, string $ip, string $ua): void
    {
        $this->assertPolicy($new, null);
        $utc = gmdate('Y-m-d H:i:s', $this->clock->now());

        Db::startTrans();
        try {
            $user = $this->users->lockById($userId);
            if ($user === null) {
                Db::rollback();
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
            }
            $this->users->updatePassword($userId, password_hash($new, PASSWORD_ARGON2ID), true, false, $utc);
            $this->sessions->revokeAllForUser($userId, 'password_changed', $utc);
            $this->audit->write([
                'event_type'    => 'password_reset_by_admin',
                'actor_user_id' => $actorId,
                'target_type'   => 'user',
                'target_id'     => (string) $userId,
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
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '密码重置失败', 503, null, $e);
        }
    }

    private function assertPolicy(string $new, ?string $old): void
    {
        $len = strlen($new);
        if ($len < 6 || $len > 12) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '新密码长度必须为 6–12', 422);
        }
        if ($old !== null && hash_equals($old, $new)) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '新密码不能与原密码相同', 422);
        }
    }
}