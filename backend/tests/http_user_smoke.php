<?php
declare(strict_types=1);

/** T06-2-BE-5 用户管理 HTTP 冒烟（ms_test）。 */

require dirname(__DIR__) . '/vendor/autoload.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$origin = 'http://127.0.0.1:5173';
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
    return ['http' => $code, 'json' => is_array($j) ? $j : null, 'raw' => $raw];
}
function login(string $base, string $u, string $p): array {
    return http('POST', $base . '/api/v1/auth/login', ['Content-Type: application/json'], ['username' => $u, 'password' => $p]);
}
function token(array $r): string { return (string) ($r['json']['data']['access_token'] ?? ''); }

$pw = 'Init-26!';
$tag = bin2hex(random_bytes(4));
$users = ['uss_super_' . $tag, 'uss_create_' . $tag, 'uss_reset_' . $tag, 'uss_ops_' . $tag, 'uss_none_' . $tag];
$targetName = 'uss_target_' . $tag;
$roles = ['uss_role_create_' . $tag, 'uss_role_reset_' . $tag, 'uss_role_ops_' . $tag, 'uss_role_none_' . $tag];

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

    $superRole = (int) $pdo->query('SELECT id FROM sys_role WHERE is_super=1 LIMIT 1')->fetchColumn();
    foreach (['sys.user.read', 'sys.user.create', 'sys.user.update', 'sys.user.disable', 'sys.user.assign_role', 'sys.user.reset_password'] as $code) {
        $perm($code);
    }
    if ($superRole === 0) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,1,1)')->execute(['uss_super_role_' . $tag, 'super']);
        $superRole = (int) $pdo->lastInsertId();
    }

    $roleDefs = [
        'uss_role_create_' . $tag => ['sys.user.create'],
        'uss_role_reset_' . $tag  => ['sys.user.reset_password'],
        'uss_role_ops_' . $tag    => ['sys.user.read', 'sys.user.update', 'sys.user.disable'],
        'uss_role_none_' . $tag   => [],
    ];
    $roleIds = [];
    foreach ($roleDefs as $code => $codes) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$code, $code]);
        $rid = (int) $pdo->lastInsertId();
        $roleIds[$code] = $rid;
        foreach ($codes as $c) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid, $perm($c)]);
        }
    }

    $ids = [];
    foreach ($users as $u) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$u, $ph, $u]);
        $ids[$u] = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[0]], $superRole]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[1]], $roleIds[$roles[0]]]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[2]], $roleIds[$roles[1]]]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[3]], $roleIds[$roles[2]]]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[4]], $roleIds[$roles[3]]]);

    $tokens = [];
    foreach ($users as $u) { $tokens[$u] = token(login($base, $u, $pw)); }
    check('login 5 fixtures', count(array_filter($tokens)) === 5);

    $auth = fn (string $u): array => ['Authorization: Bearer ' . $tokens[$u]];

    // 1/2/3 认证与权限
    check('no token list 401', http('GET', $base . '/api/v1/system/users')['http'] === 401);
    check('no permission list 403', http('GET', $base . '/api/v1/system/users', $auth($users[4]))['http'] === 403);
    $r = http('GET', $base . '/api/v1/system/users', $auth($users[0]));
    check('super list 200', $r['http'] === 200 && ($r['json']['code'] ?? '') === 'OK');

    // 4 创建：仅 create 权限，带 role_ids 也不得绑定
    $r = http('POST', $base . '/api/v1/system/users', array_merge($auth($users[1]), ['Content-Type: application/json']), [
        'username' => $targetName, 'nickname' => '冒烟用户', 'password' => $pw,
        'role_ids' => [(string) $roleIds[$roles[2]]],
    ]);
    $targetId = (string) ($r['json']['data']['id'] ?? '');
    check('create-only create 200', $r['http'] === 200 && $targetId !== '', 'http=' . $r['http']);
    check('create ignores role_ids', ($r['json']['data']['role_ids'] ?? null) === []);

    // 5 create-only 不能分配角色
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId . '/roles', array_merge($auth($users[1]), ['Content-Type: application/json']), ['role_ids' => [(string) $roleIds[$roles[2]]]]);
    check('create-only assign roles 403', $r['http'] === 403, 'http=' . $r['http']);

    // 6/7 冲突与参数
    $r = http('POST', $base . '/api/v1/system/users', array_merge($auth($users[1]), ['Content-Type: application/json']), ['username' => $targetName, 'password' => $pw]);
    check('duplicate username 409', $r['http'] === 409, 'http=' . $r['http']);
    $r = http('POST', $base . '/api/v1/system/users', array_merge($auth($users[1]), ['Content-Type: application/json']), ['username' => 'uss_short_' . $tag, 'password' => 'Abc12']);
    check('short password 422', $r['http'] === 422, 'http=' . $r['http']);
    $r = http('POST', $base . '/api/v1/system/users', array_merge($auth($users[1]), ['Content-Type: application/json']), ['username' => 'ab', 'password' => $pw]);
    check('invalid username 422', $r['http'] === 422, 'http=' . $r['http']);

    // 8 编辑昵称
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId, array_merge($auth($users[3]), ['Content-Type: application/json']), ['nickname' => '冒烟改名']);
    check('ops update nickname 200', $r['http'] === 200 && ($r['json']['data']['nickname'] ?? '') === '冒烟改名', 'http=' . $r['http']);

    // 9 超管分配角色
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId . '/roles', array_merge($auth($users[0]), ['Content-Type: application/json']), ['role_ids' => [(string) $roleIds[$roles[2]]]]);
    check('super assign role 200', $r['http'] === 200 && ($r['json']['data']['role_ids'] ?? []) === [(string) $roleIds[$roles[2]]], 'http=' . $r['http']);

    // 10 禁用 + Session 撤销 + 审计
    $sid = app\auth\Support\Random::ulid();
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO auth_session (id,user_id,current_token_hash,last_seen_at,absolute_expires_at,status,login_ip,user_agent,device_label,created_at,updated_at) VALUES (?,?,?,?,?,\'active\',\'127.0.0.1\',\'smoke\',\'\',?,?)')
        ->execute([$sid, (int) $targetId, hash('sha256', 'smoke-' . $sid), $now, gmdate('Y-m-d H:i:s', time() + 3600), $now, $now]);
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId . '/status', array_merge($auth($users[3]), ['Content-Type: application/json']), ['status' => 0]);
    $srow = $pdo->query("SELECT status,end_reason FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
    $disabledAudit = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='user_disabled' AND target_id='{$targetId}'")->fetchColumn();
    $sessionAudit = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='session_revoked' AND target_id='{$sid}'")->fetchColumn();
    check('disable + session revoked(user_disabled)', $r['http'] === 200 && $srow['status'] === 'revoked' && $srow['end_reason'] === 'user_disabled', 'http=' . $r['http']);
    check('only one user_disabled audit', $disabledAudit === 1 && $sessionAudit === 0, "disabled={$disabledAudit} session={$sessionAudit}");

    // 11 禁用后登录失败
    check('disabled login 401', login($base, $targetName, $pw)['http'] === 401);

    // 12 启用：不恢复旧会话
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId . '/status', array_merge($auth($users[3]), ['Content-Type: application/json']), ['status' => 1]);
    $srow = $pdo->query("SELECT status FROM auth_session WHERE id='{$sid}'")->fetch(PDO::FETCH_ASSOC);
    check('enable 200 + session stays revoked', $r['http'] === 200 && $srow['status'] === 'revoked', 'http=' . $r['http']);

    // 13 重置密码（独立权限）
    $tokens[$targetName] = token(login($base, $targetName, $pw));
    $oldSession = app\auth\Support\Random::ulid();
    $pdo->prepare('INSERT INTO auth_session (id,user_id,current_token_hash,last_seen_at,absolute_expires_at,status,login_ip,user_agent,device_label,created_at,updated_at) VALUES (?,?,?,?,?,\'active\',\'127.0.0.1\',\'smoke\',\'\',?,?)')
        ->execute([$oldSession, (int) $targetId, hash('sha256', 'smoke2-' . $oldSession), $now, gmdate('Y-m-d H:i:s', time() + 3600), $now, $now]);
    $r = http('POST', $base . '/api/v1/system/users/' . $targetId . '/reset-password', array_merge($auth($users[2]), ['Content-Type: application/json']), ['new_password' => 'New-26!']);
    $urow = $pdo->query("SELECT must_change_password FROM sys_user WHERE id={$targetId}")->fetch(PDO::FETCH_ASSOC);
    $srow = $pdo->query("SELECT status,end_reason FROM auth_session WHERE id='{$oldSession}'")->fetch(PDO::FETCH_ASSOC);
    $resetAudit = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='password_reset_by_admin' AND target_id='{$targetId}'")->fetchColumn();
    check('reset password 200', $r['http'] === 200, 'http=' . $r['http']);
    check('reset forces change + revokes session', (int) $urow['must_change_password'] === 1 && $srow['end_reason'] === 'password_changed');
    check('single password_reset_by_admin audit', $resetAudit === 1, "audit={$resetAudit}");
    check('reset-only cannot assign roles', http('PUT', $base . '/api/v1/system/users/' . $targetId . '/roles', array_merge($auth($users[2]), ['Content-Type: application/json']), ['role_ids' => []])['http'] === 403);

    // 14 启用超管绑定账号：普通 ops 403，超管成功后启用
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([(int) $targetId, $superRole]);
    http('PUT', $base . '/api/v1/system/users/' . $targetId . '/status', array_merge($auth($users[0]), ['Content-Type: application/json']), ['status' => 0]);
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId . '/status', array_merge($auth($users[3]), ['Content-Type: application/json']), ['status' => 1]);
    check('non-super cannot enable super-bound user', $r['http'] === 403, 'http=' . $r['http']);
    $r = http('PUT', $base . '/api/v1/system/users/' . $targetId . '/status', array_merge($auth($users[0]), ['Content-Type: application/json']), ['status' => 1]);
    check('super enables super-bound user', $r['http'] === 200, 'http=' . $r['http']);
} finally {
    $in = implode(',', array_map([$pdo, 'quote'], array_merge($users, [$targetName])));
    $roleIn = implode(',', array_map([$pdo, 'quote'], $roles));
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM sys_user WHERE username IN ({$in})");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role WHERE code IN ({$roleIn})");
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
