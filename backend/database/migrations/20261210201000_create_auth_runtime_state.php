<?php

use think\migration\Migrator;

class CreateAuthRuntimeState extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE `auth_runtime_state` (
  `id`          TINYINT UNSIGNED NOT NULL COMMENT '固定为1',
  `state`       VARCHAR(16)  NOT NULL DEFAULT 'healthy' COMMENT 'healthy|tripped',
  `generation`  BIGINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '每次恢复+1',
  `tripped_at`  DATETIME     NULL DEFAULT NULL COMMENT '最近触发时间',
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin COMMENT='认证运行时状态（单行）'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS `auth_runtime_state`');
    }
}
