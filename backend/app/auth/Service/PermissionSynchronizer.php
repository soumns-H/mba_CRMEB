<?php

namespace app\auth\Service;

use app\auth\Support\PermissionCatalog;
use think\facade\Db;

/**
 * 权限声明同步（T02 §9.2 / T03 D23–D30）。
 *
 * - 声明为唯一来源；校验全部通过后才写库
 * - 缺失插入；存在则更新 name/module 并恢复 is_deprecated=0
 * - 声明中已移除的权限标记 deprecated，不物理删除
 * - 不触碰角色权限绑定
 * - 单事务；1062/1213 整体重试一次；1205 失败退出
 */
final class PermissionSynchronizer
{
    /**
     * @param array<int, array{code:string,name:string,module:string}>|null $declaredForTest
     * @return array{inserted:int,updated:int,restored:int,deprecated:int,unchanged:int,total:int}
     */
    public function sync(?array $declaredForTest = null): array
    {
        $declared = $declaredForTest ?? PermissionCatalog::all();
        $this->validate($declared);

        try {
            return $this->runOnce($declared);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if (str_contains($message, '1205')) {
                throw $e; // 锁等待：完整回滚并失败
            }
            if (str_contains($message, '1062') || str_contains($message, '1213')) {
                return $this->runOnce($declared); // 整体重试一次
            }
            throw $e;
        }
    }

    /** @param array<int, array{code:string,name:string,module:string}> $declared */
    private function runOnce(array $declared): array
    {
        $stats = ['inserted' => 0, 'updated' => 0, 'restored' => 0, 'deprecated' => 0, 'unchanged' => 0, 'total' => 0];

        Db::startTrans();
        try {
            $existing = [];
            foreach (Db::name('sys_permission')->select()->toArray() as $row) {
                $existing[(string) $row['code']] = $row;
            }

            $declaredCodes = [];
            foreach ($declared as $item) {
                $code = $item['code'];
                $declaredCodes[$code] = true;

                if (!isset($existing[$code])) {
                    Db::name('sys_permission')->insert([
                        'code'          => $code,
                        'name'          => $item['name'],
                        'module'        => $item['module'],
                        'is_deprecated' => 0,
                    ]);
                    $stats['inserted']++;
                    continue;
                }

                $row = $existing[$code];
                $wasDeprecated = (int) $row['is_deprecated'] === 1;
                $nameChanged = (string) $row['name'] !== $item['name'];
                $moduleChanged = (string) $row['module'] !== $item['module'];

                if ($nameChanged || $moduleChanged || $wasDeprecated) {
                    Db::name('sys_permission')->where('id', $row['id'])->update([
                        'name'          => $item['name'],
                        'module'        => $item['module'],
                        'is_deprecated' => 0,
                    ]);
                    if ($wasDeprecated) {
                        $stats['restored']++;
                    } else {
                        $stats['updated']++;
                    }
                } else {
                    $stats['unchanged']++;
                }
            }

            foreach ($existing as $code => $row) {
                if (!isset($declaredCodes[$code]) && (int) $row['is_deprecated'] === 0) {
                    Db::name('sys_permission')->where('id', $row['id'])->update(['is_deprecated' => 1]);
                    $stats['deprecated']++;
                }
            }

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $stats['total'] = (int) Db::name('sys_permission')->count();
        return $stats;
    }

    /** @param array<int, array{code:string,name:string,module:string}> $declared */
    private function validate(array $declared): void
    {
        if ($declared === []) {
            throw new \RuntimeException('权限目录为空，拒绝同步');
        }
        $seen = [];
        foreach ($declared as $item) {
            $code = (string) ($item['code'] ?? '');
            if (preg_match(PermissionCatalog::CODE_PATTERN, $code) !== 1) {
                throw new \RuntimeException('权限码格式非法：' . $code);
            }
            if (isset($seen[$code])) {
                throw new \RuntimeException('权限码重复：' . $code);
            }
            $seen[$code] = true;
            if (trim((string) ($item['name'] ?? '')) === '') {
                throw new \RuntimeException('权限名称不得为空：' . $code);
            }
            if ((string) ($item['module'] ?? '') !== explode('.', $code)[0]) {
                throw new \RuntimeException('module 与权限码首段不一致：' . $code);
            }
        }
    }
}
