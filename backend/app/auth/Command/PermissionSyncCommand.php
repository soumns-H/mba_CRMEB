<?php

namespace app\auth\Command;

use app\auth\Service\PermissionSynchronizer;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/** php think perm:sync */
final class PermissionSyncCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('perm:sync')->setDescription('Sync permission catalog into sys_permission');
    }

    protected function execute(Input $input, Output $output): int
    {
        try {
            $stats = (new PermissionSynchronizer())->sync();
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }

        $output->writeln(sprintf(
            'inserted=%d updated=%d restored=%d deprecated=%d unchanged=%d total=%d',
            $stats['inserted'],
            $stats['updated'],
            $stats['restored'],
            $stats['deprecated'],
            $stats['unchanged'],
            $stats['total']
        ));
        return 0;
    }
}
