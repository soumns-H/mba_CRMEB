<?php

use think\migration\Migrator;

class CreateAuthAuditLog extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `auth_audit_log` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `event_type`    VARCHAR(48)  NOT NULL                COMMENT '事件类型',
  `actor_user_id` BIGINT UNSIGNED NULL DEFAULT NULL    COMMENT '操作者，未登录为 NULL',
  `target_type`   VARCHAR(32)  NOT NULL DEFAULT ''     COMMENT 'user|session|role|api_resource|空',
  `target_id`     VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '目标标识',
  `result`        VARCHAR(16)  NOT NULL                COMMENT 'success|failure',
  `request_id`    VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                  COMMENT '请求ID（沿用T01：8-64字符 [A-Za-z0-9_-]，大小写敏感）',
  `operation_id`  VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
                  COMMENT '恢复幂等键（关键安全操作）；普通事件为 NULL',
  `ip`            VARCHAR(45)  NOT NULL DEFAULT ''     COMMENT '来源IP',
  `user_agent`    VARCHAR(255) NOT NULL DEFAULT ''     COMMENT 'UA',
  `meta`          JSON         NULL DEFAULT NULL       COMMENT '白名单字段，<=2KB(UTF-8字节)',
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '发生时间',
  PRIMARY KEY (`id`),
  KEY `idx_event_created` (`event_type`, `created_at`),
  KEY `idx_actor_created` (`actor_user_id`, `created_at`),
  KEY `idx_request` (`request_id`),
  KEY `idx_created_at` (`created_at`),
  UNIQUE KEY `uk_operation` (`operation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='安全审计日志'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `auth_audit_log`');
    }
}
