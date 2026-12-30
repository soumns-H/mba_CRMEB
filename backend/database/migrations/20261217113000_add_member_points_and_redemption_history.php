<?php
declare(strict_types=1);

use think\migration\Migrator;

class AddMemberPointsAndRedemptionHistory extends Migrator
{
    public function up(): void
    {
        $this->execute('ALTER TABLE wechat_member ADD points INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'可用积分\'');
        $this->execute(<<<'SQL'
CREATE TABLE member_point_record (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  member_id BIGINT UNSIGNED NULL,
  kind VARCHAR(16) NOT NULL,
  delta INT NOT NULL,
  balance_after INT UNSIGNED NOT NULL,
  sign_day DATE NULL,
  reversal_of BIGINT UNSIGNED NULL,
  request_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_id BIGINT UNSIGNED NULL,
  reason VARCHAR(160) NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uk_daily_points (member_id,sign_day),
  UNIQUE KEY uk_reversed_record (reversal_of),
  UNIQUE KEY uk_adjust_request (member_id,request_key),
  KEY idx_points_wallet (member_id,id),
  CONSTRAINT fk_points_member FOREIGN KEY (member_id) REFERENCES wechat_member(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员积分流水'
SQL);
        $this->execute('ALTER TABLE member_coupon ADD redemption_version INT UNSIGNED NOT NULL DEFAULT 0');
        $this->execute('UPDATE member_coupon SET redemption_version=1 WHERE redeemed_at IS NOT NULL');
        $this->execute(<<<'SQL'
CREATE TABLE coupon_redemption_reversal (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ticket_id BIGINT UNSIGNED NOT NULL,
  redemption_version INT UNSIGNED NOT NULL,
  redeemed_at DATETIME NOT NULL,
  redeemed_by BIGINT UNSIGNED NOT NULL,
  spend INT UNSIGNED NOT NULL,
  reversed_at DATETIME NOT NULL,
  reversed_by BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(160) NOT NULL,
  UNIQUE KEY uk_coupon_reversal (ticket_id,redemption_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='保留原核销信息及撤销原因'
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE coupon_redemption_reversal');
        $this->execute('ALTER TABLE member_coupon DROP COLUMN redemption_version');
        $this->execute('DROP TABLE member_point_record');
        $this->execute('ALTER TABLE wechat_member DROP COLUMN points');
    }
}
