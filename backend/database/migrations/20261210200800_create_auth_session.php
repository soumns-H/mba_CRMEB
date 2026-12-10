<?php

use think\migration\Migrator;

class CreateAuthSession extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `auth_session` (
  `id`                  CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                        COMMENT '会话ID（26位大写Crockford Base32 ULID，即JWT sid）',
  `user_id`             BIGINT UNSIGNED NOT NULL             COMMENT '用户ID',
  `current_token_hash`  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                        COMMENT '当前Refresh摘要（小写hex SHA-256）',
  `prev_token_hash`     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
                        COMMENT '上一代摘要（宽限重放识别）',
  `rotated_at`          DATETIME     NULL DEFAULT NULL       COMMENT '上次轮换时间',
  `grace_used`          TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '本代宽限是否已用',
  `last_seen_at`        DATETIME     NOT NULL                COMMENT '最近Refresh成功时间（登录时初始化）',
  `absolute_expires_at` DATETIME     NOT NULL                COMMENT '绝对过期（登录+8h）',
  `status`              VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active|revoked|expired',
  `end_reason`          VARCHAR(32)  NULL DEFAULT NULL       COMMENT '终止原因（9种）',
  `ended_at`            DATETIME     NULL DEFAULT NULL       COMMENT '终止时刻',
  `login_ip`            VARCHAR(45)  NOT NULL DEFAULT ''     COMMENT '登录IP',
  `user_agent`          VARCHAR(255) NOT NULL DEFAULT ''     COMMENT 'UA',
  `device_label`        VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '设备标识',
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_current_token` (`current_token_hash`),
  UNIQUE KEY `uk_prev_token` (`prev_token_hash`),
  KEY `idx_user_status` (`user_id`, `status`),
  KEY `idx_user_seen` (`user_id`, `last_seen_at`),
  KEY `idx_absolute_expires` (`absolute_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='登录会话'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `auth_session`');
    }
}
