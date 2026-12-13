<?php

namespace app\system\Command;

use app\auth\Service\MenuResolver;
use app\system\Service\MenuIntegrityService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * php think menu:integrity            # 只读检查 + 修复预览
 * php think menu:integrity --fix      # 执行受控修复（仅根节点自引用）
 * php think menu:integrity --json     # JSON 输出
 */
final class MenuIntegrityCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('menu:integrity')
            ->setDescription('Check menu tree integrity and optionally repair root self-reference')
            ->addOption('fix', 'f', Option::VALUE_NONE, 'Apply controlled repair')
            ->addOption('json', null, Option::VALUE_NONE, 'Output JSON');
    }

    protected function execute(Input $input, Output $output): int
    {
        $service = app(MenuIntegrityService::class);
        $fix = (bool) $input->getOption('fix');
        $json = (bool) $input->getOption('json');

        $report = $service->preview(1);
        $this->emit($output, $report, $json, 'BEFORE');

        if (!$fix) {
            return $report['abnormal'] === 0 ? 0 : 1;
        }

        $changes = $report['changes'];
        if ($changes === []) {
            $output->writeln('<comment>没有可自动修复的根节点自引用。</comment>');
            return $report['abnormal'] === 0 ? 0 : 1;
        }

        try {
            $result = $service->repairSelfReference(1, 1);
        } catch (\Throwable $e) {
            $output->writeln('<error>修复失败：' . $e->getMessage() . '</error>');
            return 1;
        }

        $after = $service->inspect();
        $tree = app(MenuResolver::class)->treeFor(1);
        $this->emit($output, $after, $json, 'AFTER');

        if ($json) {
            $output->writeln(json_encode([
                'repair' => $result,
                'resolver_tree_count' => count($tree),
                'resolver_tree' => $tree,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $output->writeln('repair: id=' . $result['menu_id'] . ' parent_id ' . $result['from_parent_id'] . ' -> 0');
            $output->writeln('MenuResolver::treeFor(1) 返回 ' . count($tree) . ' 个根节点');
        }

        $ok = $after['abnormal'] === 0 && $tree !== [];
        return $ok ? 0 : 1;
    }

    private function emit(Output $output, array $report, bool $json, string $label): void
    {
        if ($json) {
            $output->writeln(json_encode([$label => $report], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return;
        }
        $output->writeln(sprintf(
            '[%s] checked=%s total=%d valid=%d abnormal=%d anomalies=%d root_id=%s',
            $label,
            $report['checked_at'],
            $report['total'],
            $report['valid'],
            $report['abnormal'],
            $report['anomaly_count'],
            $report['root_id'] ?? '-'
        ));
        foreach ($report['anomalies'] as $anomaly) {
            $output->writeln(sprintf(
                '  - %s menu_id=%s parent_id=%s path=%s fixable=%s message=%s',
                $anomaly['type'],
                $anomaly['menu_id'] ?? '-',
                $anomaly['parent_id'] === null ? '-' : (string) $anomaly['parent_id'],
                $anomaly['path'] === '' ? '-' : $anomaly['path'],
                $anomaly['fixable'] ? 'yes' : 'no',
                $anomaly['message']
            ));
        }
        if (isset($report['changes'])) {
            foreach ($report['changes'] as $change) {
                $output->writeln(sprintf(
                    '  fix: menu_id=%s parent_id %d -> %d',
                    $change['menu_id'],
                    $change['from_parent_id'],
                    $change['to_parent_id']
                ));
            }
        }
    }
}
