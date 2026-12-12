<?php

namespace app\system\Service;

use app\auth\Service\AuditWriter;
use app\system\Repository\MenuRepository;
use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Db;

/**
 * 菜单管理（T06-3）。事务唯一开启者；菜单仅用于导航，不参与 API 授权。
 */
final class MenuService
{
    private const PATH_PATTERN = '/^\/[a-z0-9_-]+(\/[a-z0-9_-]+)*$/';
    private const MAX_DEPTH = 3;

    public function __construct(
        private MenuRepository $repo,
        private AuditWriter $audit
    ) {
    }

    public function tree(): array
    {
        $rows = $this->repo->all();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $children = [];
        foreach ($rows as $row) {
            $children[(int) $row['parent_id']][] = (int) $row['id'];
        }

        return $this->build(0, $children, $byId);
    }

    public function detail(string $id): array
    {
        $menuId = $this->menuId($id);
        $row = $this->repo->findById($menuId);
        if ($row === null) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '菜单不存在', 404);
        }
        return [
            ...$this->mapMenu($row),
            'children_count' => $this->repo->childrenCount($menuId),
            'role_count' => $this->repo->roleBindingCount($menuId),
        ];
    }

    public function options(): array
    {
        $components = [];
        foreach ((array) config('menu_components.components') as $component => $meta) {
            $components[] = [
                'component' => (string) $component,
                'path' => (string) $meta['path'],
                'label' => (string) $meta['label'],
            ];
        }

        return [
            'components' => $components,
            'permission_codes' => array_map(fn (array $row): array => [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'module' => (string) $row['module'],
            ], $this->repo->permissionCatalog()),
        ];
    }

    public function create(int $actorId, string $requestId, string $ip, string $ua, array $input): array
    {
        $type = (string) ($input['type'] ?? '');
        if (!in_array($type, ['directory', 'menu'], true)) {
            throw $this->invalid('type 必须为 directory 或 menu');
        }
        $name = $this->name($input['name'] ?? null);
        $path = $this->path($input['path'] ?? null);
        $icon = $this->icon($input['icon'] ?? null);
        $sort = $this->sort($input['sort'] ?? 0);
        $visible = $this->boolInt($input['visible'] ?? 1, 'visible');
        $status = $this->boolInt($input['status'] ?? 1, 'status');
        $parentId = $this->parentId($input['parent_id'] ?? 0);
        $permissionCode = $this->permissionInput($input['permission_code'] ?? null);

        if ($type === 'directory' && $permissionCode !== null) {
            throw $this->invalid('目录不允许关联权限码');
        }
        if ($type === 'menu' && $parentId === 0) {
            throw $this->invalid('根节点只允许目录');
        }

        $component = '';
        if ($type === 'menu') {
            $component = trim((string) ($input['component'] ?? ''));
            $registered = (array) config('menu_components.components');
            if ($component === '' || !isset($registered[$component])) {
                throw $this->invalid('component 未注册');
            }
            if ((string) $registered[$component]['path'] !== $path) {
                throw $this->invalid('component 与 path 不匹配');
            }
        }

        if ($this->repo->findByPath($path) !== null) {
            throw new ApiException(ErrorCode::COMMON_CONFLICT, '菜单路径已存在', 409);
        }

        Db::startTrans();
        try {
            if ($parentId !== 0) {
                $this->lockChain($parentId);
            }
            $byId = $this->loadById();
            if ($parentId !== 0) {
                $parent = $byId[$parentId] ?? null;
                if ($parent === null || (string) $parent['type'] !== 'directory') {
                    throw $this->invalid('父节点必须是已存在的目录');
                }
                if ($this->depth($byId, $parentId) + 1 > self::MAX_DEPTH) {
                    throw $this->invalid('菜单深度不得超过 3 层');
                }
            }
            $this->assertPermissionExists($permissionCode);

            $id = $this->repo->insert([
                'parent_id' => $parentId,
                'type' => $type,
                'name' => $name,
                'path' => $path,
                'component' => $component,
                'icon' => $icon,
                'sort' => $sort,
                'permission_code' => $permissionCode,
                'status' => $status,
                'visible' => $visible,
            ]);
            $this->audit($actorId, $requestId, $ip, $ua, 'menu_created', $id, null);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            if (str_contains($e->getMessage(), '1062')) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '菜单路径已存在', 409);
            }
            throw $this->wrap($e);
        }

        return $this->detail((string) $id);
    }

    public function update(int $actorId, string $requestId, string $ip, string $ua, string $id, array $input): array
    {
        $menuId = $this->menuId($id);

        Db::startTrans();
        try {
            $row = $this->repo->lockById($menuId);
            if ($row === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '菜单不存在', 404);
            }

            // type/path/component 创建后不可修改
            foreach (['type', 'path', 'component'] as $immutable) {
                if (array_key_exists($immutable, $input) && (string) $input[$immutable] !== (string) $row[$immutable]) {
                    throw $this->invalid($immutable . ' 创建后不可修改');
                }
            }

            $type = (string) $row['type'];
            $name = $this->name($input['name'] ?? $row['name']);
            $icon = $this->icon($input['icon'] ?? $row['icon']);
            $sort = $this->sort($input['sort'] ?? $row['sort']);
            $visible = $this->boolInt($input['visible'] ?? $row['visible'], 'visible');
            $permissionCode = array_key_exists('permission_code', $input)
                ? $this->permissionInput($input['permission_code'])
                : ($row['permission_code'] === null ? null : (string) $row['permission_code']);
            $parentId = array_key_exists('parent_id', $input)
                ? $this->parentId($input['parent_id'])
                : (int) $row['parent_id'];

            if ($type === 'directory' && $permissionCode !== null) {
                throw $this->invalid('目录不允许关联权限码');
            }
            if ($type === 'menu' && $parentId === 0) {
                throw $this->invalid('根节点只允许目录');
            }

            $byId = $this->loadById();
            if ($parentId !== (int) $row['parent_id']) {
                $this->lockChain($parentId);
                $byId = $this->loadById();
            }
            if ($parentId !== 0) {
                $parent = $byId[$parentId] ?? null;
                if ($parent === null || (string) $parent['type'] !== 'directory') {
                    throw $this->invalid('父节点必须是已存在的目录');
                }
                if (str_contains($this->ancestorChain($byId, $parentId), '|' . $menuId . '|')) {
                    throw $this->invalid('父节点不能是自身或后代');
                }
                if ($this->depth($byId, $parentId) + $this->subtreeHeight($byId, $menuId) > self::MAX_DEPTH) {
                    throw $this->invalid('移动后菜单深度不得超过 3 层');
                }
            }
            $this->assertPermissionExists($permissionCode);

            $changed = [];
            $compare = [
                'name' => $name,
                'icon' => $icon,
                'sort' => $sort,
                'visible' => $visible,
                'permission_code' => $permissionCode,
                'parent_id' => $parentId,
            ];
            foreach ($compare as $field => $value) {
                $current = $row[$field];
                if ($field === 'permission_code' || $field === 'parent_id') {
                    $current = $current === null ? null : (string) $current;
                    $target = $value === null ? null : (string) $value;
                } else {
                    $target = (string) $value;
                    $current = (string) $current;
                }
                if ($current !== $target) {
                    $changed[] = $field;
                }
            }

            if ($changed === []) {
                Db::commit();
                return $this->detail((string) $menuId);
            }

            $this->repo->update($menuId, $compare);
            $this->audit($actorId, $requestId, $ip, $ua, 'menu_updated', $menuId, ['changed_fields' => implode(',', $changed)]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $menuId);
    }

    public function changeStatus(int $actorId, string $requestId, string $ip, string $ua, string $id, mixed $status): array
    {
        $menuId = $this->menuId($id);
        if (!in_array($status, ['0', '1', 0, 1], true)) {
            throw $this->invalid('status 非法');
        }
        $target = (int) $status;

        Db::startTrans();
        try {
            $row = $this->repo->lockById($menuId);
            if ($row === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '菜单不存在', 404);
            }
            $from = (int) $row['status'];
            if ($from === $target) {
                Db::commit();
                return $this->detail((string) $menuId);
            }
            $this->repo->update($menuId, ['status' => $target]);
            $this->audit($actorId, $requestId, $ip, $ua, 'menu_status_changed', $menuId, ['from_status' => $from, 'to_status' => $target]);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }

        return $this->detail((string) $menuId);
    }

    public function delete(int $actorId, string $requestId, string $ip, string $ua, string $id): void
    {
        $menuId = $this->menuId($id);

        Db::startTrans();
        try {
            $row = $this->repo->lockById($menuId);
            if ($row === null) {
                throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '菜单不存在', 404);
            }
            if (in_array((string) $row['path'], (array) config('menu_components.protected_paths'), true)) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '系统基础菜单不可删除，只能停用或隐藏', 409);
            }
            if ($this->repo->childrenCount($menuId) > 0) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '存在子菜单，无法删除', 409);
            }
            if ($this->repo->roleBindingCount($menuId) > 0) {
                throw new ApiException(ErrorCode::COMMON_CONFLICT, '菜单已被角色绑定，无法删除', 409);
            }

            $this->repo->delete($menuId);
            $this->audit($actorId, $requestId, $ip, $ua, 'menu_deleted', $menuId, null);
            Db::commit();
        } catch (\Throwable $e) {
            $this->rollback();
            throw $this->wrap($e);
        }
    }

    private function build(int $parentId, array $children, array $byId, int $depth = 1): array
    {
        if ($depth > self::MAX_DEPTH || !isset($children[$parentId])) {
            return [];
        }
        $ids = $children[$parentId];
        usort($ids, function (int $a, int $b) use ($byId): int {
            $sa = (int) $byId[$a]['sort'];
            $sb = (int) $byId[$b]['sort'];
            return $sa === $sb ? $a <=> $b : $sa <=> $sb;
        });

        $result = [];
        foreach ($ids as $id) {
            $result[] = [
                ...$this->mapMenu($byId[$id]),
                'children' => $this->build($id, $children, $byId, $depth + 1),
            ];
        }
        return $result;
    }

    private function mapMenu(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'parent_id' => (string) $row['parent_id'],
            'type' => (string) $row['type'],
            'name' => (string) $row['name'],
            'path' => (string) $row['path'],
            'component' => (string) $row['component'],
            'icon' => (string) $row['icon'],
            'sort' => (int) $row['sort'],
            'permission_code' => $row['permission_code'] === null ? null : (string) $row['permission_code'],
            'status' => (int) $row['status'],
            'visible' => (int) $row['visible'] === 1,
        ];
    }

    private function loadById(): array
    {
        $rows = $this->repo->all();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        return $byId;
    }

    private function lockChain(int $id): void
    {
        $ids = [];
        $seen = [];
        $cur = $id;
        while ($cur !== 0 && !isset($seen[$cur])) {
            $seen[$cur] = true;
            $ids[] = $cur;
            $row = $this->repo->findById($cur);
            if ($row === null) {
                break;
            }
            $cur = (int) $row['parent_id'];
        }
        $this->repo->lockByIds($ids);
    }

    private function depth(array $byId, int $id): int
    {
        $d = 0;
        $seen = [];
        $cur = $id;
        while ($cur !== 0) {
            if (!isset($byId[$cur]) || isset($seen[$cur])) {
                return PHP_INT_MAX;
            }
            $seen[$cur] = true;
            $d++;
            $cur = (int) $byId[$cur]['parent_id'];
            if ($d > 50) {
                return PHP_INT_MAX;
            }
        }
        return $d;
    }

    private function subtreeHeight(array $byId, int $id): int
    {
        $children = [];
        foreach ($byId as $row) {
            $children[(int) $row['parent_id']][] = (int) $row['id'];
        }
        $walk = function (int $node) use (&$walk, $children): int {
            $max = 1;
            foreach ($children[$node] ?? [] as $child) {
                $max = max($max, 1 + $walk($child));
            }
            return $max;
        };
        return $walk($id);
    }

    private function ancestorChain(array $byId, int $parentId): string
    {
        $chain = '|';
        $cur = $parentId;
        $seen = [];
        while ($cur !== 0 && !isset($seen[$cur]) && isset($byId[$cur])) {
            $seen[$cur] = true;
            $chain .= $cur . '|';
            $cur = (int) $byId[$cur]['parent_id'];
        }
        return $chain;
    }

    private function assertPermissionExists(?string $code): void
    {
        if ($code === null) {
            return;
        }
        $row = $this->repo->permissionByCode($code);
        if ($row === null || (int) $row['is_deprecated'] === 1) {
            throw $this->invalid('permission_code 不存在或已废弃');
        }
    }

    private function audit(int $actorId, string $requestId, string $ip, string $ua, string $event, int $menuId, ?array $meta): void
    {
        $this->audit->write([
            'event_type' => $event,
            'actor_user_id' => $actorId,
            'target_type' => 'menu',
            'target_id' => (string) $menuId,
            'result' => 'success',
            'request_id' => $requestId,
            'operation_id' => null,
            'ip' => $ip,
            'user_agent' => substr($ua, 0, 255),
            'meta' => $meta === null ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function menuId(string $id): int
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/', $id) !== 1) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '菜单不存在', 404);
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($id) > strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) > 0)) {
            throw new ApiException(ErrorCode::COMMON_NOT_FOUND, '菜单不存在', 404);
        }
        return (int) $id;
    }

    private function parentId(mixed $value): int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : throw $this->invalid('parent_id 非法');
        }
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,19})$/', $value) !== 1) {
            throw $this->invalid('parent_id 非法');
        }
        return (int) $value;
    }

    private function name(mixed $value): string
    {
        $name = trim((string) $value);
        if ($name === '' || mb_strlen($name) > 64) {
            throw $this->invalid('name 长度必须为 1–64');
        }
        return $name;
    }

    private function path(mixed $value): string
    {
        $path = trim((string) $value);
        if (strlen($path) > 128 || preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw $this->invalid('path 必须为 / 开头的小写路径');
        }
        return $path;
    }

    private function icon(mixed $value): string
    {
        $icon = trim((string) ($value ?? ''));
        if (mb_strlen($icon) > 64) {
            throw $this->invalid('icon 不得超过 64 字符');
        }
        return $icon;
    }

    private function sort(mixed $value): int
    {
        if (is_int($value)) {
            $sort = $value;
        } elseif (is_string($value) && preg_match('/^[0-9]{1,4}$/', $value) === 1) {
            $sort = (int) $value;
        } else {
            throw $this->invalid('sort 必须为 0–9999 的整数');
        }
        if ($sort < 0 || $sort > 9999) {
            throw $this->invalid('sort 必须为 0–9999 的整数');
        }
        return $sort;
    }

    private function boolInt(mixed $value, string $field): int
    {
        if (!in_array($value, [0, 1, '0', '1', true, false], true)) {
            throw $this->invalid($field . ' 非法');
        }
        return in_array($value, [1, '1', true], true) ? 1 : 0;
    }

    private function permissionInput(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw $this->invalid('permission_code 必须是字符串');
        }
        return $value;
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
        return new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '菜单操作失败', 503, null, $e);
    }

    private function rollback(): void
    {
        try {
            Db::rollback();
        } catch (\Throwable $ignored) {
        }
    }
}
