<?php
declare(strict_types=1);

/**
 * S4-1c 超管绕过证据：临时移除/恢复 super_admin 对
 * sys.role.bind_permission 的唯一精确关联。仅限 ms_test。
 * 用法：php tests/e2e_super_permission.php remove|restore|check
 */

$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}

$action = $argv[1] ?? 'check';
$role = $pdo->query("SELECT id,code,is_super,status FROM sys_role WHERE code='super_admin'")->fetch(PDO::FETCH_ASSOC);
if ($role === false || (int) $role['is_super'] !== 1 || (int) $role['status'] !== 1) {
    fwrite(STDERR, "ABORT: super_admin 基线异常\n");
    exit(2);
}
$roleId = (int) $role['id'];
$permissionId = (int) $pdo->query("SELECT id FROM sys_permission WHERE code='sys.role.bind_permission'")->fetchColumn();
if ($permissionId === 0) {
    fwrite(STDERR, "ABORT: sys.role.bind_permission 不存在\n");
    exit(2);
}
$exists = function () use ($pdo, $roleId, $permissionId): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM sys_role_permission WHERE role_id=? AND permission_id=?');
    $stmt->execute([$roleId, $permissionId]);
    return (int) $stmt->fetchColumn() > 0;
};

if ($action === 'remove') {
    $existedBefore = $exists();
    $stmt = $pdo->prepare('DELETE FROM sys_role_permission WHERE role_id=? AND permission_id=?');
    $stmt->execute([$roleId, $permissionId]);
    if ($exists()) {
        fwrite(STDERR, "ABORT: 精确关联删除失败\n");
        exit(1);
    }
} elseif ($action === 'restore') {
    $existedBefore = $exists();
    $pdo->prepare('INSERT IGNORE INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$roleId, $permissionId]);
    if (!$exists()) {
        fwrite(STDERR, "ABORT: 精确关联恢复失败\n");
        exit(1);
    }
} elseif ($action !== 'check') {
    fwrite(STDERR, "usage: remove|restore|check\n");
    exit(2);
} else {
    $existedBefore = $exists();
}

$after = $pdo->query("SELECT id,code,is_super,status FROM sys_role WHERE code='super_admin'")->fetch(PDO::FETCH_ASSOC);
if ($after === false || (int) $after['is_super'] !== 1 || (int) $after['status'] !== 1 || $after['code'] !== 'super_admin') {
    fwrite(STDERR, "ABORT: super_admin 身份/状态被改变\n");
    exit(1);
}
echo json_encode([
    'ok' => true,
    'action' => $action,
    'role_id' => $roleId,
    'permission_id' => $permissionId,
    'exists' => $exists(),
    'existed_before' => $existedBefore,
    'role' => $after,
], JSON_UNESCAPED_UNICODE), PHP_EOL;
