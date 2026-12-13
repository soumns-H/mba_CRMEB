<?php

namespace app\system\Command;

use SeederBatchRunner;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 完整初始化：7 个 Seeder 共用一个顶层事务（T03 §6.2/§9.4/§9.5 + T04 补充）。
 * php think seed:bootstrap
 */
final class SeedBootstrapCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('seed:bootstrap')
            ->setDescription('Run all seeders in one top-level transaction');
    }

    protected function execute(Input $input, Output $output): int
    {
        try {
            $this->loadSeeders();
            SeederBatchRunner::runBatch([
                new \SysRoleSeeder(),
                new \SysPermissionSeeder(),
                new \SysMenuSeeder(),
                new \SysRolePermissionSeeder(),
                new \SysRoleMenuSeeder(),
                new \SysAdminUserSeeder(),
                new \AuthRuntimeStateSeeder(),
            ]);
            return 0;
        } catch (\Throwable $e) {
            $output->writeln('<error>[seed:bootstrap] ' . $e->getMessage() . '</error>');
            return 1;
        }
    }

    private function loadSeeders(): void
    {
        $dir = dirname(__DIR__, 3) . '/database/seeds/';
        foreach ([
            'SysRoleSeeder.php',
            'SysPermissionSeeder.php',
            'SysMenuSeeder.php',
            'SysRolePermissionSeeder.php',
            'SysRoleMenuSeeder.php',
            'SysAdminUserSeeder.php',
            'AuthRuntimeStateSeeder.php',
        ] as $file) {
            require_once $dir . $file;
        }
    }
}
