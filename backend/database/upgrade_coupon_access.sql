-- 已安装环境追加权限和菜单，不覆盖自定义目录、排序和其他角色。
START TRANSACTION;
INSERT INTO sys_permission (code,name,module) VALUES
('marketing.coupon.read','查看优惠券','marketing'),
('marketing.coupon.create','新增优惠券','marketing'),
('marketing.coupon.update','编辑优惠券','marketing'),
('marketing.coupon.delete','删除优惠券','marketing'),
('marketing.coupon.issue','发放优惠券','marketing'),
('marketing.coupon.redeem','核销优惠券','marketing')
ON DUPLICATE KEY UPDATE is_deprecated=0;

INSERT INTO sys_menu(parent_id,type,name,path,component,icon,sort,permission_code)
VALUES (0,'directory','营销管理','/marketing','','megaphone',3,NULL)
ON DUPLICATE KEY UPDATE id=id;

INSERT INTO sys_menu(parent_id,type,name,path,component,icon,sort,permission_code)
SELECT id,'menu','优惠券','/marketing/coupons','marketing/coupons','ticket',1,'marketing.coupon.read'
FROM sys_menu WHERE path='/marketing' AND type='directory'
AND NOT EXISTS (SELECT 1 FROM sys_menu WHERE path='/marketing/coupons');

INSERT INTO sys_role_permission(role_id,permission_id)
SELECT r.id,p.id FROM sys_role r JOIN sys_permission p
ON p.code IN ('marketing.coupon.read','marketing.coupon.create','marketing.coupon.update',
              'marketing.coupon.delete','marketing.coupon.issue','marketing.coupon.redeem')
LEFT JOIN sys_role_permission existing ON existing.role_id=r.id AND existing.permission_id=p.id
WHERE r.is_super=1 AND r.code='super_admin' AND existing.role_id IS NULL;

INSERT INTO sys_role_menu(role_id,menu_id)
SELECT r.id,m.id FROM sys_role r JOIN sys_menu m ON m.path IN ('/marketing','/marketing/coupons')
LEFT JOIN sys_role_menu existing ON existing.role_id=r.id AND existing.menu_id=m.id
WHERE r.is_super=1 AND r.code='super_admin' AND existing.role_id IS NULL;
COMMIT;
