<?php

use think\migration\Migrator;

class CreateSysUser extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `sys_user` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `username`             VARCHAR(64)  NOT NULL                COMMENT '登录名（ASCII 小写 3-64）',
  `password_hash`        VARCHAR(255) NOT NULL                COMMENT 'Argon2id 哈希',
  `nickname`             VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '展示名',
  `email`                VARCHAR(128) NOT NULL DEFAULT ''     COMMENT '联系邮箱（不唯一）',
  `status`               TINYINT UNSIGNED NOT NULL DEFAULT 1  COMMENT '1=启用 0=禁用',
  `must_change_password` TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=下次登录必须改密',
  `last_login_at`        DATETIME     NULL DEFAULT NULL       COMMENT '最近登录成功时间',
  `password_changed_at`  DATETIME     NULL DEFAULT NULL       COMMENT '用户本人最近成功完成密码修改的时间（管理员重置不更新）',
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统用户'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `sys_user`');
    }
}
