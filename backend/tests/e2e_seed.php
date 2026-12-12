<?php
declare(strict_types=1);

/**
 * B4-5 E2E 测试数据：仅操作 ms_test。
 * 用法：php tests/e2e_seed.php seed|cleanup
 */

$dsn = 'mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4';
$pdo = new PDO($dsn, 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}

$password = 'E2e-Pass-2026!';
$users = ['e2e_super', 'e2e_limited', 'e2e_force', 'e2e_roles', 'e2e_roles_viewer'];
$roles = ['e2e_limited_role', 'e2e_roles_role', 'e2e_roles_viewer_role'];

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
    $pdo->prepare('UPDATE sys_menu SET parent_id=? WHERE id=?')->execute([$parentId, $id]);
    return $id;
}

if (($argv[1] ?? '') === 'seed') {
    $hash = password_hash($password, PASSWORD_ARGON2ID);

    // 角色：复用全局超管角色（uk_super 唯一），普通角色独立
    $superRole = (int) $pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
    if ($superRole === 0) {
        $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('e2e_super_role','e2e',1,1)");
        $superRole = (int) $pdo->lastInsertId();
    }

    $pdo->prepare('DELETE FROM sys_role WHERE code=?')->execute(['e2e_limited_role']);
    $pdo->exec("INSERT INTO sys_role (code,name,is_super,status) VALUES ('e2e_limited_role','e2e-limited',0,1)");
    $limitedRole = (int) $pdo->lastInsertId();

    // 权限
    $readUser = permId($pdo, 'sys.user.read');
    foreach (['sys.role.read', 'sys.menu.read', 'sys.permission.read', 'auth.session.read', 'sys.session.revoke'] as $c) {
        permId($pdo, $c);
    }
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$limitedRole, $readUser]);

    // 超管菜单节点带 permission_code，需要对应权限码才能通过菜单过滤
    $stmtPerm = $pdo->prepare('INSERT IGNORE INTO sys_role_permission (role_id,permission_id) VALUES (?,?)');
    foreach (['sys.user.read', 'sys.role.read', 'sys.menu.read', 'sys.permission.read'] as $c) {
        $stmtPerm->execute([$superRole, permId($pdo, $c)]);
    }

    // 菜单（若已存在则校正根节点）
    $root = ensureMenu($pdo, '/system', null, '系统管理', '', null, 1);
    $mUsers = ensureMenu($pdo, '/system/users', '/system', '用户管理', 'system/users', 'sys.user.read', 1);
    $mRoles = ensureMenu($pdo, '/system/roles', '/system', '角色管理', 'system/roles', 'sys.role.read', 2);
    $mMenus = ensureMenu($pdo, '/system/menus', '/system', '菜单管理', 'system/menus', 'sys.menu.read', 3);
    $mPerms = ensureMenu($pdo, '/system/permissions', '/system', '权限清单', 'system/permissions', 'sys.permission.read', 4);

    // 绑定菜单：超管全部；受限角色只绑定根 + 用户管理
    $stmt = $pdo->prepare('INSERT IGNORE INTO sys_role_menu (role_id,menu_id) VALUES (?,?)');
    foreach ([$root, $mUsers, $mRoles, $mMenus, $mPerms] as $mid) {
        $stmt->execute([$superRole, $mid]);
    }
    foreach ([$root, $mUsers] as $mid) {
        $stmt->execute([$limitedRole, $mid]);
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

    // T06-1 角色管理：普通管理员 / 只读查看者
    foreach (['e2e_roles_role' => ['sys.role.read','sys.role.create','sys.role.update','sys.role.bind_permission','sys.role.bind_menu','sys.permission.read'], 'e2e_roles_viewer_role' => ['sys.role.read']] as $rc => $codes) {
        $pdo->prepare('DELETE FROM sys_role WHERE code=?')->execute([$rc]);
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
    echo json_encode([
        'password' => $password,
        'super' => 'e2e_super',
        'limited' => 'e2e_limited',
        'force' => 'e2e_force',
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

if (($argv[1] ?? '') === 'cleanup') {
    $in = implode(',', array_map([$pdo, 'quote'], $users));
    $roleIn = implode(',', array_map([$pdo, 'quote'], $roles));
    $pdo->exec("DELETE FROM auth_pending_op WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM sys_user WHERE username IN ({$in})");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role WHERE code IN ({$roleIn})");
    echo "cleaned\n";
    exit(0);
}

fwrite(STDERR, "usage: e2e_seed.php seed|cleanup\n");
exit(2);
