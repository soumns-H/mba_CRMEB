<?php
declare(strict_types=1);

use app\auth\Support\PermissionCatalog;
use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 权限字典：从统一 PermissionCatalog 读取（与 perm:sync 同源）。
 * 已存在时只更新 name / module（系统定义字段），不改 is_deprecated。
 */
class SysPermissionSeeder extends Seeder
{
    public function run(): void
    {
        Db::startTrans();
        try {
            $created = 0;
            $updated = 0;
            $all = PermissionCatalog::all();
            foreach ($all as $item) {
                $row = Db::name('sys_permission')->where('code', $item['code'])->find();
                if ($row === null) {
                    Db::name('sys_permission')->insert([
                        'code'   => $item['code'],
                        'name'   => $item['name'],
                        'module' => $item['module'],
                    ]);
                    $created++;
                    continue;
                }
                if ((string) $row['name'] !== $item['name'] || (string) $row['module'] !== $item['module']) {
                    Db::name('sys_permission')->where('id', $row['id'])->update([
                        'name'   => $item['name'],
                        'module' => $item['module'],
                    ]);
                    $updated++;
                }
            }
            echo "  [permission] created={$created} updated={$updated} total=" . count($all) . "\n";
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
