<?php

use think\migration\Migrator;

class CreateSysMenu extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `sys_menu` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `parent_id`       BIGINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '父级ID，0=根',
  `type`            VARCHAR(16)  NOT NULL               COMMENT 'directory|menu',
  `name`            VARCHAR(64)  NOT NULL               COMMENT '标题',
  `path`            VARCHAR(128) NOT NULL               COMMENT '前端路由路径',
  `component`       VARCHAR(128) NOT NULL DEFAULT ''    COMMENT '前端组件标识',
  `icon`            VARCHAR(64)  NOT NULL DEFAULT ''    COMMENT '图标',
  `sort`            INT NOT NULL DEFAULT 0              COMMENT '排序',
  `permission_code` VARCHAR(128) NULL DEFAULT NULL      COMMENT '可见性过滤用，不参与API授权',
  `status`          TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=启用（参与下发）0=停用',
  `visible`         TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=导航展示 0=隐藏',
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_path` (`path`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜单'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `sys_menu`');
    }
}
