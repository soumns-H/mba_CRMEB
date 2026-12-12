<?php
declare(strict_types=1);

/** T06-3 菜单管理 HTTP 冒烟（ms_test）。 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; echo ($ok ? '[PASS] ' : '[FAIL] '), $n, ($x !== '' ? " ({$x})" : ''), PHP_EOL; $ok ? $pass++ : $fail++; }
function http(string $m, string $u, array $h = [], ?array $b = null): array {
    $ch = curl_init($u);
    $headers = array_merge($h, ['Connection: close', 'Origin: http://127.0.0.1:5173']);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_0, CURLOPT_HTTPHEADER => $headers]);
    if ($b !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($b)); }
    $raw = (string) curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $j = json_decode($raw, true);
    return ['http' => $code, 'json' => is_array($j) ? $j : null];
}
function login(string $base, string $u, string $p): string {
    $r = http('POST', $base . '/api/v1/auth/login', ['Content-Type: application/json'], ['username' => $u, 'password' => $p]);
    return (string) ($r['json']['data']['access_token'] ?? '');
}

$pw = 'Init-26!';
$tag = bin2hex(random_bytes(4));
$admin = 'm36_admin_' . $tag;
$readonly = 'm36_read_' . $tag;
$roleAdmin = 'm36_role_admin_' . $tag;
$roleRead = 'm36_role_read_' . $tag;
$dirPath = '/m36-' . $tag;
$childPath = '/m36-' . $tag . '/child';

try {
    $ph = password_hash($pw, PASSWORD_ARGON2ID);
    $perm = function (string $code) use ($pdo): int {
        $stmt = $pdo->prepare('SELECT id FROM sys_permission WHERE code=?'); $stmt->execute([$code]);
        $id = (int) ($stmt->fetchColumn() ?: 0);
        if ($id === 0) {
            $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')->execute([$code, $code, 'sys']);
            $id = (int) $pdo->lastInsertId();
        }
        return $id;
    };
    foreach (['sys.menu.read', 'sys.menu.create', 'sys.menu.update', 'sys.menu.delete'] as $c) { $perm($c); }

    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleAdmin, 'menu-admin']);
    $ridAdmin = (int) $pdo->lastInsertId();
    foreach (['sys.menu.read', 'sys.menu.create', 'sys.menu.update', 'sys.menu.delete'] as $c) {
        $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$ridAdmin, $perm($c)]);
    }
    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleRead, 'menu-read']);
    $ridRead = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$ridRead, $perm('sys.menu.read')]);

    foreach ([[$admin, $ridAdmin], [$readonly, $ridRead]] as [$u, $rid]) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$u, $ph, $u]);
        $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $pdo->lastInsertId(), $rid]);
    }
    $tokenAdmin = login($base, $admin, $pw);
    $tokenRead = login($base, $readonly, $pw);
    check('login fixtures', $tokenAdmin !== '' && $tokenRead !== '');

    $authA = ['Authorization: Bearer ' . $tokenAdmin];
    $authR = ['Authorization: Bearer ' . $tokenRead];

    check('no token 401', http('GET', $base . '/api/v1/system/menus')['http'] === 401);
    check('read-only list 200', http('GET', $base . '/api/v1/system/menus', $authR)['http'] === 200);
    check('read-only create 403', http('POST', $base . '/api/v1/system/menus', array_merge($authR, ['Content-Type: application/json']), ['type' => 'directory', 'name' => 'X', 'path' => $dirPath . '/x'])['http'] === 403);

    $r = http('GET', $base . '/api/v1/system/menus', $authA);
    check('admin tree 200', $r['http'] === 200 && is_array($r['json']['data']['list'] ?? null));
    $r = http('GET', $base . '/api/v1/system/menu-options', $authA);
    $opts = $r['json']['data'] ?? [];
    check('menu options', $r['http'] === 200 && count($opts['components'] ?? []) >= 4 && is_array($opts['permission_codes'] ?? null));

    $r = http('POST', $base . '/api/v1/system/menus', array_merge($authA, ['Content-Type: application/json']), [
        'type' => 'directory', 'name' => '冒烟目录', 'path' => $dirPath, 'parent_id' => '0', 'sort' => 1, 'visible' => 1, 'status' => 1,
    ]);
    $dirId = (string) ($r['json']['data']['id'] ?? '');
    check('create directory 200', $r['http'] === 200 && $dirId !== '', 'http=' . $r['http']);
    check('duplicate path 409', http('POST', $base . '/api/v1/system/menus', array_merge($authA, ['Content-Type: application/json']), ['type' => 'directory', 'name' => 'D', 'path' => $dirPath])['http'] === 409);
    check('directory with permission 422', http('POST', $base . '/api/v1/system/menus', array_merge($authA, ['Content-Type: application/json']), ['type' => 'directory', 'name' => 'D', 'path' => $dirPath . '/p', 'permission_code' => 'sys.menu.read'])['http'] === 422);
    check('unknown component 422', http('POST', $base . '/api/v1/system/menus', array_merge($authA, ['Content-Type: application/json']), ['type' => 'menu', 'name' => 'M', 'path' => $dirPath . '/c', 'parent_id' => $dirId, 'component' => 'system/unknown'])['http'] === 422);

    $r = http('POST', $base . '/api/v1/system/menus', array_merge($authA, ['Content-Type: application/json']), [
        'type' => 'directory', 'name' => '子目录', 'path' => $childPath, 'parent_id' => $dirId, 'sort' => 1,
    ]);
    check('create child directory 200', $r['http'] === 200, 'http=' . $r['http']);
    check('delete with children 409', http('DELETE', $base . '/api/v1/system/menus/' . $dirId, $authA)['http'] === 409);

    $r = http('PUT', $base . '/api/v1/system/menus/' . $dirId, array_merge($authA, ['Content-Type: application/json']), ['name' => '冒烟目录改']);
    check('update 200', $r['http'] === 200 && ($r['json']['data']['name'] ?? '') === '冒烟目录改', 'http=' . $r['http']);
    check('status 200', http('PUT', $base . '/api/v1/system/menus/' . $dirId . '/status', array_merge($authA, ['Content-Type: application/json']), ['status' => 0])['http'] === 200);

    // 删除子目录后再删除父目录
    $childId = (string) ($pdo->query("SELECT id FROM sys_menu WHERE path='{$childPath}'")->fetchColumn() ?: '');
    if ($childId !== '') {
        check('delete child 200', http('DELETE', $base . '/api/v1/system/menus/' . $childId, $authA)['http'] === 200);
    }
    check('delete parent 200', http('DELETE', $base . '/api/v1/system/menus/' . $dirId, $authA)['http'] === 200);

    $audit = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type IN ('menu_created','menu_updated','menu_status_changed','menu_deleted')")->fetchColumn();
    check('menu audit events written', $audit >= 5, 'audit=' . $audit);
} finally {
    $userIn = implode(',', array_map([$pdo, 'quote'], [$admin, $readonly]));
    $roleIn = implode(',', array_map([$pdo, 'quote'], [$roleAdmin, $roleRead]));
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$userIn}))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$userIn}))");
    $pdo->exec("DELETE FROM sys_user WHERE username IN ({$userIn})");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role WHERE code IN ({$roleIn})");
    $pdo->exec("DELETE FROM sys_role_menu WHERE menu_id IN (SELECT id FROM sys_menu WHERE path LIKE '/m36-%')");
    $pdo->exec("DELETE FROM sys_menu WHERE path LIKE '/m36-%'");
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
