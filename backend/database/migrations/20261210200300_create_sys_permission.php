<?php

use think\migration\Migrator;

class CreateSysPermission extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `sys_permission` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `code`          VARCHAR(128) NOT NULL                COMMENT '权限码 module.resource.action',
  `name`          VARCHAR(64)  NOT NULL                COMMENT '权限名称',
  `module`        VARCHAR(32)  NOT NULL                COMMENT '归属模块',
  `is_deprecated` TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=已废弃',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_module` (`module`),
  KEY `idx_deprecated` (`is_deprecated`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='权限字典'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `sys_permission`');
    }
}
