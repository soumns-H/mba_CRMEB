<?php
declare(strict_types=1);

use think\migration\Migrator;

class CreateMarketingCoupons extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE marketing_coupon (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(64) NOT NULL,
  amount INT UNSIGNED NOT NULL COMMENT '减免金额，分',
  min_spend INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '用券门槛，分',
  stock INT UNSIGNED NOT NULL,
  issued INT UNSIGNED NOT NULL DEFAULT 0,
  redeemed INT UNSIGNED NOT NULL DEFAULT 0,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  public_claim TINYINT UNSIGNED NOT NULL DEFAULT 1,
  status TINYINT UNSIGNED NOT NULL DEFAULT 1,
  deleted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_offer (deleted_at,status,public_claim,ends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='优惠券活动'
SQL);
        $this->execute(<<<'SQL'
CREATE TABLE member_coupon (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  template_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  code CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(64) NOT NULL,
  amount INT UNSIGNED NOT NULL,
  min_spend INT UNSIGNED NOT NULL,
  description VARCHAR(255) NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  issued_at DATETIME NOT NULL,
  issued_by BIGINT UNSIGNED NULL COMMENT '空表示会员自领',
  redeemed_at DATETIME NULL,
  redeemed_by BIGINT UNSIGNED NULL,
  spend INT UNSIGNED NULL COMMENT '核销前金额，分',
  UNIQUE KEY uk_coupon_code (code),
  UNIQUE KEY uk_coupon_member (template_id,member_id),
  KEY idx_wallet (member_id,redeemed_at,ends_on),
  KEY idx_distribution (template_id,id),
  CONSTRAINT fk_coupon_template FOREIGN KEY (template_id) REFERENCES marketing_coupon(id),
  CONSTRAINT fk_coupon_member FOREIGN KEY (member_id) REFERENCES wechat_member(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='会员持券及核销记录'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE member_coupon');
        $this->execute('DROP TABLE marketing_coupon');
    }
}
