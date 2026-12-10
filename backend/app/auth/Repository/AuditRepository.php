<?php

namespace app\auth\Repository;

use think\facade\Db;

final class AuditRepository
{
    public function insert(array $row): int
    {
        return (int) Db::name('auth_audit_log')->insertGetId($row);
    }

    public function byOperation(string $operationId, bool $lock = false): ?array
    {
        $q = Db::name('auth_audit_log')->where('operation_id', $operationId);
        if ($lock) {
            $q->lock(true);
        }
        $row = $q->find();
        return $row ?: null;
    }
}