<?php
declare(strict_types=1);

use think\migration\Migrator;

class CreatePointsProducts extends Migrator
{
    public function up(): void
    {
        $sql = file_get_contents(__DIR__ . '/../upgrade_points_products.sql');
        foreach (explode(';', $sql) as $statement) {
            if (trim($statement) !== '') {
                $this->execute($statement);
            }
        }
    }

    public function down(): void
    {
        $this->execute("DELETE rm FROM sys_role_menu rm JOIN sys_menu m ON m.id=rm.menu_id WHERE m.path='/marketing/points-products'");
        $this->execute("DELETE FROM sys_menu WHERE path='/marketing/points-products' AND component='marketing/points-products'");
        $this->execute("UPDATE sys_permission SET is_deprecated=1 WHERE code LIKE 'marketing.product.%'");
        $this->execute('DROP TABLE marketing_points_product');
    }
}
