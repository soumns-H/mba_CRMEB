<?php
declare(strict_types=1);

/**
 * B3-3-H 审计查询 HTTP 冒烟（ms_test + Redis DB 15）。
 * 用法：php tests/http_audit_smoke.php [baseUrl]
 * 只输出状态码/业务码/断言结果，不输出 Token 或密码。
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$password = 'Qa-Audit-Pass-2026!';

$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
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
    $h = array_merge($headers, ['Connection: close']);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_0,
        CURLOPT_HTTPHEADER     => $h,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $j = json_decode($raw, true);
    return ['http' => $code, 'json' => is_array($j) ? $j : null, 'raw' => $raw, 'err' => $err];
}

function login(string $base, string $user, string $pass): array
{
    return http('POST', $base . '/api/v1/auth/login', ['Content-Type: application/json'], ['username' => $user, 'password' => $pass]);
}

// ---------- fixtures ----------
$tag = bin2hex(random_bytes(4));
$users = ['audit_ok_' . $tag, 'audit_no_' . $tag, 'audit_super_' . $tag];
$roleOk = 'audit_role_ok_' . $tag;
$roleNo = 'audit_role_no_' . $tag;
$roleSuper = 'audit_role_super_' . $tag;
$permCode = 'sys.audit.read';

try {
    $ph = password_hash($password, PASSWORD_ARGON2ID);

    // 权限确保存在
    $permId = (int) $pdo->query("SELECT id FROM sys_permission WHERE code='{$permCode}'")->fetchColumn();
    if ($permId === 0) {
        $pdo->prepare('INSERT INTO sys_permission (code,name,module,is_deprecated) VALUES (?,?,?,0)')
            ->execute([$permCode, '查看审计日志', 'sys']);
        $permId = (int) $pdo->lastInsertId();
    }

    foreach ([[$roleOk, 0], [$roleNo, 0], [$roleSuper, 1]] as [$code, $isSuper]) {
        $pdo->prepare('INSERT INTO sys_role (code,name,is_super,status) VALUES (?,?,?,1)')->execute([$code, $code, $isSuper]);
    }
    $ridOk = (int) $pdo->query("SELECT id FROM sys_role WHERE code='{$roleOk}'")->fetchColumn();
    $ridNo = (int) $pdo->query("SELECT id FROM sys_role WHERE code='{$roleNo}'")->fetchColumn();
    $ridSuper = (int) $pdo->query("SELECT id FROM sys_role WHERE code='{$roleSuper}'")->fetchColumn();

    $pdo->prepare('INSERT INTO sys_role_permission (role_id,permission_id) VALUES (?,?)')->execute([$ridOk, $permId]);

    $ids = [];
    foreach ($users as $u) {
        $pdo->prepare('INSERT INTO sys_user (username,password_hash,nickname,status,must_change_password) VALUES (?,?,?,1,0)')
            ->execute([$u, $ph, $u]);
        $ids[$u] = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[0]], $ridOk]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[1]], $ridNo]);
    $pdo->prepare('INSERT INTO sys_user_role (user_id,role_id) VALUES (?,?)')->execute([$ids[$users[2]], $ridSuper]);

    // ---------- HTTP ----------
    $r = login($base, $users[0], $password);
    check('login (has permission)', $r['http'] === 200, 'http=' . $r['http']);
    $tokenOk = (string) ($r['json']['data']['access_token'] ?? '');

    $r = login($base, $users[1], $password);
    $tokenNo = (string) ($r['json']['data']['access_token'] ?? '');
    check('login (no permission)', $r['http'] === 200);

    $r = login($base, $users[2], $password);
    $tokenSuper = (string) ($r['json']['data']['access_token'] ?? '');
    check('login (super)', $r['http'] === 200);

    // 1. 有权限 200
    $r = http('GET', $base . '/api/v1/system/audit?page_size=10', ['Authorization: Bearer ' . $tokenOk]);
    check('audit with permission', $r['http'] === 200 && ($r['json']['code'] ?? '') === 'OK', 'http=' . $r['http']);

    // 2. 无权限 403 + permission_denied
    $r = http('GET', $base . '/api/v1/system/audit', ['Authorization: Bearer ' . $tokenNo]);
    $denied = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='permission_denied'")->fetchColumn();
    check('audit without permission', $r['http'] === 403 && $denied > 0, 'http=' . $r['http'] . ' denied=' . $denied);

    // 3. 超管 200 + super_access
    $r = http('GET', $base . '/api/v1/system/audit', ['Authorization: Bearer ' . $tokenSuper]);
    $super = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='super_access'")->fetchColumn();
    check('audit as super', $r['http'] === 200 && $super > 0, 'http=' . $r['http'] . ' super=' . $super);

    // 4. 无 Token 401
    $r = http('GET', $base . '/api/v1/system/audit');
    check('audit no token', $r['http'] === 401, 'http=' . $r['http']);

    // 5. 非法参数 422
    foreach (['from=2026-02-30T10:00:00Z', 'from=tomorrow', 'page=0', 'page_size=101'] as $q) {
        $r = http('GET', $base . '/api/v1/system/audit?' . $q, ['Authorization: Bearer ' . $tokenOk]);
        check('audit invalid ' . $q, $r['http'] === 422, 'http=' . $r['http']);
    }

    // 6. 跨度 > 90 天 422
    $r = http('GET', $base . '/api/v1/system/audit?from=2025-01-01T00:00:00Z&to=2026-01-01T00:00:00Z', ['Authorization: Bearer ' . $tokenOk]);
    check('audit span > 90d', $r['http'] === 422, 'http=' . $r['http']);

    // 7. page_size=100 正常
    $r = http('GET', $base . '/api/v1/system/audit?page_size=100', ['Authorization: Bearer ' . $tokenOk]);
    check('audit page_size=100', $r['http'] === 200 && (int) ($r['json']['data']['page_size'] ?? 0) === 100, 'http=' . $r['http']);

    // 8. audit_read 产生
    $ar = (int) $pdo->query("SELECT COUNT(*) FROM auth_audit_log WHERE event_type='audit_read'")->fetchColumn();
    check('audit_read written', $ar > 0, 'audit_read=' . $ar);

    // 9. 字段/类型
    $d = $r['json']['data'] ?? [];
    $first = $d['list'][0] ?? null;
    if (is_array($first)) {
        check('field types', is_string($first['id'] ?? null)
            && ($first['actor_user_id'] === null || is_string($first['actor_user_id']))
            && (is_array($first['meta']) || is_object($first['meta']) || $first['meta'] === null)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ($first['created_at'] ?? '')) === 1
            && !array_key_exists('operation_id', $first), 'list=' . count($d['list'] ?? []));
    } else {
        check('field types', false, '列表为空');
    }

    // 10. audit_read 写入失败不改变响应
    $pdo->exec("CREATE TRIGGER trg_audit_read_http BEFORE INSERT ON auth_audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'");
    try {
        $r = http('GET', $base . '/api/v1/system/audit?page_size=5', ['Authorization: Bearer ' . $tokenOk]);
        check('audit_read failure tolerated', $r['http'] === 200 && ($r['json']['code'] ?? '') === 'OK', 'http=' . $r['http']);
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS trg_audit_read_http');
    }
} finally {
    // 清理本脚本数据
    $pdo->exec("DELETE FROM sys_user_role WHERE user_id IN (SELECT id FROM sys_user WHERE username LIKE 'audit\\_%_{$tag}')");
    $pdo->exec("DELETE FROM sys_user WHERE username LIKE 'audit\\_%_{$tag}'");
    $pdo->exec("DELETE FROM sys_role_permission WHERE role_id IN (SELECT id FROM sys_role WHERE code LIKE 'audit\\_role\\_%_{$tag}')");
    $pdo->exec("DELETE FROM sys_role WHERE code LIKE 'audit\\_role\\_%_{$tag}'");
    $pdo->exec('DROP TRIGGER IF EXISTS trg_audit_read_http');
}

echo "\n结果：{$pass} 通过 / {$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
