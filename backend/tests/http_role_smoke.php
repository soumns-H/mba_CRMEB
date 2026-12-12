<?php
declare(strict_types=1);

/** T06-1 角色管理 HTTP 冒烟（ms_test）。 */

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

$pw='Qa-Role-Pass-2026!'; $tag=bin2hex(random_bytes(4));
$admin='role_admin_'.$tag; $limited='role_limited_'.$tag; $newRole='role_new_'.$tag;
$roleSuper='role_super_'.$tag; $roleLimited='role_limited_r_'.$tag;

try {
    $ph=password_hash($pw,PASSWORD_ARGON2ID);
    foreach (['sys.role.read','sys.role.create','sys.role.update','sys.role.bind_permission','sys.role.bind_menu','sys.permission.read','sys.user.read'] as $code) {
        $stmt=$pdo->prepare('SELECT id FROM sys_permission WHERE code=?'); $stmt->execute([$code]);
        if ((int)($stmt->fetchColumn() ?: 0) === 0) {
            $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')->execute([$code,$code,'sys']);
        }
    }

    $superId=(int)$pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
    if ($superId === 0) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,1,1)')->execute([$roleSuper,'super']);
        $superId=(int)$pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$roleLimited,'limited']);
    $limitedRole=(int)$pdo->lastInsertId();

    foreach ([$admin=>$superId, $limited=>$limitedRole] as $u=>$rid) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$u,$ph,$u]);
        $uid=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$uid,$rid]);
    }

    $menuId=(int)$pdo->query('SELECT id FROM sys_menu ORDER BY id LIMIT 1')->fetchColumn();
    if ($menuId === 0) {
        $pdo->exec("INSERT INTO sys_menu (parent_id,type,name,path,component,sort,status,visible) VALUES (0,'directory','系统','/system','',1,1,1)");
        $menuId=(int)$pdo->lastInsertId();
    }

    $tokenAdmin=login($base,$admin,$pw); $tokenLimited=login($base,$limited,$pw);
    check('login admin', $tokenAdmin!=='');
    check('login limited', $tokenLimited!=='');

    $r=http('GET',$base.'/api/v1/system/roles');
    check('no token 401', $r['http']===401, 'http='.$r['http']);

    $r=http('GET',$base.'/api/v1/system/roles',['Authorization: Bearer '.$tokenLimited]);
    check('no permission 403', $r['http']===403, 'http='.$r['http']);

    $r=http('GET',$base.'/api/v1/system/roles',['Authorization: Bearer '.$tokenAdmin]);
    check('list roles 200', $r['http']===200 && ($r['json']['code']??'')==='OK', 'http='.$r['http']);

    $r=http('POST',$base.'/api/v1/system/roles',['Authorization: Bearer '.$tokenAdmin,'Content-Type: application/json'],['code'=>$newRole,'name'=>'冒烟角色']);
    $newId=(string)($r['json']['data']['id'] ?? '');
    check('create role 200', $r['http']===200 && $newId!=='', 'http='.$r['http']);

    $r=http('GET',$base.'/api/v1/system/roles/'.$newId,['Authorization: Bearer '.$tokenAdmin]);
    check('detail 200', $r['http']===200 && ($r['json']['data']['code']??'')===$newRole, 'http='.$r['http'].' msg='.($r['json']['message']??'').' data='.json_encode($r['json']['data']??null));

    $r=http('PUT',$base.'/api/v1/system/roles/'.$newId,['Authorization: Bearer '.$tokenAdmin,'Content-Type: application/json'],['name'=>'冒烟角色2','remark'=>'x']);
    check('update 200', $r['http']===200 && ($r['json']['data']['name']??'')==='冒烟角色2', 'http='.$r['http']);

    $r=http('PUT',$base.'/api/v1/system/roles/'.$newId.'/status',['Authorization: Bearer '.$tokenAdmin,'Content-Type: application/json'],['status'=>0]);
    check('status 200', $r['http']===200 && ($r['json']['data']['status']??null)===0, 'http='.$r['http'].' msg='.($r['json']['message']??''));

    $r=http('PUT',$base.'/api/v1/system/roles/'.$newId.'/permissions',['Authorization: Bearer '.$tokenAdmin,'Content-Type: application/json'],['permission_codes'=>['sys.user.read']]);
    check('bind permissions 200', $r['http']===200, 'http='.$r['http'].' msg='.($r['json']['message']??''));

    $r=http('PUT',$base.'/api/v1/system/roles/'.$newId.'/menus',['Authorization: Bearer '.$tokenAdmin,'Content-Type: application/json'],['menu_ids'=>[(string)$menuId]]);
    check('bind menus 200', $r['http']===200, 'http='.$r['http'].' msg='.($r['json']['message']??''));

    $r=http('PUT',$base.'/api/v1/system/roles/'.$newId.'/menus',['Authorization: Bearer '.$tokenAdmin,'Content-Type: application/json'],['menu_ids'=>['1abc']]);
    check('invalid menu id 422', $r['http']===422, 'http='.$r['http']);

    $r=http('GET',$base.'/api/v1/system/role-menu-options',['Authorization: Bearer '.$tokenAdmin]);
    $opts=$r['json']['data']['list'] ?? null;
    check('menu options 200', $r['http']===200 && is_array($opts) && (count($opts)===0 || isset($opts[0]['id'], $opts[0]['name'], $opts[0]['parent_id'])), 'http='.$r['http']);
    $r=http('GET',$base.'/api/v1/system/role-menu-options',['Authorization: Bearer '.$tokenLimited]);
    check('menu options 403', $r['http']===403, 'http='.$r['http']);

    $r=http('GET',$base.'/api/v1/system/permissions',['Authorization: Bearer '.$tokenAdmin]);
    check('permission catalog 200', $r['http']===200 && is_array($r['json']['data']['list'] ?? null), 'http='.$r['http']);
    $r=http('GET',$base.'/api/v1/system/role-permission-options',['Authorization: Bearer '.$tokenAdmin]);
    check('permission options 200', $r['http']===200 && is_array($r['json']['data']['list'] ?? null), 'http='.$r['http']);
    $r=http('GET',$base.'/api/v1/system/role-permission-options',['Authorization: Bearer '.$tokenLimited]);
    check('permission options 403', $r['http']===403, 'http='.$r['http']);
    $fieldOk = is_array($opts) && (count($opts)===0 || (isset($opts[0]['id'], $opts[0]['parent_id'], $opts[0]['type'], $opts[0]['name'], $opts[0]['path'], $opts[0]['component'], $opts[0]['sort'], $opts[0]['status'], $opts[0]['visible']) && array_key_exists('permission_code', $opts[0])));
    check('menu option full fields', $fieldOk);} finally {
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ('{$admin}','{$limited}'))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ('{$admin}','{$limited}'))");
    $pdo->exec("DELETE FROM sys_user WHERE username IN ('{$admin}','{$limited}')");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ('{$newRole}','{$roleLimited}'))");
    $pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ('{$newRole}','{$roleLimited}'))");
    $pdo->exec("DELETE FROM sys_role WHERE code IN ('{$newRole}','{$roleLimited}')");
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail===0?0:1);
