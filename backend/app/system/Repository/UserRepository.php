<?php

namespace app\system\Repository;

use think\facade\Db;

/** 用户、用户角色、超管角色与 Session 数据访问；不承载业务判断。 */
final class UserRepository
{
    public function search(?string $keyword, ?int $status, int $page, int $pageSize): array
    {
        $build = function () use ($keyword, $status) {
            $q = Db::name('sys_user');
            if ($keyword !== null && $keyword !== '') {
                $q->where(function ($query) use ($keyword): void {
                    $query->whereLike('username', '%' . $keyword . '%')
                        ->whereOr('nickname', 'like', '%' . $keyword . '%');
                });
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            return $q;
        };

        return [
            'rows' => $build()->order('id', 'asc')->page($page, $pageSize)->select()->toArray(),
            'total' => (int) $build()->count(),
        ];
    }

    public function findById(int $id): ?array
    {
        $row = Db::name('sys_user')->where('id', $id)->find();
        return $row ?: null;
    }

    public function lockById(int $id): ?array
    {
        $row = Db::name('sys_user')->where('id', $id)->lock(true)->find();
        return $row ?: null;
    }

    public function findByUsername(string $username): ?array
    {
        $row = Db::name('sys_user')->where('username', $username)->find();
        return $row ?: null;
    }

    public function delete(int $id): void
    {
        $this->replaceRoles($id, []);
        Db::name('sys_user')->where('id', $id)->delete();
    }

    public function insert(array $row): int
    {
        return (int) Db::name('sys_user')->insertGetId($row);
    }

    public function update(int $id, array $fields): void
    {
        Db::name('sys_user')->where('id', $id)->update($fields);
    }

    /** @return string[] */
    public function roleIds(int $userId): array
    {
        return array_map('strval', Db::name('sys_user_role')->where('user_id', $userId)->order('role_id', 'asc')->column('role_id'));
    }

    public function replaceRoles(int $userId, array $roleIds): void
    {
        Db::name('sys_user_role')->where('user_id', $userId)->delete();
        if ($roleIds !== []) {
            $rows = [];
            foreach ($roleIds as $rid) {
                $rows[] = ['user_id' => $userId, 'role_id' => (int) $rid];
            }
            Db::name('sys_user_role')->insertAll($rows);
        }
    }

    /** 唯一超管角色行（必要时加锁）；缺失返回 null。 */
    public function superRole(bool $lock = false): ?array
    {
        $q = Db::name('sys_role')->where('is_super', 1)->order('id', 'asc');
        if ($lock) {
            $q->lock(true);
        }
        $row = $q->find();
        return $row ?: null;
    }

    /** 用户是否绑定指定角色。 */
    public function hasRole(int $userId, int $roleId): bool
    {
        return (bool) Db::name('sys_user_role')->where('user_id', $userId)->where('role_id', $roleId)->find();
    }

    /**
     * 有效超管用户数（status=1、绑定超管角色、角色 status=1）。
     * 先对超管角色的绑定行做锁定读，确保并发事务下读到最新成员集合。
     */
    public function countEffectiveSupers(int $superRoleId, ?int $excludeUserId = null): int
    {
        $userIds = array_map('intval', Db::name('sys_user_role')
            ->where('role_id', $superRoleId)
            ->order('user_id', 'asc')
            ->lock(true)
            ->column('user_id'));

        if ($userIds === []) {
            return 0;
        }

        $q = Db::name('sys_user')->whereIn('id', $userIds)->where('status', 1);
        if ($excludeUserId !== null) {
            $q->where('id', '<>', $excludeUserId);
        }
        return (int) $q->count();
    }

    /** @return array<int,array<string,mixed>> */
    public function rolesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return Db::name('sys_role')->whereIn('id', $ids)->select()->toArray();
    }

    /**
     * 按 id 升序锁定角色行；$excludeId 用于跳过已锁定的超管角色。
     * @return array<int,array<string,mixed>>
     */
    public function lockRolesByIds(array $ids, int $excludeId = 0): array
    {
        if ($excludeId > 0) {
            $ids = array_values(array_filter($ids, fn (int $id): bool => $id !== $excludeId));
        }
        if ($ids === []) {
            return [];
        }
        sort($ids);
        return Db::name('sys_role')->whereIn('id', $ids)->order('id', 'asc')->lock(true)->select()->toArray();
    }

    /** @return array<int,int> user_id => 角色绑定数（含停用角色） */
    public function roleCounts(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = Db::name('sys_user_role')
            ->whereIn('user_id', $userIds)
            ->group('user_id')
            ->field('user_id, COUNT(*) AS c')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['user_id']] = (int) $row['c'];
        }
        return $map;
    }

    /** @return array<int,array<string,mixed>> */
    public function roleOptions(): array
    {
        return Db::name('sys_role')->order('id', 'asc')->select()->toArray();
    }

    /** @return string[] active session ids（按 id 排序加锁） */
    public function lockActiveSessions(int $userId): array
    {
        return array_map('strval', Db::name('auth_session')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->order('id', 'asc')
            ->lock(true)
            ->column('id'));
    }

    public function revokeSessions(array $sessionIds, string $endReason, string $utc): void
    {
        if ($sessionIds === []) {
            return;
        }
        Db::name('auth_session')->whereIn('id', $sessionIds)->update([
            'status' => 'revoked',
            'end_reason' => $endReason,
            'ended_at' => $utc,
            'updated_at' => $utc,
        ]);
    }

    public function updatePassword(int $userId, string $hash, string $utc): void
    {
        Db::name('sys_user')->where('id', $userId)->update([
            'password_hash' => $hash,
            'must_change_password' => 1,
            'updated_at' => $utc,
        ]);
    }
}
