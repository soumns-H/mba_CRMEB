<?php

use think\migration\Migrator;

class CreateSysRole extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `sys_role` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `code`       VARCHAR(64)  NOT NULL                COMMENT '角色标识（代码引用）',
  `name`       VARCHAR(64)  NOT NULL                COMMENT '角色名称',
  `is_super`   TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=超管 0=普通',
  `super_uniq` TINYINT GENERATED ALWAYS AS (IF(`is_super` = 1, 1, NULL)) STORED COMMENT '超管全局唯一辅助列',
  `status`     TINYINT UNSIGNED NOT NULL DEFAULT 1  COMMENT '1=启用 0=禁用',
  `sort`       INT NOT NULL DEFAULT 0               COMMENT '排序',
  `remark`     VARCHAR(255) NOT NULL DEFAULT ''     COMMENT '备注',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  UNIQUE KEY `uk_super` (`super_uniq`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统角色'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `sys_role`');
    }
}
