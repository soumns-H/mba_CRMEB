<?php

use think\migration\Migrator;

class CreateAuthPendingOp extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `auth_pending_op` (
  `operation_id`          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `intent_type`           VARCHAR(32) NOT NULL COMMENT 'replay_candidate|admin_revoke',
  `request_id`            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `session_id`            CHAR(26)    NOT NULL,
  `user_id`               BIGINT UNSIGNED NOT NULL,
  `actor_user_id`         BIGINT UNSIGNED NULL DEFAULT NULL,
  `end_reason`            VARCHAR(32) NOT NULL,
  `event_type`            VARCHAR(48) NOT NULL,
  `presented_token_hash`  CHAR(64)    NULL DEFAULT NULL,
  `observed_hash_slot`    VARCHAR(8)  NULL DEFAULT NULL,
  `observed_rotated_at`   DATETIME    NULL DEFAULT NULL,
  `observed_grace_used`   TINYINT UNSIGNED NULL DEFAULT NULL,
  `created_at`            DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `attempts`              INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`operation_id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_session` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin COMMENT='待完成的认证安全操作'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `auth_pending_op`');
    }
}
