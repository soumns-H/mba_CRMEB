<?php
declare(strict_types=1);

/** T06-1-HTTP：普通角色（非超管）权限组合冒烟。 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass,$fail; echo ($ok?'[PASS] ':'[FAIL] '),$n,($x!==''?" ($x)":''),PHP_EOL; $ok?$pass++:$fail++; }
function http(string $m, string $u, array $h = [], ?array $b = null): array {
    $ch = curl_init($u); $headers = array_merge($h, ['Connection: close']);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST=>$m, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_0, CURLOPT_HTTPHEADER=>$headers]);
    if ($b !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($b)); }
    $raw=(string)curl_exec($ch); $code=(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $j=json_decode($raw,true); return ['http'=>$code,'json'=>is_array($j)?$j:null];
}
function login(string $base,string $u,string $p): string { $r=http('POST',$base.'/api/v1/auth/login',['Content-Type: application/json'],['username'=>$u,'password'=>$p]); return (string)($r['json']['data']['access_token'] ?? ''); }

$pw='Qa-Combo-Pass-2026!'; $tag=bin2hex(random_bytes(4));
$combos = [
    'read'  => ['sys.role.read'],
    'menu'  => ['sys.role.read', 'sys.role.bind_menu'],
    'perm'  => ['sys.role.read', 'sys.role.bind_permission'],
    'both'  => ['sys.role.read', 'sys.role.bind_menu', 'sys.role.bind_permission'],
    'audit' => ['sys.role.read', 'sys.permission.read'],
];
$userNames = []; $roleCodes = [];
$victimCode = 'combo_victim_' . $tag;

try {
    $ph = password_hash($pw, PASSWORD_ARGON2ID);
    $perm = function (string $code) use ($pdo): int {
        $stmt=$pdo->prepare('SELECT id FROM sys_permission WHERE code=?'); $stmt->execute([$code]);
        $id=(int)($stmt->fetchColumn() ?: 0);
        if ($id === 0) { $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')->execute([$code,$code,'sys']); $id=(int)$pdo->lastInsertId(); }
        return $id;
    };

    foreach ($combos as $key => $codes) {
        $roleCode = 'combo_' . $key . '_' . $tag; $userName = 'combo_' . $key . '_' . $tag;
        $roleCodes[] = $roleCode; $userNames[] = $userName;
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleCode,$key]);
        $rid=(int)$pdo->lastInsertId();
        foreach ($codes as $code) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid,$perm($code)]);
        }
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$userName,$ph,$key]);
        $uid=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$uid,$rid]);
    }

    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$victimCode,'victim']);
    $victimId=(string)$pdo->lastInsertId();
    $menuId=(int)$pdo->query('SELECT id FROM sys_menu ORDER BY id LIMIT 1')->fetchColumn();
    if ($menuId === 0) {
        $pdo->exec("INSERT INTO sys_menu (parent_id,type,name,path,component,sort,status,visible) VALUES (0,'directory','系统','/system','',1,1,1)");
        $menuId=(int)$pdo->lastInsertId();
    }

    $tokens = [];
    foreach ($userNames as $i => $u) { $tokens[$i] = login($base, $u, $pw); }

    $call = function (string $method, string $path, string $token, ?array $body = null) use ($base): array {
        $headers = ['Authorization: Bearer ' . $token];
        if ($body !== null) { $headers[] = 'Content-Type: application/json'; }
        return http($method, $base . $path, $headers, $body);
    };

    // read only
    check('read: detail 200', $call('GET', '/api/v1/system/roles/' . $victimId, $tokens[0])['http'] === 200);
    check('read: menu-options 403', $call('GET', '/api/v1/system/role-menu-options', $tokens[0])['http'] === 403);
    check('read: permission-options 403', $call('GET', '/api/v1/system/role-permission-options', $tokens[0])['http'] === 403);
    check('read: bind menus 403', $call('PUT', '/api/v1/system/roles/' . $victimId . '/menus', $tokens[0], ['menu_ids'=>[]])['http'] === 403);

    // menu binder
    check('menu: menu-options 200', $call('GET', '/api/v1/system/role-menu-options', $tokens[1])['http'] === 200);
    check('menu: permission-options 403', $call('GET', '/api/v1/system/role-permission-options', $tokens[1])['http'] === 403);
    check('menu: bind menus 200', $call('PUT', '/api/v1/system/roles/' . $victimId . '/menus', $tokens[1], ['menu_ids'=>[(string)$menuId]])['http'] === 200);
    check('menu: bind permissions 403', $call('PUT', '/api/v1/system/roles/' . $victimId . '/permissions', $tokens[1], ['permission_codes'=>[]])['http'] === 403);

    // permission binder
    check('perm: permission-options 200', $call('GET', '/api/v1/system/role-permission-options', $tokens[2])['http'] === 200);
    check('perm: menu-options 403', $call('GET', '/api/v1/system/role-menu-options', $tokens[2])['http'] === 403);
    check('perm: bind permissions 200', $call('PUT', '/api/v1/system/roles/' . $victimId . '/permissions', $tokens[2], ['permission_codes'=>[]])['http'] === 200);
    check('perm: bind menus 403', $call('PUT', '/api/v1/system/roles/' . $victimId . '/menus', $tokens[2], ['menu_ids'=>[]])['http'] === 403);

    // both binders
    check('both: menu-options 200', $call('GET', '/api/v1/system/role-menu-options', $tokens[3])['http'] === 200);
    check('both: permission-options 200', $call('GET', '/api/v1/system/role-permission-options', $tokens[3])['http'] === 200);
    check('both: bind menus 200', $call('PUT', '/api/v1/system/roles/' . $victimId . '/menus', $tokens[3], ['menu_ids'=>[]])['http'] === 200);

    // catalog reader only
    check('audit: permission catalog 200', $call('GET', '/api/v1/system/permissions', $tokens[4])['http'] === 200);
    check('audit: menu-options 403', $call('GET', '/api/v1/system/role-menu-options', $tokens[4])['http'] === 403);
    check('audit: bind permissions 403', $call('PUT', '/api/v1/system/roles/' . $victimId . '/permissions', $tokens[4], ['permission_codes'=>[]])['http'] === 403);
} finally {
    $userIn = implode(',', array_map([$pdo,'quote'], $userNames));
    $roleIn = implode(',', array_map([$pdo,'quote'], array_merge($roleCodes, [$victimCode])));
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$userIn}))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$userIn}))");
    $pdo->exec("DELETE FROM sys_user WHERE username IN ({$userIn})");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role WHERE code IN ({$roleIn})");
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail===0?0:1);
