<?php

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\system\Repository\RoleRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use app\support\IntInput;
use think\facade\Db;

/**
 * 角色管理（RBAC0，T06-1）。
 * 事务唯一开启者；审计与业务同事务；超管角色受保护。
 */
final class RoleService
{
    private const CODE_PATTERN = '/^[a-z][a-z0-9_]{2,31}$/';

    public function __construct(
        private RoleRepository $repo,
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
        if (!IntInput::offsetFits($p, $s)) {
            throw $this->invalid('分页偏移量超出整数范围');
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
            'list' => array_map(fn (array $row): array => $this->mapRole($row), $result['rows']),
            'total' => $result['total'],
            'page' => $p,
            'page_size' => $s,
        ];
    }

    public function detail(string $id): array
    {
        $role = $this->repo->findById($this->roleId($id));
        if ($role === null) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '角色不存在', 404);
        }
        return [
            ...$this->mapRole($role),
            'permission_codes' => $this->repo->permissionCodes((int) $role['id']),
            'menu_ids' => $this->repo->menuIds((int) $role['id']),
        ];
    }

    public function create(int $actorId, string $requestId, string $ip, string $ua, array $input): array
    {
        $code = $this->code((string) ($input['code'] ?? ''));
        $name = $this->name((string) ($input['name'] ?? ''));
        $remark = $this->remark($input['remark'] ?? null);

        if ($this->repo->findByCode($code) !== null) {
            throw new ApiException(ErrorCode::COMMON_CONFLICT, '角色 code 已存在', 409);
        }

        Db::startTrans();
        try {
            $id = $this->repo->insert([
                'code' => $code,
                'name' => $name,
                'remark' => $remark,
                'is_super' => 0,
                'status' => 1,
            ]);
            $this->audit($actorId, $requestId, $ip, $ua, 'role_created', $id, null);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            if ($this->isDuplicate($e)) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '角色 code 已存在', 409);
            }
            throw $this->wrap($e);
        }

        return $this->detail((string) $id);
    }

    public function update(int $actorId, string $requestId, string $ip, string $ua, string $id, array $input): array
    {
        $roleId = $this->roleId($id);
        $name = $this->name((string) ($input['name'] ?? ''));
        $remark = $this->remark($input['remark'] ?? null);

        Db::startTrans();
        try {
            $role = $this->repo->lockById($roleId);
            if ($role === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '角色不存在', 404);
            }

            $changed = [];
            if ((string) $role['name'] !== $name) {
                $changed[] = 'name';
            }
            if ((string) ($role['remark'] ?? '') !== $remark) {
                $changed[] = 'remark';
            }
            if ($changed === []) {
                Db::commit();
                return $this->detail((string) $roleId);
            }

            $this->repo->update($roleId, ['name' => $name, 'remark' => $remark]);
            $this->audit($actorId, $requestId, $ip, $ua, 'role_updated', $roleId, ['changed_fields' => implode(',', $changed)]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $roleId);
    }

    public function changeStatus(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $status): array
    {
        $roleId = $this->roleId($id);
        if (!in_array($status, ['0', '1', 0, 1], true)) {
            throw $this->invalid('status 非法');
        }
        $target = (int) $status;

        Db::startTrans();
        try {
            $role = $this->repo->lockById($roleId);
            if ($role === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '角色不存在', 404);
            }
            if ((int) $role['is_super'] === 1) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '超级管理员角色不可禁用', 409);
            }
            $from = (int) $role['status'];
            if ($from === $target) {
                Db::commit();
                return $this->detail((string) $roleId);
            }

            $this->repo->update($roleId, ['status' => $target]);
            $this->audit($actorId, $requestId, $ip, $ua, 'role_status_changed', $roleId, ['from_status' => $from, 'to_status' => $target]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $roleId);
    }

    public function updatePermissions(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $codes): array
    {
        $roleId = $this->roleId($id);
        if (!is_array($codes) || array_values($codes) !== $codes) {
            throw $this->invalid('permission_codes 必须是字符串数组');
        }
        $codes = array_values(array_unique(array_map('strval', $codes)));

        $rows = $this->repo->permissionsByCodes($codes);
        if (count($rows) !== count($codes)) {
            throw $this->invalid('存在不存在的权限码');
        }
        foreach ($rows as $row) {
            if ((int) $row['is_deprecated'] === 1) {
                throw $this->invalid('存在已废弃的权限码：' . $row['code']);
            }
        }
        $ids = array_map(fn (array $r): int => (int) $r['id'], $rows);

        Db::startTrans();
        try {
            $role = $this->repo->lockById($roleId);
            if ($role === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '角色不存在', 404);
            }
            if ((int) $role['is_super'] === 1) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '超级管理员角色不可修改权限绑定', 409);
            }

            $before = $this->repo->permissionCodes($roleId);
            sort($before);
            sort($codes);
            if ($before === $codes) {
                Db::commit();
                return $this->detail((string) $roleId);
            }

            $this->repo->replacePermissions($roleId, $ids);
            $this->audit($actorId, $requestId, $ip, $ua, 'role_permission_changed', $roleId, ['permission_count' => count($codes)]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $roleId);
    }

    public function updateMenus(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $menuIds): array
    {
        $roleId = $this->roleId($id);
        if (!is_array($menuIds) || array_values($menuIds) !== $menuIds) {
            throw $this->invalid('menu_ids 必须是数组');
        }
        $normalizedMap = [];
        foreach ($menuIds as $value) {
            if (is_int($value) && $value > 0) {
                $normalizedMap[$value] = (string) $value;
                continue;
            }
            if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
                $max = (string) PHP_INT_MAX;
                if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
                    throw $this->invalid('menu_ids 超出整数范围');
                }
                $normalizedMap[(int) $value] = (string) (int) $value;
                continue;
            }
            throw $this->invalid('menu_ids 必须为正整数或规范数字字符串');
        }
        $normalized = array_values($normalizedMap);
        $ids = array_map('intval', $normalized);

        Db::startTrans();
        try {
            $role = $this->repo->lockById($roleId);
            if ($role === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '角色不存在', 404);
            }
            if ((int) $role['is_super'] === 1) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '超级管理员角色不可修改菜单绑定', 409);
            }

            // 与菜单删除共用 sys_menu 行锁：按 id 升序锁定后复核存在性
            $lockedMenus = $this->repo->lockMenusByIds($ids);
            if (count($lockedMenus) !== count($ids)) {
                throw $this->invalid('存在不存在的菜单 id');
            }

            $before = $this->repo->menuIds($roleId);
            sort($before);
            $after = $normalized;
            sort($after);
            if ($before === $after) {
                Db::commit();
                return $this->detail((string) $roleId);
            }

            $this->repo->replaceMenus($roleId, $ids);
            $this->audit($actorId, $requestId, $ip, $ua, 'role_menu_changed', $roleId, ['menu_count' => count($ids)]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $roleId);
    }

    /** 只读权限清单。 */
    public function permissionsCatalog(): array
    {
        return array_map(fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'module' => (string) $row['module'],
            'is_deprecated' => (int) $row['is_deprecated'] === 1,
        ], $this->repo->permissionCatalog());
    }

    /** 角色菜单绑定的完整选项（全量目录，不按当前用户/角色过滤）。 */
    public function menuOptions(): array
    {
        return array_map(fn (array $row): array => [
            'id' => (string) $row['id'],
            'parent_id' => (string) $row['parent_id'],
            'type' => (string) $row['type'],
            'name' => (string) $row['name'],
            'path' => (string) $row['path'],
            'component' => (string) $row['component'],
            'permission_code' => $row['permission_code'] === null ? null : (string) $row['permission_code'],
            'sort' => (int) $row['sort'],
            'status' => (int) $row['status'],
            'visible' => (int) $row['visible'] === 1,
        ], $this->repo->menuCatalog());
    }

    private function audit(int $actorId, string $requestId, string $ip, string $ua, string $event, int $roleId, ?array $meta): void
    {
        $this->audit->write([
            'event_type' => $event,
            'actor_user_id' => $actorId,
            'target_type' => 'role',
            'target_id' => (string) $roleId,
            'result' => 'success',
            'request_id' => $requestId,
            'operation_id' => null,
            'ip' => $ip,
            'user_agent' => substr($ua, 0, 255),
            'meta' => $meta === null ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function mapRole(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'remark' => (string) ($row['remark'] ?? ''),
            'is_super' => (int) $row['is_super'] === 1,
            'status' => (int) $row['status'],
        ];
    }

    private function roleId(string $id): int
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/', $id) !== 1 || !IntInput::fits($id)) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '角色不存在', 404);
        }
        return (int) $id;
    }

    private function code(string $code): string
    {
        if (trim($code) === '' || preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw $this->invalid('code 必须为 3–32 位小写字母/数字/下划线，且以字母开头');
        }
        return $code;
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw $this->invalid('name 长度必须为 1–64');
        }
        return $name;
    }

    private function remark(mixed $remark): string
    {
        $value = $remark === null ? '' : (string) $remark;
        if (mb_strlen($value) > 255) {
            throw $this->invalid('remark 不得超过 255 字符');
        }
        return $value;
    }

    private function positiveInt(string $value, int $default, string $field): int
    {
        if ($value === '') {
            return $default;
        }
        if (preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1 || !IntInput::fits($value)) {
            throw $this->invalid($field . ' 必须为正整数且在整数范围内');
        }
        return (int) $value;
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, $message, 422);
    }

    private function isDuplicate(\Throwable $e): bool
    {
        return str_contains($e->getMessage(), '1062');
    }

    private function wrap(\Throwable $e): \Throwable
    {
        if ($e instanceof ApiException) {
            return $e;
        }
        return new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '角色操作失败', 503, null, $e);
    }

    private function rollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }
}
