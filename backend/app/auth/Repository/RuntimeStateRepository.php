<?php

namespace app\auth\Repository;

use think\facade\Db;

final class RuntimeStateRepository
{
    public function get(bool $lock = false): ?array
    {
        $q = Db::name('auth_runtime_state')->where('id', 1);
        if ($lock) {
            $q->lock(true);
        }
        $row = $q->find();
        return $row ?: null;
    }

    public function setTripped(string $utc): void
    {
        Db::name('auth_runtime_state')->where('id', 1)->update([
            'state'      => 'tripped',
            'tripped_at' => Db::raw('COALESCE(tripped_at, ' . "'" . $utc . "'" . ')'),
        ]);
    }

    public function setHealthy(): void
    {
        Db::name('auth_runtime_state')->where('id', 1)->update([
            'state'      => 'healthy',
            'generation' => Db::raw('generation + 1'),
            'tripped_at' => null,
        ]);
    }
}