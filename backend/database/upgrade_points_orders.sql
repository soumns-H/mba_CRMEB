ALTER TABLE marketing_points_product
  ADD COLUMN thumbnail TEXT NULL,
  ADD COLUMN subtitle VARCHAR(100) NOT NULL DEFAULT '',
  ADD COLUMN specification VARCHAR(80) NOT NULL DEFAULT '',
  ADD COLUMN pickup_location VARCHAR(160) NOT NULL DEFAULT '',
  ADD COLUMN per_member_limit INT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS marketing_points_order (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_no CHAR(22) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  request_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  product_name VARCHAR(80) NOT NULL,
  cover TEXT NOT NULL,
  specification VARCHAR(80) NOT NULL,
  pickup_location VARCHAR(160) NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_points INT UNSIGNED NOT NULL,
  total_points INT UNSIGNED NOT NULL,
  record_id BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL DEFAULT 2 COMMENT '2 待核销 3 已核销 4 已取消',
  verify_code CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verified_by BIGINT UNSIGNED NULL,
  verified_at DATETIME NULL,
  cancelled_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_order_no (order_no),
  UNIQUE KEY uk_verification (verify_code),
  UNIQUE KEY uk_order_record (record_id),
  UNIQUE KEY uk_order_request (member_id, request_key),
  KEY idx_member_orders (member_id,id),
  KEY idx_product_limit (member_id,product_id,status),
  KEY idx_product_orders (product_id,status),
  KEY idx_order_status (status,id),
  CONSTRAINT fk_points_order_member FOREIGN KEY (member_id) REFERENCES wechat_member(id) ON DELETE SET NULL,
  CONSTRAINT fk_points_order_product FOREIGN KEY (product_id) REFERENCES marketing_points_product(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='积分商城兑换订单';

INSERT INTO sys_permission(code,name,module) VALUES
('marketing.exchange.read','查看兑换订单','marketing'),
('marketing.exchange.verify','核销兑换订单','marketing')
ON DUPLICATE KEY UPDATE is_deprecated=0;

INSERT INTO sys_menu(parent_id,type,name,path,component,icon,sort,permission_code)
SELECT id,'menu','兑换订单','/marketing/points-orders','marketing/points-orders','receipt',3,'marketing.exchange.read'
FROM sys_menu WHERE path='/marketing' AND type='directory'
AND NOT EXISTS (SELECT 1 FROM sys_menu WHERE path='/marketing/points-orders');

INSERT INTO sys_role_permission(role_id,permission_id)
SELECT r.id,p.id FROM sys_role r JOIN sys_permission p
ON p.code IN ('marketing.exchange.read','marketing.exchange.verify')
LEFT JOIN sys_role_permission old ON old.role_id=r.id AND old.permission_id=p.id
WHERE r.is_super=1 AND r.code='super_admin' AND old.role_id IS NULL;

INSERT INTO sys_role_menu(role_id,menu_id)
SELECT r.id,m.id FROM sys_role r JOIN sys_menu m ON m.path IN ('/marketing','/marketing/points-orders')
LEFT JOIN sys_role_menu old ON old.role_id=r.id AND old.menu_id=m.id
WHERE r.is_super=1 AND r.code='super_admin' AND old.role_id IS NULL;
