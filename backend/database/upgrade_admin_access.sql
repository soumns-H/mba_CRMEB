-- 适用于已初始化的基座。仅补齐内置超管的用户删除权限，不覆盖运营角色的授权。
START TRANSACTION;
INSERT INTO sys_permission (code, name, module)
SELECT 'sys.user.delete', '删除用户', 'sys'
WHERE NOT EXISTS (SELECT 1 FROM sys_permission WHERE code = 'sys.user.delete');

INSERT INTO sys_role_permission (role_id, permission_id)
SELECT r.id, p.id FROM sys_role r
JOIN sys_permission p ON p.code = 'sys.user.delete' AND p.is_deprecated = 0
LEFT JOIN sys_role_permission rp ON rp.role_id = r.id AND rp.permission_id = p.id
WHERE r.code = 'super_admin' AND r.is_super = 1 AND rp.role_id IS NULL;

-- 只清除已合并的标准叶子节点及其菜单绑定，保留权限码及角色的实际权限。
DELETE rm, m FROM sys_menu m
LEFT JOIN sys_role_menu rm ON rm.menu_id = m.id
LEFT JOIN sys_menu child ON child.parent_id = m.id
WHERE m.path = '/system/permissions' AND m.component = 'system/permissions'
  AND m.type = 'menu' AND child.id IS NULL;
COMMIT;
