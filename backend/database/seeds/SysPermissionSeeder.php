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
        SeederBatchRunner::runSingle($this);
    }

    /** @return string[] */
    public function executeSteps(SeedContext $ctx): array
    {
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
        return ["  [permission] created={$created} updated={$updated} total=" . count($all)];
    }
}
