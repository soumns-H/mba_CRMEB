<?php

namespace app\auth\Repository;

use think\facade\Db;

final class AuditRepository
{
    public function insert(array $row): int
    {
        // 审计时间统一为 UTC，与查询窗口（UTC）保持一致
        if (!isset($row['created_at'])) {
            $row['created_at'] = gmdate('Y-m-d H:i:s');
        }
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

    /**
     * @param array{from?:string,to?:string,event_type?:string,actor_user_id?:int,request_id?:string} $filters
     * @return array{rows: array<int, array<string,mixed>>, total: int}
     */
    public function search(array $filters, int $page, int $pageSize): array
    {
        $build = function () use ($filters) {
            $q = Db::name('auth_audit_log');
            if (isset($filters['from'])) {
                $q->where('created_at', '>=', $filters['from']);
            }
            if (isset($filters['to'])) {
                $q->where('created_at', '<=', $filters['to']);
            }
            if (isset($filters['event_type'])) {
                $q->where('event_type', $filters['event_type']);
            }
            if (isset($filters['actor_user_id'])) {
                $q->where('actor_user_id', $filters['actor_user_id']);
            }
            if (isset($filters['request_id'])) {
                $q->where('request_id', $filters['request_id']);
            }
            return $q;
        };

        $total = (int) $build()->count();
        $rows = $build()
            ->order('created_at', 'desc')
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return ['rows' => $rows, 'total' => $total];
    }
}