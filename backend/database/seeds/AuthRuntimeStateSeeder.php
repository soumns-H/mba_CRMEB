<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/** 运行时状态种子行：id=1, state=healthy（T04 补充初始化）。 */
class AuthRuntimeStateSeeder extends Seeder
{
    public function run(): void
    {
        SeederBatchRunner::runSingle($this);
    }

    /** @return string[] */
    public function executeSteps(SeedContext $ctx): array
    {
        if (!b1_exists('auth_runtime_state', ['id' => 1])) {
            Db::name('auth_runtime_state')->insert([
                'id'    => 1,
                'state' => 'healthy',
            ]);
            return ['  [runtime_state] created'];
        }
        return ['  [runtime_state] ok'];
    }
}
