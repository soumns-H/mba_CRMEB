CREATE TABLE IF NOT EXISTS marketing_points_product (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  image_url VARCHAR(1024) NOT NULL DEFAULT '',
  description VARCHAR(1000) NOT NULL DEFAULT '',
  points INT UNSIGNED NOT NULL,
  stock INT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL DEFAULT 0,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_product_listing(deleted_at,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='积分商城商品';

INSERT INTO sys_permission (code,name,module) VALUES
('marketing.product.read','查看积分商品','marketing'),
('marketing.product.create','新增积分商品','marketing'),
('marketing.product.update','编辑积分商品','marketing'),
('marketing.product.publish','上下架积分商品','marketing'),
('marketing.product.delete','删除积分商品','marketing')
ON DUPLICATE KEY UPDATE is_deprecated=0;

INSERT INTO sys_menu(parent_id,type,name,path,component,icon,sort,permission_code)
VALUES (0,'directory','营销管理','/marketing','','megaphone',3,NULL)
ON DUPLICATE KEY UPDATE id=id;

INSERT INTO sys_menu(parent_id,type,name,path,component,icon,sort,permission_code)
SELECT id,'menu','积分商城','/marketing/points-products','marketing/points-products','shopping-bag',2,'marketing.product.read'
FROM sys_menu WHERE path='/marketing' AND type='directory'
AND NOT EXISTS (SELECT 1 FROM sys_menu WHERE path='/marketing/points-products');

INSERT INTO sys_role_permission(role_id,permission_id)
SELECT r.id,p.id FROM sys_role r JOIN sys_permission p
ON p.code IN ('marketing.product.read', 'marketing.product.create', 'marketing.product.update', 'marketing.product.publish', 'marketing.product.delete')
LEFT JOIN sys_role_permission existing ON existing.role_id=r.id AND existing.permission_id=p.id
WHERE r.is_super=1 AND r.code='super_admin' AND existing.role_id IS NULL;

INSERT INTO sys_role_menu(role_id,menu_id)
SELECT r.id,m.id FROM sys_role r JOIN sys_menu m ON m.path IN ('/marketing','/marketing/points-products')
LEFT JOIN sys_role_menu existing ON existing.role_id=r.id AND existing.menu_id=m.id
WHERE r.is_super=1 AND r.code='super_admin' AND existing.role_id IS NULL;
