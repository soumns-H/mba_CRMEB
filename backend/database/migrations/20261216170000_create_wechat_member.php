<?php
declare(strict_types=1);

use think\migration\Migrator;

class CreateWechatMember extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE wechat_member (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  nickname VARCHAR(64) NOT NULL,
  mobile VARCHAR(16) DEFAULT NULL,
  openid VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  status TINYINT UNSIGNED NOT NULL DEFAULT 1,
  remark VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_member_mobile (mobile),
  UNIQUE KEY uk_member_openid (openid),
  KEY idx_member_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='微信会员资料'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS wechat_member');
    }
}
