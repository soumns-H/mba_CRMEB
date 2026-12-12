<?php

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\system\Repository\UserRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 用户管理（T06-2）。事务唯一开启者；超管成员变更统一锁超管角色行。
 */
final class UserService
{
    private const USERNAME_PATTERN = '/^[a-z0-9._-]{3,64}$/';

    public function __construct(
        private UserRepository $repo,
        private AuditWriter $audit
    ) {
    }

    public function list(?string $keyword, ?string $status, string $page, string $pageSize): array
    {
        $p = $this->positiveInt($page, 1, 'page');
        $s = $this->positiveInt($pageSize, 20, 'page_size');
        if ($s > 100) {
            throw $this->invalid('page_size 不得超过 100');
        }
        $statusValue = null;
        if ($status !== null && $status !== '') {
            if (!in_array($status, ['0', '1'], true)) {
                throw $this->invalid('status 非法');
            }
            $statusValue = (int) $status;
        }

        $result = $this->repo->search($keyword, $statusValue, $p, $s);
        return [
            'list' => array_map(fn (array $row): array => $this->mapUser($row), $result['rows']),
            'total' => $result['total'],
            'page' => $p,
            'page_size' => $s,
        ];
    }

    public function detail(string $id): array
    {
        $user = $this->repo->findById($this->userId($id));
        if ($user === null) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
        }
        return [...$this->mapUser($user), 'role_ids' => $this->repo->roleIds((int) $user['id'])];
    }

    public function create(int $actorId, string $requestId, string $ip, string $ua, array $input): array
    {
        $username = strtolower(trim((string) ($input['username'] ?? '')));
        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            throw $this->invalid('username 必须为 3–64 位小写字母/数字/点/下划线/连字符');
        }
        $nickname = $this->nickname($input['nickname'] ?? null);
        $password = (string) ($input['password'] ?? '');
        $this->passwordPolicy($password);

        if ($this->repo->findByUsername($username) !== null) {
            throw new ApiException(ErrorCode::COMMON_CONFLICT, 'username 已存在', 409);
        }

        // 哈希在事务开启前计算，减少持锁时间
        $hash = password_hash($password, PASSWORD_ARGON2ID);

        Db::startTrans();
        try {
            $id = $this->repo->insert([
                'username' => $username,
                'password_hash' => $hash,
                'nickname' => $nickname,
                'status' => 1,
                'must_change_password' => 1,
            ]);
            $this->audit($actorId, $requestId, $ip, $ua, 'user_created', $id, null);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            if (str_contains($e->getMessage(), '1062')) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, 'username 已存在', 409);
            }
            throw $this->wrap($e);
        }

        return $this->detail((string) $id);
    }

    public function update(int $actorId, string $requestId, string $ip, string $ua, string $id, array $input): array
    {
        $userId = $this->userId($id);
        $nickname = $this->nickname($input['nickname'] ?? null);

        Db::startTrans();
        try {
            $user = $this->repo->lockById($userId);
            if ($user === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
            }
            if ((string) ($user['nickname'] ?? '') === $nickname) {
                Db::commit();
                return $this->detail((string) $userId);
            }
            $this->repo->update($userId, ['nickname' => $nickname]);
            $this->audit($actorId, $requestId, $ip, $ua, 'user_updated', $userId, ['changed_fields' => 'nickname']);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $userId);
    }

    public function changeStatus(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $status): array
    {
        $userId = $this->userId($id);
        if (!in_array($status, ['0', '1', 0, 1], true)) {
            throw $this->invalid('status 非法');
        }
        $target = (int) $status;
        $utc = gmdate('Y-m-d H:i:s');

        Db::startTrans();
        try {
            // 统一锁序：sys_user → 超管角色 → auth_session
            $user = $this->repo->lockById($userId);
            if ($user === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
            }
            $super = $this->repo->superRole(true);
            if ($super === null) {
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '超管角色缺失，拒绝操作', 503);
            }

            if ((int) $user['status'] === $target) {
                Db::commit();
                return $this->detail((string) $userId);
            }

            $isSuperBound = $this->repo->hasRole($userId, (int) $super['id']) && (int) $super['status'] === 1;

            if ($target === 1) {
                if ($isSuperBound && !$this->isEffectiveSuper($actorId, $super)) {
                    throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '仅有效超管可启用绑定超管角色的用户', 403);
                }
                $this->repo->update($userId, ['status' => 1]);
                $this->audit($actorId, $requestId, $ip, $ua, 'user_enabled', $userId, null);
                Db::commit();
                return $this->detail((string) $userId);
            }

            if ($isSuperBound) {
                if (!$this->isEffectiveSuper($actorId, $super)) {
                    throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '仅有效超管可禁用超管用户', 403);
                }
                if ($this->repo->countEffectiveSupers((int) $super['id'], $userId) === 0) {
                    throw new ApiException(ErrorCode::COMMON_CONFLICT, '不能禁用最后一个有效超管', 409);
                }
            }

            $sessions = $this->repo->lockActiveSessions($userId);
            $this->repo->revokeSessions($sessions, 'user_disabled', $utc);
            $this->repo->update($userId, ['status' => 0]);
            $this->audit($actorId, $requestId, $ip, $ua, 'user_disabled', $userId, ['reason' => 'admin_disabled']);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $userId);
    }

    public function resetPassword(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $newPassword): array
    {
        $userId = $this->userId($id);
        if ($actorId === $userId) {
            throw $this->invalid('不能通过管理接口重置自己的密码');
        }
        $password = (string) $newPassword;
        $this->passwordPolicy($password);
        $hash = password_hash($password, PASSWORD_ARGON2ID); // 事务前计算
        $utc = gmdate('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $user = $this->repo->lockById($userId);
            if ($user === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
            }
            $sessions = $this->repo->lockActiveSessions($userId);
            $this->repo->updatePassword($userId, $hash, $utc);
            $this->repo->revokeSessions($sessions, 'password_changed', $utc);
            $this->audit($actorId, $requestId, $ip, $ua, 'password_reset_by_admin', $userId, null);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $userId);
    }

    public function updateRoles(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $roleIds): array
    {
        $userId = $this->userId($id);
        if (!is_array($roleIds) || array_values($roleIds) !== $roleIds) {
            throw $this->invalid('role_ids 必须是数组');
        }
        $normalizedMap = [];
        foreach ($roleIds as $value) {
            if (is_int($value) && $value > 0) {
                $normalizedMap[$value] = $value;
            } elseif (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
                $normalizedMap[(int) $value] = (int) $value;
            } else {
                throw $this->invalid('role_ids 必须为正整数或规范数字字符串');
            }
        }
        $requested = array_values($normalizedMap);

        $roles = $this->repo->rolesByIds($requested);
        if (count($roles) !== count($requested)) {
            throw $this->invalid('存在不存在的角色');
        }

        Db::startTrans();
        try {
            $user = $this->repo->lockById($userId);
            if ($user === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
            }
            $super = $this->repo->superRole(true);
            if ($super === null) {
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '超管角色缺失，拒绝操作', 503);
            }

            $before = $this->repo->roleIds($userId);
            $beforeInts = array_map('intval', $before);
            $wasSuper = in_array((int) $super['id'], $beforeInts, true);
            $willSuper = in_array((int) $super['id'], $requested, true);
            $isSuperRoleEnabled = (int) $super['status'] === 1;

            // 已绑定的停用角色允许保留/移除，但未绑定的停用角色不能新加入
            foreach ($roles as $role) {
                if ((int) $role['status'] === 0 && !in_array((int) $role['id'], $beforeInts, true)) {
                    throw $this->invalid('不能绑定已停用的角色：' . $role['code']);
                }
            }

            if (($wasSuper || $willSuper) && $isSuperRoleEnabled && !$this->isEffectiveSuper($actorId, $super)) {
                throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '仅有效超管可变更超管角色绑定', 403);
            }

            if ($wasSuper && !$willSuper && (int) $user['status'] === 1
                && $this->repo->countEffectiveSupers((int) $super['id'], $userId) === 0) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '不能移除最后一个有效超管的超管角色', 409);
            }

            sort($beforeInts);
            $after = $requested;
            sort($after);
            if ($beforeInts === $after) {
                Db::commit();
                return $this->detail((string) $userId);
            }

            $this->repo->replaceRoles($userId, $requested);
            $this->audit($actorId, $requestId, $ip, $ua, 'user_role_changed', $userId, ['role_count' => count($requested)]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $userId);
    }

    public function roleOptions(): array
    {
        return array_map(fn (array $row): array => [
            'id' => (string) $row['id'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'is_super' => (int) $row['is_super'] === 1,
            'status' => (int) $row['status'],
        ], $this->repo->roleOptions());
    }

    private function isEffectiveSuper(int $userId, array $superRole): bool
    {
        if ((int) $superRole['status'] !== 1) {
            return false;
        }
        $user = $this->repo->findById($userId);
        if ($user === null || (int) $user['status'] !== 1) {
            return false;
        }
        return $this->repo->hasRole($userId, (int) $superRole['id']);
    }

    private function audit(int $actorId, string $requestId, string $ip, string $ua, string $event, int $userId, ?array $meta): void
    {
        $this->audit->write([
            'event_type' => $event,
            'actor_user_id' => $actorId,
            'target_type' => 'user',
            'target_id' => (string) $userId,
            'result' => 'success',
            'request_id' => $requestId,
            'operation_id' => null,
            'ip' => $ip,
            'user_agent' => substr($ua, 0, 255),
            'meta' => $meta === null ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function mapUser(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'username' => (string) $row['username'],
            'nickname' => (string) ($row['nickname'] ?? ''),
            'status' => (int) $row['status'],
            'must_change_password' => (int) $row['must_change_password'] === 1,
        ];
    }

    private function userId(string $id): int
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/', $id) !== 1) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
        }
        return (int) $id;
    }

    private function nickname(mixed $nickname): string
    {
        $value = trim((string) ($nickname ?? ''));
        if (mb_strlen($value) > 64) {
            throw $this->invalid('nickname 不得超过 64 字符');
        }
        return $value;
    }

    private function passwordPolicy(string $password): void
    {
        if (mb_strlen($password) < 12 || mb_strlen($password) > 128) {
            throw $this->invalid('密码长度必须为 12–128');
        }
    }

    private function positiveInt(string $value, int $default, string $field): int
    {
        if ($value === '') {
            return $default;
        }
        if (preg_match('/^[0-9]+$/', $value) !== 1 || (int) $value < 1) {
            throw $this->invalid($field . ' 必须为正整数');
        }
        return (int) $value;
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, $message, 422);
    }

    private function wrap(\Throwable $e): \Throwable
    {
        if ($e instanceof ApiException) {
            return $e;
        }
        return new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '用户操作失败', 503, null, $e);
    }

    private function rollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }
}
