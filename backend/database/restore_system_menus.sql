-- 老库补齐缺少的两个系统页面。只给新建入口绑定原有读取权限，不改已经手工配置的菜单。
START TRANSACTION;
SET @add_audit = NOT EXISTS (SELECT 1 FROM sys_menu WHERE path = '/system/audit');
SET @add_sessions = NOT EXISTS (SELECT 1 FROM sys_menu WHERE path = '/system/sessions');

INSERT INTO sys_menu (parent_id, type, name, path, component, icon, sort, permission_code, visible, status)
SELECT parent.id, 'menu', page.title, page.path, page.component, page.icon, page.sort, page.permission_code, 1, 1
FROM sys_menu parent
CROSS JOIN (
    SELECT '审计日志' title, '/system/audit' path, 'system/audit' component, 'audit' icon, 5 sort, 'sys.audit.read' permission_code
    WHERE @add_audit
    UNION ALL
    SELECT 'Session 管理', '/system/sessions', 'system/sessions', 'sessions', 6, 'sys.session.read'
    WHERE @add_sessions
) page
WHERE parent.path = '/system' AND parent.type = 'directory';

INSERT INTO sys_role_menu (role_id, menu_id)
SELECT rp.role_id, m.id
FROM sys_menu m
JOIN sys_permission p ON p.code = m.permission_code AND p.is_deprecated = 0
JOIN sys_role_permission rp ON rp.permission_id = p.id
WHERE (@add_audit AND m.path = '/system/audit')
   OR (@add_sessions AND m.path = '/system/sessions');

UPDATE sys_menu SET name = '权限与角色'
WHERE path = '/system/roles' AND component = 'system/roles' AND name = '角色管理';
COMMIT;
