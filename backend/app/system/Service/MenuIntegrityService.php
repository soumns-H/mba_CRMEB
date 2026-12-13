<?php

namespace app\system\Service;

use app\system\Repository\MenuRepository;
use think\facade\Db;

/**
 * 菜单数据完整性检查与受控修复（S1-a）。
 * 检查只读；修复必须显式指定，只处理根节点自引用，且带原值条件。
 */
final class MenuIntegrityService
{
    private const MAX_DEPTH = 3;
    private const ROOT_PATH = '/system';

    public function __construct(private MenuRepository $repo)
    {
    }

    /** @return array<string,mixed> */
    public function inspect(): array
    {
        $rows = $this->repo->all();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $anomalies = [];
        $abnormalIds = [];
        $add = function (string $type, ?int $id, array $row, string $message, bool $fixable = false, ?int $suggested = null) use (&$anomalies, &$abnormalIds): void {
            $key = $type . ':' . ($id ?? 'root');
            if (isset($anomalies[$key])) {
                return;
            }
            $anomalies[$key] = [
                'type' => $type,
                'menu_id' => $id === null ? null : (string) $id,
                'path' => (string) ($row['path'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'parent_id' => isset($row['parent_id']) ? (int) $row['parent_id'] : null,
                'suggested_parent_id' => $suggested,
                'fixable' => $fixable,
                'message' => $message,
            ];
            if ($id !== null) {
                $abnormalIds[$id] = true;
            }
        };

        $root = null;
        foreach ($rows as $row) {
            if ((string) $row['path'] === self::ROOT_PATH) {
                $root = $row;
                break;
            }
        }
        if ($root === null) {
            $add('root_missing', null, [], '缺少 /system 根目录');
        }

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $parentId = (int) $row['parent_id'];
            $type = (string) $row['type'];

            if (!in_array($type, ['directory', 'menu'], true)) {
                $add('invalid_type', $id, $row, 'type 必须为 directory 或 menu');
            }
            if ($parentId === $id) {
                $fixable = $id === 1 && (string) $row['path'] === self::ROOT_PATH && $type === 'directory';
                $add('self_reference', $id, $row, '节点引用自身作为父级', $fixable, $fixable ? 0 : null);
                continue;
            }
            if ($parentId !== 0 && !isset($byId[$parentId])) {
                $add('orphan', $id, $row, '父节点不存在');
                continue;
            }

            $chain = [];
            $seen = [];
            $cur = $id;
            $cycle = false;
            $depth = 0;
            while ($cur !== 0) {
                if (isset($seen[$cur])) {
                    $cycle = true;
                    break;
                }
                if (!isset($byId[$cur])) {
                    break;
                }
                $seen[$cur] = true;
                $chain[] = $cur;
                $depth++;
                $cur = (int) $byId[$cur]['parent_id'];
                if ($depth > 100) {
                    break;
                }
            }
            if ($cycle) {
                $add('cycle', $id, $row, '父链存在循环');
                continue;
            }
            if ($parentId !== 0 && (string) $byId[$parentId]['type'] !== 'directory') {
                $add('invalid_parent_type', $id, $row, '父节点必须是 directory');
            }
            if ($depth > self::MAX_DEPTH) {
                $add('depth_exceeded', $id, $row, '层级超过 3 层', false, null);
            }
        }

        $list = array_values($anomalies);
        usort($list, fn (array $a, array $b): int => [$a['type'], $a['menu_id']] <=> [$b['type'], $b['menu_id']]);

        return [
            'checked_at' => gmdate('c'),
            'total' => count($rows),
            'valid' => count($rows) - count($abnormalIds),
            'abnormal' => count($list),
            'abnormal_records' => count($abnormalIds),
            'anomaly_count' => count($list),
            'root_id' => $root === null ? null : (string) $root['id'],
            'anomalies' => $list,
        ];
    }

    /** @return array<string,mixed> 只读预览，列出指定根节点的自引用修复项 */
    public function preview(int $rootId = 1): array
    {
        $report = $this->inspect();
        $changes = [];
        foreach ($report['anomalies'] as $anomaly) {
            if ($anomaly['type'] !== 'self_reference' || !$anomaly['fixable']) {
                continue;
            }
            if ($anomaly['menu_id'] !== (string) $rootId) {
                continue;
            }
            $changes[] = [
                'menu_id' => (string) $rootId,
                'path' => $anomaly['path'],
                'from_parent_id' => $rootId,
                'to_parent_id' => 0,
            ];
        }

        return [
            ...$report,
            'changes' => $changes,
            'fix_required' => $changes !== [],
        ];
    }

    /**
     * 受控修复：仅将指定自引用节点改回根（parent_id=0）。
     * 事务 + 行锁 + 原值条件；任何异常整体回滚。
     *
     * @return array<string,mixed>
     */
    public function repairSelfReference(int $id, int $expectedParentId): array
    {
        if ($id !== 1) {
            throw new \RuntimeException('仅允许修复系统根节点 id=1');
        }

        Db::startTrans();
        try {
            $row = $this->repo->lockById($id);
            if ($row === null) {
                throw new \RuntimeException('目标菜单不存在，已停止修复');
            }
            if ((string) $row['path'] !== self::ROOT_PATH) {
                throw new \RuntimeException('目标节点不是 /system，已停止修复');
            }
            if ((int) $row['parent_id'] !== $expectedParentId || (int) $row['parent_id'] !== $id) {
                throw new \RuntimeException(
                    '目标菜单当前 parent_id=' . (int) $row['parent_id'] . '，与预期自引用状态不符，已停止修复'
                );
            }
            if ((string) $row['type'] !== 'directory') {
                throw new \RuntimeException('目标节点不是 directory，已停止修复');
            }

            $affected = Db::name('sys_menu')
                ->where('id', $id)
                ->where('parent_id', $expectedParentId)
                ->update(['parent_id' => 0]);
            if ((int) $affected !== 1) {
                throw new \RuntimeException('更新条件未命中（可能被并发修改），已回滚');
            }

            Db::commit();
            return [
                'changed' => true,
                'menu_id' => (string) $id,
                'from_parent_id' => $expectedParentId,
                'to_parent_id' => 0,
            ];
        } catch (\Throwable $e) {
            try {
                Db::rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
    }
}
