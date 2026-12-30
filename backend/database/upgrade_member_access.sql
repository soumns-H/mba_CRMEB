-- 已安装的基座在迁移后执行。只为内置超管补齐会员权限与菜单，保留已有菜单设置。
START TRANSACTION;
INSERT INTO sys_permission (code, name, module) VALUES
('sys.member.read', '查看会员', 'sys'),
('sys.member.create', '新增会员', 'sys'),
('sys.member.update', '编辑会员', 'sys'),
('sys.member.delete', '删除会员', 'sys')
ON DUPLICATE KEY UPDATE is_deprecated = 0;

INSERT INTO sys_menu (parent_id, type, name, path, component, icon, sort, permission_code, visible, status)
SELECT id, 'menu', '会员管理', '/system/members', 'system/members', 'members', 7, 'sys.member.read', 1, 1
FROM sys_menu WHERE path = '/system' AND type = 'directory'
AND NOT EXISTS (SELECT 1 FROM sys_menu WHERE path = '/system/members');

INSERT INTO sys_role_permission (role_id, permission_id)
SELECT r.id, p.id FROM sys_role r JOIN sys_permission p
ON p.code IN ('sys.member.read','sys.member.create','sys.member.update','sys.member.delete')
LEFT JOIN sys_role_permission rp ON rp.role_id = r.id AND rp.permission_id = p.id
WHERE r.code = 'super_admin' AND r.is_super = 1 AND rp.role_id IS NULL;

INSERT INTO sys_role_menu (role_id, menu_id)
SELECT r.id, m.id FROM sys_role r JOIN sys_menu m ON m.path = '/system/members'
LEFT JOIN sys_role_menu rm ON rm.role_id = r.id AND rm.menu_id = m.id
WHERE r.code = 'super_admin' AND r.is_super = 1 AND rm.role_id IS NULL;
COMMIT;
