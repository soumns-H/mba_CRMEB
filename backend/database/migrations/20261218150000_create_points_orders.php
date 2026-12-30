<?php
declare(strict_types=1);

use think\migration\Migrator;

class CreatePointsOrders extends Migrator
{
    public function up(): void
    {
        $sql = file_get_contents(__DIR__ . '/../upgrade_points_orders.sql');
        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            // 兼容已经手动执行业务 SQL 的站点，以及中途失败后的再次迁移。
            if (str_starts_with($statement, 'ALTER TABLE') && $this->table('marketing_points_product')->hasColumn('thumbnail')) {
                continue;
            }
            $this->execute($statement);
        }
    }

    public function down(): void
    {
        if ($this->fetchRow('SELECT id FROM marketing_points_order LIMIT 1')) {
            throw new RuntimeException('存在兑换订单，不能删除订单和积分关联记录');
        }
        $this->execute("DELETE rm FROM sys_role_menu rm JOIN sys_menu m ON m.id=rm.menu_id WHERE m.path='/marketing/points-orders'");
        $this->execute("DELETE FROM sys_menu WHERE path='/marketing/points-orders' AND component='marketing/points-orders'");
        $this->execute("UPDATE sys_permission SET is_deprecated=1 WHERE code LIKE 'marketing.exchange.%'");
        $this->execute('DROP TABLE marketing_points_order');
        $this->execute('ALTER TABLE marketing_points_product DROP COLUMN thumbnail, DROP COLUMN subtitle,
            DROP COLUMN specification, DROP COLUMN pickup_location, DROP COLUMN per_member_limit');
    }
}
