<?php
declare(strict_types=1);

use think\migration\Migrator;

class CreateMobileSession extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE mobile_session (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id BIGINT UNSIGNED NOT NULL,
  access_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  refresh_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  access_until BIGINT UNSIGNED NOT NULL,
  refresh_until BIGINT UNSIGNED NOT NULL,
  absolute_until BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_mobile_access (access_hash),
  UNIQUE KEY uk_mobile_refresh (refresh_hash),
  KEY idx_member_session (member_id, id),
  CONSTRAINT fk_mobile_member FOREIGN KEY (member_id) REFERENCES wechat_member(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员端独立会话，仅保存令牌摘要与到期时间'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS mobile_session');
    }
}
