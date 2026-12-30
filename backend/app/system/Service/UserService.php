<?php

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\auth\Service\PasswordService;
use app\auth\Support\SystemAccount;
use app\system\Repository\UserRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 用户管理（T06-2）。事务唯一开启者；超管成员变更统一锁超管角色行。
 * 密码与凭据生命周期由认证域 PasswordService 负责，本服务只保留管理入口与用户资料。
 */
final class UserService
{
    private const USERNAME_PATTERN = '/^[a-z0-9._-]{3,64}$/';

    public function __construct(
        private UserRepository $repo,
        private AuditWriter $audit,
        private PasswordService $passwords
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
        $counts = $this->repo->roleCounts(array_map(fn (array $row): int => (int) $row['id'], $result['rows']));
        return [
            'list' => array_map(
                fn (array $row): array => $this->mapUser($row, $counts[(int) $row['id']] ?? 0),
                $result['rows']
            ),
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
        return [
            ...$this->mapUser($user, count($this->repo->roleIds((int) $user['id']))),
            'role_ids' => $this->repo->roleIds((int) $user['id']),
        ];
    }

    public function create(int $actorId, string $requestId, string $ip, string $ua, array $input): array
    {
        $rawUsername = $input['username'] ?? null;
        $rawPassword = $input['password'] ?? null;
        if (!is_string($rawUsername) || !is_string($rawPassword)) {
            throw $this->invalid('username 与 password 必须是字符串');
        }
        $username = strtolower(trim($rawUsername));
        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            throw $this->invalid('username 必须为 3–64 位小写字母/数字/点/下划线/连字符');
        }
        $nickname = $this->nickname($input['nickname'] ?? null);
        $password = $rawPassword;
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

            if ($target === 0 && SystemAccount::isAdmin($user['username'])) {
                throw $this->invalid('系统管理员 admin 不可停用');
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
        if (!is_string($newPassword)) {
            throw $this->invalid('new_password 必须是字符串');
        }

        // 密码更新、改密提醒、Session 撤销与审计统一由认证域负责
        $this->passwords->reset($actorId, $userId, $newPassword, $requestId, $ip, $ua);

        return $this->detail((string) $userId);
    }

    public function updateRoles(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $roleIds): array
    {
        $userId = $this->userId($id);
        if (!is_array($roleIds) || array_values($roleIds) !== $roleIds) {
            throw $this->invalid('role_ids 必须是数组');
        }
        $requested = [];
        foreach ($roleIds as $value) {
            $requested[] = $this->positiveId($value, 'role_ids 非法');
        }
        $requested = array_values(array_unique($requested));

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

            // 锁后读取：候选角色按 id 升序锁定并复核状态，消除与角色启停的竞态
            $lockedRoles = $this->repo->lockRolesByIds($requested, (int) $super['id']);
            $roleMap = [];
            foreach ($lockedRoles as $role) {
                $roleMap[(int) $role['id']] = $role;
            }
            $roleMap[(int) $super['id']] = $super;

            foreach ($requested as $roleId) {
                if (!isset($roleMap[$roleId])) {
                    throw $this->invalid('存在不存在的角色');
                }
            }

            $before = array_map('intval', $this->repo->roleIds($userId));
            $wasSuper = in_array((int) $super['id'], $before, true);
            $willSuper = in_array((int) $super['id'], $requested, true);
            $isSuperRoleEnabled = (int) $super['status'] === 1;

            // 已绑定的停用角色允许保留/移除，但未绑定的停用角色不能新加入
            foreach ($requested as $roleId) {
                $role = $roleMap[$roleId];
                if ((int) $role['status'] === 0 && !in_array($roleId, $before, true)) {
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

            sort($before);
            $after = $requested;
            sort($after);
            if ($before === $after) {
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

    public function delete(int $actorId, string $requestId, string $ip, string $ua, string $id): void
    {
        $target = $this->userId($id);
        Db::startTrans();
        try {
            $row = $this->repo->lockById($target);
            if ($row === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
            }
            if (SystemAccount::isAdmin($row['username'])) {
                throw $this->invalid('系统管理员 admin 不可删除');
            }
            $super = $this->repo->superRole(true);
            if (!$super) {
                throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '超管角色缺失，拒绝操作', 503);
            }
            $superId = (int) $super['id'];
            if ($this->repo->hasRole($target, $superId)) {
                if (!$this->isEffectiveSuper($actorId, $super)) {
                    throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '仅有效超管可删除超管用户', 403);
                }
                if ((int) $row['status'] === 1 && !$this->repo->countEffectiveSupers($superId, $target)) {
                    throw new ApiException(ErrorCode::COMMON_CONFLICT, '不能删除最后一个有效超管', 409);
                }
            }
            $sessions = $this->repo->lockActiveSessions($target);
            $this->repo->revokeSessions($sessions, 'user_deleted', gmdate('Y-m-d H:i:s'));
            $this->repo->delete($target);
            $this->audit($actorId, $requestId, $ip, $ua, 'user_deleted', $target, null);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }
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

    private function mapUser(array $row, ?int $roleCount = null): array
    {
        return [
            'id' => (string) $row['id'],
            'username' => (string) $row['username'],
            'nickname' => (string) ($row['nickname'] ?? ''),
            'status' => (int) $row['status'],
            'must_change_password' => (int) $row['must_change_password'] === 1,
            'role_count' => $roleCount ?? 0,
        ];
    }

    private function userId(string $id): int
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/', $id) !== 1 || !$this->fitsInt($id)) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '用户不存在', 404);
        }
        return (int) $id;
    }

    private function nickname(mixed $nickname): string
    {
        if ($nickname !== null && !is_string($nickname)) {
            throw $this->invalid('nickname 必须是字符串或 null');
        }
        $value = trim((string) ($nickname ?? ''));
        if (mb_strlen($value) > 64) {
            throw $this->invalid('nickname 不得超过 64 字符');
        }
        return $value;
    }

    /** 正整数或规范数字字符串；超出 PHP_INT_MAX 拒绝，避免饱和转换。 */
    private function positiveId(mixed $value, string $message, int $status = 422): int
    {
        if (is_int($value)) {
            if ($value < 1) {
                throw new ApiException($status === 404 ? ErrorCode::COMMON_NOT_FOUND : ErrorCode::COMMON_VALIDATION_ERROR, $message, $status);
            }
            return $value;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1 || !$this->fitsInt($value)) {
            throw new ApiException($status === 404 ? ErrorCode::COMMON_NOT_FOUND : ErrorCode::COMMON_VALIDATION_ERROR, $message, $status);
        }
        return (int) $value;
    }

    private function fitsInt(string $digits): bool
    {
        $max = (string) PHP_INT_MAX;
        $len = strlen($digits);
        return $len < strlen($max) || ($len === strlen($max) && strcmp($digits, $max) <= 0);
    }

    private function passwordPolicy(string $password): void
    {
        // 与 PasswordService::assertPolicy 一致：按字节长度 6–12（产品决策，见 docs/password-policy-change.md）
        $len = strlen($password);
        if ($len < 6 || $len > 12) {
            throw $this->invalid('密码长度必须为 6–12');
        }
    }

    private function positiveInt(string $value, int $default, string $field): int
    {
        if ($value === '') {
            return $default;
        }
        if (preg_match('/^[0-9]+$/', $value) !== 1 || (int) $value < 1 || !$this->fitsInt(ltrim($value, '0') === '' ? '0' : ltrim($value, '0'))) {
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
