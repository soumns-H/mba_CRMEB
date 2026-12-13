<?php
declare(strict_types=1);

/**
 * S3-c 管理员 Session 列表 HTTP 冒烟（ms_test + Redis DB 15）。
 * 用法：php tests/http_admin_session_smoke.php [baseUrl]
 * 不输出密码、Token 或任何 hash。
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    echo ($ok ? '[PASS] ' : '[FAIL] '), $name, $extra !== '' ? " ({$extra})" : '', PHP_EOL;
    $ok ? $pass++ : $fail++;
}
function http(string $method, string $url, array $headers = [], ?array $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_0,
        CURLOPT_HTTPHEADER => array_merge($headers, ['Connection: close']),
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = json_decode($raw, true);
    return ['http' => $code, 'json' => is_array($json) ? $json : null, 'raw' => $raw];
}
function login(string $base, string $user, string $pass): string
{
    $r = http('POST', $base . '/api/v1/auth/login', ['Content-Type: application/json'], ['username' => $user, 'password' => $pass]);
    return (string) ($r['json']['data']['access_token'] ?? '');
}

$pw = 'Qa-S3C-Pass-2026!';
$tag = bin2hex(random_bytes(4));
$reader = 's3c_reader_' . $tag;
$admin = 's3c_admin_' . $tag;
$noPerm = 's3c_noperm_' . $tag;
$target = 's3c_target_' . $tag;
$roleReader = 's3c_role_reader_' . $tag;
$roleAdmin = 's3c_role_admin_' . $tag;
$roleNo = 's3c_role_no_' . $tag;
$think = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/think') . ' auth:audit-recover';

try {
    $ph = password_hash($pw, PASSWORD_ARGON2ID);
    $perm = [];
    foreach (['sys.session.read', 'sys.session.revoke'] as $code) {
        $id = (int) $pdo->query("SELECT id FROM sys_permission WHERE code='{$code}'")->fetchColumn();
        if ($id === 0) {
            $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')->execute([$code, $code, 'sys']);
            $id = (int) $pdo->lastInsertId();
        }
        $perm[$code] = $id;
    }

    foreach ([[$roleReader, ['sys.session.read']], [$roleAdmin, ['sys.session.read', 'sys.session.revoke']], [$roleNo, []]] as [$code, $codes]) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,0,1)')->execute([$code, $code]);
        $rid = (int) $pdo->lastInsertId();
        foreach ($codes as $c) {
            $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$rid, $perm[$c]]);
        }
        $roleIds[$code] = $rid;
    }

    foreach ([$reader, $admin, $noPerm, $target] as $name) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')->execute([$name, $ph, $name]);
        $uids[$name] = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$uids[$reader], $roleIds[$roleReader]]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$uids[$admin], $roleIds[$roleAdmin]]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$uids[$noPerm], $roleIds[$roleNo]]);

    $sid = \app\auth\Support\Random::ulid();
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO auth_session (id,user_id,current_token_hash,last_seen_at,absolute_expires_at,status,login_ip,user_agent,device_label,created_at,updated_at) VALUES (?,?,?,?,?,\'active\',\'127.0.0.1\',\'smoke-agent\',\'\',?,?)')
        ->execute([$sid, $uids[$target], hash('sha256', 'smoke-' . $sid), $now, gmdate('Y-m-d H:i:s', time() + 3600), $now, $now]);

    $tokenReader = login($base, $reader, $pw);
    $tokenAdmin = login($base, $admin, $pw);
    $tokenNo = login($base, $noPerm, $pw);
    check('1 只读管理员登录', $tokenReader !== '');
    check('2 撤销管理员登录', $tokenAdmin !== '');
    check('3 无权限用户登录', $tokenNo !== '');

    $r = http('GET', $base . '/api/v1/system/sessions');
    check('4 无 Token = 401', $r['http'] === 401, 'http=' . $r['http']);

    $r = http('GET', $base . '/api/v1/system/sessions?keyword=' . urlencode($target), ['Authorization: Bearer ' . $tokenReader]);
    $data = $r['json']['data'] ?? [];
    $item = $data['list'][0] ?? [];
    check('5 有 sys.session.read = 200', $r['http'] === 200, 'http=' . $r['http']);
    check('6 列表含目标 Session', ($item['id'] ?? '') === $sid && ($item['user_id'] ?? '') === (string) $uids[$target]);
    check('7 字段类型/时间', is_string($item['id'] ?? null) && is_string($item['user_id'] ?? null)
        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ($item['created_at'] ?? '')) === 1);
    check('8 不返回 hash/令牌字段', !str_contains($r['raw'], 'current_token_hash')
        && !str_contains($r['raw'], 'prev_token_hash') && !str_contains($r['raw'], 'rotated_at'));

    $r = http('GET', $base . '/api/v1/system/sessions', ['Authorization: Bearer ' . $tokenNo]);
    check('9 无 sys.session.read = 403', $r['http'] === 403, 'http=' . $r['http']);

    $r = http('GET', $base . '/api/v1/system/sessions?status=bogus', ['Authorization: Bearer ' . $tokenReader]);
    check('10 非法 status = 422', $r['http'] === 422, 'http=' . $r['http']);

    $r = http('DELETE', $base . "/api/v1/auth/users/{$uids[$target]}/sessions/{$sid}", ['Authorization: Bearer ' . $tokenReader]);
    check('11 只读用户撤销 = 403', $r['http'] === 403, 'http=' . $r['http']);

    $r = http('DELETE', $base . "/api/v1/auth/users/{$uids[$target]}/sessions/{$sid}", ['Authorization: Bearer ' . $tokenAdmin]);
    check('12 有 revoke 权限撤销 = 200', $r['http'] === 200, 'http=' . $r['http']);
    $row = $pdo->prepare('SELECT status,end_reason FROM auth_session WHERE id=?');
    $row->execute([$sid]);
    $row = $row->fetch(PDO::FETCH_ASSOC) ?: [];
    check('13 状态 revoked / admin_revoked', ($row['status'] ?? '') === 'revoked' && ($row['end_reason'] ?? '') === 'admin_revoked');

    // 释放撤销成功后的熔断，避免影响后续测试/浏览器
    $pdo->exec("UPDATE auth_runtime_state SET tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");
    exec($think . ' 2>&1');
} finally {
    $in = implode(',', array_map([$pdo, 'quote'], [$reader, $admin, $noPerm, $target]));
    $roleIn = implode(',', array_map([$pdo, 'quote'], [$roleReader, $roleAdmin, $roleNo]));
    $pdo->exec("DELETE FROM auth_pending_op WHERE session_id IN (SELECT id FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in})))");
    $pdo->exec("DELETE FROM auth_session WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM auth_audit_log WHERE actor_user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username IN ({$in}))");
    $pdo->exec("DELETE FROM sys_user WHERE username IN ({$in})");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role_menu WHERE role_id IN (SELECT id FROM sys_role WHERE code IN ({$roleIn}))");
    $pdo->exec("DELETE FROM sys_role WHERE code IN ({$roleIn})");
}

echo PHP_EOL, '结果：', $pass, ' 通过 / ', $fail, ' 失败', PHP_EOL;
exit($fail === 0 ? 0 : 1);
