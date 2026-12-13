<?php

namespace app\auth\Repository;

use think\facade\Db;

final class SessionRepository
{
    public function create(array $row): void
    {
        Db::name('auth_session')->insert($row);
    }

    /** @return array<int, array<string,mixed>> */
    public function findByHash(string $hash): array    {
        return Db::name('auth_session')
            ->where(function ($q) use ($hash) {
                $q->where('current_token_hash', $hash)->whereOr('prev_token_hash', $hash);
            })
            ->select()->toArray();
    }

    public function lockById(string $sid): ?array
    {
        $row = Db::name('auth_session')->where('id', $sid)->lock(true)->find();
        return $row ?: null;
    }

    public function findById(string $sid): ?array
    {
        $row = Db::name('auth_session')->where('id', $sid)->find();
        return $row ?: null;
    }

    public function touch(string $sid, string $utc): void
    {
        Db::name('auth_session')->where('id', $sid)->update([
            'last_seen_at' => $utc,
            'updated_at'   => $utc,
        ]);
    }

    public function rotate(string $sid, string $newHash, string $nowUtc): void
    {
        $row = Db::name('auth_session')->where('id', $sid)->find();
        Db::name('auth_session')->where('id', $sid)->update([
            'prev_token_hash'    => $row['current_token_hash'],
            'current_token_hash' => $newHash,
            'rotated_at'         => $nowUtc,
            'grace_used'         => 0,
            'last_seen_at'       => $nowUtc,
            'updated_at'         => $nowUtc,
        ]);
    }

    public function useGrace(string $sid, string $nowUtc): void
    {
        Db::name('auth_session')->where('id', $sid)->update([
            'grace_used'   => 1,
            'last_seen_at' => $nowUtc,
            'updated_at'   => $nowUtc,
        ]);
    }

    public function revoke(string $sid, string $reason, string $nowUtc): void
    {
        Db::name('auth_session')->where('id', $sid)->update([
            'status'     => 'revoked',
            'end_reason' => $reason,
            'ended_at'   => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
    }

    /** 超时终止：status=expired，不覆盖已终止记录（调用方需先锁定并确认 active）。 */
    public function expire(string $sid, string $reason, string $nowUtc): void
    {
        Db::name('auth_session')->where('id', $sid)->where('status', 'active')->update([
            'status'     => 'expired',
            'end_reason' => $reason,
            'ended_at'   => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
    }

    /**
     * 登录时锁定该用户所有已超时的 active Session（绝对优先）。
     * @return array<int,array<string,mixed>>
     */
    public function lockExpiredForUser(int $userId, string $nowUtc, int $idleSeconds): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', strtotime($nowUtc . ' UTC') - $idleSeconds);
        return Db::name('auth_session')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where(function ($q) use ($nowUtc, $cutoff) {
                $q->where('absolute_expires_at', '<=', $nowUtc)
                  ->whereOr('last_seen_at', '<=', $cutoff);
            })
            ->order('id', 'asc')
            ->lock(true)
            ->select()->toArray();
    }

    public function revokeAllForUser(int $userId, string $reason, string $nowUtc): int
    {
        return Db::name('auth_session')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->update([
                'status'     => 'revoked',
                'end_reason' => $reason,
                'ended_at'   => $nowUtc,
                'updated_at' => $nowUtc,
            ]);
    }

    /** @return array<int, array<string,mixed>> */
    public function activeForUser(int $userId): array
    {
        return Db::name('auth_session')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->order('last_seen_at', 'asc')
            ->select()->toArray();
    }

    public function countActive(int $userId): int
    {
        return Db::name('auth_session')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->count();
    }

    /**
     * S2 宽限轮换：条件更新。
     * 条件：id / status=active / grace_used=0 / current 与 prev 均匹配锁内快照。
     * prev_token_hash 保持不变；返回影响行数，由调用方负责回滚。
     */
    public function rotateGrace(
        string $sid,
        string $expectedCurrentHash,
        string $expectedPrevHash,
        string $newHash,
        string $nowUtc
    ): int {
        return (int) Db::name('auth_session')
            ->where('id', $sid)
            ->where('status', 'active')
            ->where('grace_used', 0)
            ->where('current_token_hash', $expectedCurrentHash)
            ->where('prev_token_hash', $expectedPrevHash)
            ->update([
                'current_token_hash' => $newHash,
                'rotated_at'         => $nowUtc,
                'grace_used'         => 1,
                'last_seen_at'       => $nowUtc,
                'updated_at'         => $nowUtc,
            ]);
    }
}