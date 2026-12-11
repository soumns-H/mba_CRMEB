<?php

namespace app\auth\Repository;

use think\facade\Db;

final class PendingOpRepository
{
    public function insert(array $row): void
    {
        Db::name('auth_pending_op')->insert($row);
    }

    /** @return array<int, array<string,mixed>> */
    public function all(): array
    {
        return Db::name('auth_pending_op')->order('created_at', 'asc')->select()->toArray();
    }

    public function lockOp(string $operationId): ?array
    {
        $row = Db::name('auth_pending_op')->where('operation_id', $operationId)->lock(true)->find();
        return $row ?: null;
    }

    public function delete(string $operationId): void
    {
        Db::name('auth_pending_op')->where('operation_id', $operationId)->delete();
    }

    public function count(): int
    {
        return Db::name('auth_pending_op')->count();
    }

    /** 恢复失败计数（T04 §7.5.3 重试上限）。 */
    public function incrementAttempts(string $operationId): void
    {
        Db::name('auth_pending_op')->where('operation_id', $operationId)->inc('attempts')->update();
    }
}