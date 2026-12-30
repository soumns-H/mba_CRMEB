<?php
declare(strict_types=1);

use think\facade\Db;
use think\migration\Seeder;

require_once dirname(__DIR__) . '/seed_support.php';

/**
 * 基础菜单：1 个目录 + 6 个页面。
 * 已存在时只同步 component / permission_code 等系统定义字段；
 * parent_id / name / icon / sort / visible / status 属运营配置，不覆盖、不校正。
 * 同 path 但 type 不一致 → 视为结构冲突，抛错退出。
 */
class SysMenuSeeder extends Seeder
{
    /** @var string[] */
    private array $messages = [];

    public function run(): void
    {
        SeederBatchRunner::runSingle($this);
    }

    /** @return string[] */
    public function executeSteps(SeedContext $ctx): array
    {
        $this->messages = [];
        $root = $this->ensure('directory', '系统管理', '/system', '', '', null, 0, 1);

        $children = [
            ['用户管理', '/system/users', 'system/users', 'users', 'sys.user.read', 1],
            ['权限与角色', '/system/roles', 'system/roles', 'roles', 'sys.role.read', 2],
            ['菜单管理', '/system/menus', 'system/menus', 'menus', 'sys.menu.read', 3],
            ['审计日志', '/system/audit', 'system/audit', 'audit', 'sys.audit.read', 5],
            ['Session 管理', '/system/sessions', 'system/sessions', 'sessions', 'sys.session.read', 6],
            ['会员管理', '/system/members', 'system/members', 'members', 'sys.member.read', 7],
        ];

        foreach ($children as $c) {
            $this->ensure('menu', $c[0], $c[1], $c[2], $c[3], $c[4], $root, $c[5]);
        }
        $marketing = $this->ensure('directory', '营销管理', '/marketing', '', 'megaphone', null, 0, 3);
        $this->ensure('menu', '积分商城', '/marketing/points-products', 'marketing/points-products', 'shopping-bag', 'marketing.product.read', $marketing, 2);
        $this->ensure('menu', '优惠券', '/marketing/coupons', 'marketing/coupons', 'ticket', 'marketing.coupon.read', $marketing, 1);
        $this->ensure('menu', '兑换订单', '/marketing/points-orders', 'marketing/points-orders', 'receipt', 'marketing.exchange.read', $marketing, 3);
        $this->messages[] = '  [menu] ensured ' . (count($children) + 5) . ' menus';

        return $this->messages;
    }

    private function ensure(
        string $type,
        string $name,
        string $path,
        string $component,
        string $icon,
        ?string $permissionCode,
        int $parentId,
        int $sort
    ): int {
        $row = Db::name('sys_menu')->where('path', $path)->find();

        if ($row === null) {
            $id = Db::name('sys_menu')->insertGetId([
                'parent_id'       => $parentId,
                'type'            => $type,
                'name'            => $name,
                'path'            => $path,
                'component'       => $component,
                'icon'            => $icon,
                'sort'            => $sort,
                'permission_code' => $permissionCode,
                'status'          => 1,
                'visible'         => 1,
            ]);
            $this->messages[] = "  [menu] created {$path}";
            return (int) $id;
        }

        if ($row['type'] !== $type) {
            throw new RuntimeException("菜单结构冲突：{$path} 已存在且 type={$row['type']}，Seeder 不自动转换");
        }

        $update = [];
        // parent_id 属运营配置（T03 D21）：已有记录不覆盖、不校正；坏数据由 menu:integrity 处理
        if ($row['component'] !== $component) {
            $update['component'] = $component;
        }
        if ($row['permission_code'] !== $permissionCode) {
            $update['permission_code'] = $permissionCode;
        }
        if ($update !== []) {
            Db::name('sys_menu')->where('id', $row['id'])->update($update);
        }
        return (int) $row['id'];
    }
}
