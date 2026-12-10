<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/** 运行时状态种子行：id=1, state=healthy。 */
class AuthRuntimeStateSeeder extends Seeder
{
    public function run(): void
    {
        Db::startTrans();
        try {
            $exists = b1_exists('auth_runtime_state', ['id' => 1]);
            if (!$exists) {
                Db::name('auth_runtime_state')->insert([
                    'id'    => 1,
                    'state' => 'healthy',
                ]);
                echo "  [runtime_state] created\n";
            } else {
                echo "  [runtime_state] ok\n";
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
}
