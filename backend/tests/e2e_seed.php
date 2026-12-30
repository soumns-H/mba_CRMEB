<?php
declare(strict_types=1);

/**
 * B4-5 E2E 测试数据：仅操作 ms_test。
 * 用法：php tests/e2e_seed.php seed|cleanup
 */

require_once __DIR__ . '/Support/TestDatabase.php';
$pdo = TestDatabase::connect();

$password = 'E2e-Pass-2026!';
$users = ['e2e_super', 'e2e_limited', 'e2e_force', 'e2e_roles', 'e2e_roles_viewer', 'e2e_users', 'e2e_create_only', 'e2e_reset_only', 'e2e_reset_target', 'e2e_nomenu', 'e2e_menus', 'e2e_audit', 'e2e_sessions', 'e2e_sessions_viewer', 'e2e_session_target', 'e2e_s4c_target'];
$roles = ['e2e_limited_role', 'e2e_roles_role', 'e2e_roles_viewer_role', 'e2e_users_role', 'e2e_create_only_role', 'e2e_reset_only_role', 'e2e_nomenu_role', 'e2e_menus_role', 'e2e_audit_role', 'e2e_sessions_role', 'e2e_sessions_viewer_role', 'e2e_s4c_user_read_role', 'e2e_s4c_role_read_role'];

function permId(PDO $pdo, string $code): int
{
    $stmt = $pdo->prepare('SELECT id FROM sys_permission WHERE code=?');
    $stmt->execute([$code]);
    $id = (int) ($stmt->fetchColumn() ?: 0);
    if ($id === 0) {
        $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')
            ->execute([$code, $code, explode('.', $code)[0]]);
        $id = (int) $pdo->lastInsertId();
    }
    return $id;
}

function menuId(PDO $pdo, string $path): int
{
    $stmt = $pdo->prepare('SELECT id FROM sys_menu WHERE path=?');
    $stmt->execute([$path]);
    return (int) ($stmt->fetchColumn() ?: 0);
}

function ensureMenu(PDO $pdo, string $path, ?string $parentPath, string $name, string $component, ?string $perm, int $sort): int
{
    $id = menuId($pdo, $path);
    $parentId = $parentPath === null ? 0 : menuId($pdo, $parentPath);
    if ($id === 0) {
        $pdo->prepare('INSERT INTO sys_menu (parent_id,type,name,path,component,icon,sort,permission_code,status,visible) VALUES (?,?,?,?,?,?,?,?,1,1)')
            ->execute([$parentId, $parentPath === null ? 'directory' : 'menu', $name, $path, $component, '', $sort, $perm]);
        return (int) $pdo->lastInsertId();
    }
    $pdo->prepare('UPDATE sys_menu SET parent_id=?, name=? WHERE id=?')->execute([$parentId, $name, $id]);
    return $id;
}

/** 规范超管必须拥有 sys.role.bind_permission；测试临时移除后由此恢复。 */
function ensureSuperBindPermission(PDO $pdo): void
{
    $roleId = (int) $pdo->query("SELECT id FROM sys_role WHERE code='super_admin' AND is_super=1 AND status=1")->fetchColumn();
    $permissionId = (int) $pdo->query("SELECT id FROM sys_permission WHERE code='sys.role.bind_permission'")->fetchColumn();
    if ($roleId > 0 && $permissionId > 0) {
        $pdo->prepare('INSERT IGNORE INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$roleId, $permissionId]);
    }
}

/** 静态 Fixture 角色：先取旧 ID，清理全部关联，再删除角色。 */
function cleanupStaticFixtureRoles(PDO $pdo, array $roleCodes): void
{
    if ($roleCodes === []) {
        return;
    }
    $in = implode(',', array_map([$pdo, 'quote'], $roleCodes));
    $ids = array_map('intval', $pdo->query("SELECT id FROM sys_role WHERE code IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
    if ($ids === []) {
        return;
    }
    $idIn = implode(',', $ids);
    $pdo->exec("DELETE FROM sys_user_role WHERE role_id IN ({$idIn})");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN ({$idIn})");
    $pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN ({$idIn})");
    $pdo->exec("DELETE FROM sys_role WHERE id IN ({$idIn})");
}

/** 只清理明确由 E2E 动态创建的用户/角色/菜单，幂等。 */
function cleanupDynamicFixtures(PDO $pdo): void
{
    $userIds = array_map('intval', $pdo->query("SELECT id FROM sys_user WHERE LEFT(username, CHAR_LENGTH('e2e_user_')) = 'e2e_user_' OR LEFT(username, CHAR_LENGTH('e2e_edit_')) = 'e2e_edit_' OR LEFT(username, CHAR_LENGTH('e2e_create_only_')) = 'e2e_create_only_'")->fetchAll(PDO::FETCH_COLUMN));
    $roleIds = array_map('intval', $pdo->query("SELECT id FROM sys_role WHERE LEFT(code, CHAR_LENGTH('e2e_ui_')) = 'e2e_ui_' OR LEFT(code, CHAR_LENGTH('e2e_page_')) = 'e2e_page_' OR code IN ('e2e_super_role','e2e_legacy_role')")->fetchAll(PDO::FETCH_COLUMN));
    $userIn = $userIds === [] ? 'NULL' : implode(',', $userIds);
    $roleIn = $roleIds === [] ? 'NULL' : implode(',', $roleIds);

    if ($userIds !== []) {
        $pdo->exec("DELETE FROM auth_pending_op WHERE user_id IN ({$userIn}) OR session_id IN (SELECT id FROM auth_session WHERE user_id IN ({$userIn}))");
        $pdo->exec("DELETE FROM auth_session WHERE user_id IN ({$userIn})");
    }
    if ($userIds !== [] || $roleIds !== []) {
        $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN ({$userIn}) OR role_id IN ({$roleIn})");
    }
    if ($userIds !== []) {
        $pdo->exec("DELETE FROM sys_user WHERE id IN ({$userIn})");
    }
    if ($roleIds !== []) {
        $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN ({$roleIn})");
        $pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN ({$roleIn})");
        $pdo->exec("DELETE FROM sys_role WHERE id IN ({$roleIn})");
    }
    $pdo->exec("DELETE FROM sys_role_menu WHERE menu_id IN (SELECT id FROM sys_menu WHERE LEFT(path, CHAR_LENGTH('/e2e-')) = '/e2e-')");
    $pdo->exec("DELETE FROM sys_menu WHERE LEFT(path, CHAR_LENGTH('/e2e-')) = '/e2e-'");
}

/**
 * 静态 Fixture 用户：先按旧用户名取旧 ID，清旧 Session/pending，再删除用户。
 * @param string[] $usernames
 */
function cleanupStaticFixtureUsers(PDO $pdo, array $usernames): void
{
    if ($usernames === []) {
        return;
    }
    $in = implode(',', array_map([$pdo, 'quote'], $usernames));
    $ids = array_map('intval', $pdo->query("SELECT id FROM sys_user WHERE username IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $idIn = implode(',', $ids);
        $pdo->exec("DELETE FROM auth_pending_op WHERE user_id IN ({$idIn}) OR session_id IN (SELECT id FROM auth_session WHERE user_id IN ({$idIn}))");
        $pdo->exec("DELETE FROM auth_session WHERE user_id IN ({$idIn})");
        $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN ({$idIn})");
        $pdo->exec("DELETE FROM sys_user WHERE id IN ({$idIn})");
    }
}

if (($argv[1] ?? '') === 'promote') {
    // 恢复角色管理员的 sys.role.create 绑定（测试收尾）
    $stmt = $pdo->prepare("SELECT id FROM sys_role WHERE code='e2e_roles_role'");
    $stmt->execute();
    $rid = (int) ($stmt->fetchColumn() ?: 0);
    $stmt = $pdo->prepare("SELECT id FROM sys_permission WHERE code='sys.role.create'");
    $stmt->execute();
    $pid = (int) ($stmt->fetchColumn() ?: 0);
    if ($rid > 0 && $pid > 0) {
        $exists = $pdo->prepare('SELECT 1 FROM sys_role_permission WHERE role_id=? AND permission_id=?');
        $exists->execute([$rid, $pid]);
        if (!$exists->fetchColumn()) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id, permission_id) VALUES (?,?)')->execute([$rid, $pid]);
        }
    }
    echo "promoted\n";
    exit(0);
}

if (($argv[1] ?? '') === 'demote') {
    // 移除角色管理员的 sys.role.create 绑定，用于真实 403 通知验证
    $stmt = $pdo->prepare("SELECT id FROM sys_role WHERE code='e2e_roles_role'");
    $stmt->execute();
    $rid = (int) ($stmt->fetchColumn() ?: 0);
    $pid = (int) $pdo->query("SELECT id FROM sys_permission WHERE code='sys.role.create'")->fetchColumn();
    if ($rid > 0 && $pid > 0) {
        $pdo->prepare('DELETE FROM sys_role_permission WHERE role_id=? AND permission_id=?')->execute([$rid, $pid]);
    }
    echo "demoted\n";
    exit(0);
}

if (($argv[1] ?? '') === 'seed') {
    $hash = password_hash($password, PASSWORD_ARGON2ID);
    cleanupDynamicFixtures($pdo);
    cleanupStaticFixtureUsers($pdo, $users);
    cleanupStaticFixtureRoles($pdo, $roles);

    // PHPUnit 的种子重试用例可能留下没有 admin 的测试库。仅补一条不可登录的测试记录。
    $pdo->exec("INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password)
        SELECT 'admin','!e2e-admin-protection','E2E 内置管理员',0,0
        WHERE NOT EXISTS (SELECT 1 FROM sys_user WHERE username='admin')");

    // 超管只允许使用规范 super_admin；基线异常时失败，不得创建替代超管
    $super = $pdo->query("SELECT id,is_super,status FROM sys_role WHERE code='super_admin'")->fetch(PDO::FETCH_ASSOC);
    if ($super === false || (int) $super['is_super'] !== 1 || (int) $super['status'] !== 1) {
        fwrite(STDERR, "ABORT: super_admin 基线异常（code/is_super/status），请先修复测试库\n");
        exit(2);
    }
    $superRole = (int) $super['id'];

    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute(['e2e_limited_role','e2e-limited']);
    $limitedRole = (int) $pdo->lastInsertId();

    // 权限
    $readUser = permId($pdo, 'sys.user.read');
    foreach (['sys.role.read', 'sys.menu.read', 'sys.permission.read', 'auth.session.read', 'sys.session.revoke'] as $c) {
        permId($pdo, $c);
    }
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$limitedRole, $readUser]);

    // 超管菜单节点带 permission_code，需要对应权限码才能通过菜单过滤
    $stmtPerm = $pdo->prepare('INSERT IGNORE INTO sys_role_permission (role_id,permission_id) VALUES (?,?)');
    foreach (['sys.user.read', 'sys.role.read', 'sys.menu.read', 'sys.permission.read', 'sys.audit.read', 'sys.session.read', 'sys.member.read', 'sys.member.create', 'sys.member.update', 'sys.member.delete'] as $c) {
        $stmtPerm->execute([$superRole, permId($pdo, $c)]);
    }

    // 测试菜单统一使用标准父级与页面标题
    $root = ensureMenu($pdo, '/system', null, '系统管理', '', null, 1);
    $mUsers = ensureMenu($pdo, '/system/users', '/system', '用户管理', 'system/users', 'sys.user.read', 1);
    $mRoles = ensureMenu($pdo, '/system/roles', '/system', '权限与角色', 'system/roles', 'sys.role.read', 2);
    $mMenus = ensureMenu($pdo, '/system/menus', '/system', '菜单管理', 'system/menus', 'sys.menu.read', 3);
    $mAudit = ensureMenu($pdo, '/system/audit', '/system', '审计日志', 'system/audit', 'sys.audit.read', 5);
    $mSessions = ensureMenu($pdo, '/system/sessions', '/system', 'Session 管理', 'system/sessions', 'sys.session.read', 6);

    $mMembers = ensureMenu($pdo, '/system/members', '/system', '会员管理', 'system/members', 'sys.member.read', 7);

    // 绑定菜单：超管全部；受限角色只绑定根 + 用户管理
    $stmt = $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)');
    foreach ([$root, $mUsers, $mRoles, $mMenus, $mAudit, $mSessions, $mMembers] as $mid) {
        $stmt->execute([$superRole, $mid]);
    }
    foreach ([$root, $mUsers] as $mid) {
        $stmt->execute([$limitedRole, $mid]);
    }

    // S4-1c：目标用户多角色并集与角色移除闭环
    foreach ([
        'e2e_s4c_user_read_role' => ['sys.user.read', $mUsers],
        'e2e_s4c_role_read_role' => ['sys.role.read', $mRoles],
    ] as $rc => [$permCode, $menuId]) {
        $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('{$rc}','{$rc}',0,1)");
        $rid = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid, permId($pdo, $permCode)]);
        $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$rid, $root]);
        $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$rid, $menuId]);
        $s4cRoles[$rc] = $rid;
    }

    // 用户
    foreach ($users as $name) {
        $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute([$name]);
    }
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_super', $hash, 'E2E 超管']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_limited', $hash, 'E2E 受限']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,1)')->execute(['e2e_force', $hash, 'E2E 强制改密']);

    $ids = [];
    foreach ($users as $name) {
        $stmt = $pdo->prepare('SELECT id FROM sys_user WHERE username=?');
        $stmt->execute([$name]);
        $ids[$name] = (int) $stmt->fetchColumn();
    }
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids['e2e_super'], $superRole]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids['e2e_limited'], $limitedRole]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids['e2e_force'], $superRole]);

    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_s4c_target', $hash, 'E2E S4C 目标']);
    $targetId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$targetId, $s4cRoles['e2e_s4c_user_read_role']]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$targetId, $s4cRoles['e2e_s4c_role_read_role']]);

    // T06-1 角色管理：普通管理员 / 只读查看者
    foreach (['e2e_roles_role' => ['sys.role.read','sys.role.create','sys.role.update','sys.role.bind_permission','sys.role.bind_menu','sys.permission.read'], 'e2e_roles_viewer_role' => ['sys.role.read']] as $rc => $codes) {
        $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('{$rc}','{$rc}',0,1)");
        $rid = (int) $pdo->lastInsertId();
        foreach ($codes as $code) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid, permId($pdo, $code)]);
        }
        $roleIds[$rc] = $rid;
    }
    foreach (['e2e_roles' => 'e2e_roles_role', 'e2e_roles_viewer' => 'e2e_roles_viewer_role'] as $un => $rc) {
        $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute([$un]);
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$un, $hash, $un]);
        $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $roleIds[$rc]]);
    }
    // 保证菜单目录非空，供角色绑定页使用
    if ((int) $pdo->query('SELECT COUNT(*) FROM sys_menu')->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO sys_menu (parent_id,type,name,path,component,icon,sort,permission_code,status,visible) VALUES (0,'directory','系统管理','/system','','',1,NULL,1,1)");
    }
    // 分页/搜索/筛选：22 个分页角色 + 1 个已绑定废弃权限的角色
    $pageRoles = [];
    for ($i = 1; $i <= 22; $i++) {
        $code = 'e2e_page_' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $pageRoles[] = $code;
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,?)')->execute([$code, '分页角色' . $i, $i % 2]);
    }
    $legacyRole = 'e2e_legacy_role';
    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$legacyRole, '废弃权限角色']);
    $legacyRid = (int) $pdo->lastInsertId();
    $stmtLegacy = $pdo->prepare('SELECT id FROM sys_permission WHERE code=?');
    $stmtLegacy->execute(['sys.legacy.read']);
    $legacyPid = (int) ($stmtLegacy->fetchColumn() ?: 0);
    if ($legacyPid === 0) {
        $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,1)')->execute(['sys.legacy.read', '旧权限', 'sys']);
        $legacyPid = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$legacyRid, $legacyPid]);
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$legacyRid, permId($pdo, 'sys.role.read')]);

    // T06-2 用户管理：拥有完整用户管理权限的普通管理员
    $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('e2e_users_role','e2e-users',0,1)");
    $usersRole = (int) $pdo->lastInsertId();
    foreach (['sys.user.read', 'sys.user.create', 'sys.user.update', 'sys.user.disable', 'sys.user.assign_role', 'sys.user.reset_password'] as $code) {
        $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$usersRole, permId($pdo, $code)]);
    }
    $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute(['e2e_users']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_users', $hash, 'E2E 用户管理员']);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $usersRole]);

    // T06-2 用户管理：create-only / reset-only 权限组合
    $partial = [
        'e2e_create_only_role' => ['e2e_create_only', ['sys.user.read', 'sys.user.create']],
        'e2e_reset_only_role'  => ['e2e_reset_only', ['sys.user.read', 'sys.user.reset_password']],
    ];
    foreach ($partial as $roleCode => [$userName, $codes]) {
        $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('{$roleCode}','{$roleCode}',0,1)");
        $rid = (int) $pdo->lastInsertId();
        foreach ($codes as $code) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid, permId($pdo, $code)]);
        }
        $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute([$userName]);
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$userName, $hash, $userName]);
        $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $rid]);
    }
    $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute(['e2e_reset_target']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_reset_target', $hash, 'E2E 重置目标']);

    // 无菜单绑定的角色/用户：前端空菜单状态
    $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('e2e_nomenu_role','e2e-nomenu',0,1)");
    $nomenuRole = (int) $pdo->lastInsertId();
    $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute(['e2e_nomenu']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_nomenu', $hash, '无菜单用户']);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $nomenuRole]);

    // 菜单管理：完整菜单权限（S3-a E2E）
    $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('e2e_menus_role','e2e-menus',0,1)");
    $menusRole = (int) $pdo->lastInsertId();
    foreach (['sys.menu.read', 'sys.menu.create', 'sys.menu.update', 'sys.menu.delete'] as $code) {
        $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$menusRole, permId($pdo, $code)]);
    }
    $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute(['e2e_menus']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_menus', $hash, 'E2E 菜单管理员']);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $menusRole]);
    $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$menusRole, $root]);
    $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$menusRole, $mMenus]);
    // 菜单即时刷新 E2E 基线：名称/状态归位
    $pdo->exec("UPDATE sys_menu SET name='菜单管理', status=1, visible=1 WHERE path='/system/menus'");

    // 审计日志：只读权限 + 审计菜单（S3-b E2E）
    $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('e2e_audit_role','e2e-audit',0,1)");
    $auditRole = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$auditRole, permId($pdo, 'sys.audit.read')]);
    $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$auditRole, $root]);
    $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$auditRole, $mAudit]);
    $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute(['e2e_audit']);
    $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute(['e2e_audit', $hash, 'E2E 审计只读']);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $auditRole]);

    // Session 管理：读写管理员、只读用户、真实 Session 目标用户（S3-c E2E）
    foreach ([['e2e_sessions_role', ['sys.session.read', 'sys.session.revoke']], ['e2e_sessions_viewer_role', ['sys.session.read']]] as [$roleCode, $codes]) {
        $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('{$roleCode}','{$roleCode}',0,1)");
        $rid = (int) $pdo->lastInsertId();
        foreach ($codes as $code) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid, permId($pdo, $code)]);
        }
        $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$rid, $root]);
        $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)')->execute([$rid, $mSessions]);
        $GLOBALS['s3c_role_ids'][$roleCode] = $rid;
    }
    foreach ([['e2e_sessions', 'e2e_sessions_role'], ['e2e_sessions_viewer', 'e2e_sessions_viewer_role'], ['e2e_session_target', null]] as [$name, $roleCode]) {
        $pdo->prepare('DELETE FROM sys_user WHERE username=?')->execute([$name]);
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$name, $hash, $name]);
        $uid = (int) $pdo->lastInsertId();
        if ($roleCode !== null) {
            $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$uid, $GLOBALS['s3c_role_ids'][$roleCode]]);
        }
    }

    // 清理测试用户历史 Session/pending，重置熔断，避免污染本轮
    $userIn = implode(',', array_map([$pdo, 'quote'], $users));
    $pdo->exec("DELETE FROM auth_pending_op WHERE session_id IN (SELECT id FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$userIn})))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$userIn}))");
    $pdo->exec("UPDATE auth_runtime_state SET state='healthy', tripped_at=NULL WHERE id=1");
    ensureSuperBindPermission($pdo);

    echo json_encode([
        'password' => $password,
        'super' => 'e2e_super',
        'limited' => 'e2e_limited',
        'force' => 'e2e_force',
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

if (($argv[1] ?? '') === 'cleanup') {
    $pdo->exec("DELETE FROM sys_user WHERE username='admin' AND password_hash='!e2e-admin-protection' AND status=0");
    cleanupDynamicFixtures($pdo);
    cleanupStaticFixtureUsers($pdo, $users);
    cleanupStaticFixtureRoles($pdo, $roles);
    $pdo->exec("DELETE FROM sys_role_menu WHERE menu_id IN (SELECT id FROM sys_menu WHERE LEFT(path, CHAR_LENGTH('/e2e-')) = '/e2e-')");
    $pdo->exec("DELETE FROM sys_menu WHERE LEFT(path, CHAR_LENGTH('/e2e-')) = '/e2e-'");
    $pdo->exec('UPDATE auth_runtime_state SET state=\'healthy\', tripped_at=NULL WHERE id=1');
    ensureSuperBindPermission($pdo);
    echo "cleaned\n";
    exit(0);
}

fwrite(STDERR, "usage: e2e_seed.php seed|cleanup\n");
exit(2);
