-- 存量项目只追加独立的操作权限，其他角色由管理员授权。
START TRANSACTION;
INSERT INTO sys_permission (code,name,module) VALUES
('sys.member.points_adjust','调整会员积分','sys'),
('sys.member.points_reverse','回退会员积分','sys'),
('marketing.coupon.undo_redeem','撤销优惠券核销','marketing')
ON DUPLICATE KEY UPDATE is_deprecated=0;

INSERT INTO sys_role_permission(role_id,permission_id)
SELECT r.id,p.id FROM sys_role r JOIN sys_permission p
ON p.code IN ('sys.member.points_adjust','sys.member.points_reverse','marketing.coupon.undo_redeem')
LEFT JOIN sys_role_permission existing ON existing.role_id=r.id AND existing.permission_id=p.id
WHERE r.is_super=1 AND r.code='super_admin' AND existing.role_id IS NULL;
COMMIT;
