<?php
declare(strict_types=1);

/**
 * 批次 2 · 最小 HTTP 冒烟（隔离环境：ms_test + Redis DB 15）
 *
 * 用法：php tests/http_smoke.php [baseUrl]
 * 输出：仅状态码、业务码、耗时、脱敏字段；不打印任何 Token / 密码。
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$root = dirname(__DIR__);
$dbName = 'ms_test';
$password = 'Qa-Test-Pass-2026!'; // 仅测试账号

// 环境隔离断言
$pdo = new PDO('mysql:host=127.0.0.1;dbname=' . $dbName . ';charset=utf8mb4', 'root', 'root', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "ABORT: 数据库不是 {$dbName}\n");
    exit(2);
}
$userCount = (int) $pdo->query("SELECT COUNT(*) FROM sys_user WHERE username='qa_user'")->fetchColumn();
if ($userCount !== 1) {
    fwrite(STDERR, "ABORT: qa_user 不存在\n");
    exit(2);
}

$jar = [];
$fails = 0;

function req(string $method, string $path, array $opts = []): array
{
    global $base, $jar;

    $ch = curl_init($base . $path);
    $headers = $opts['headers'] ?? [];
    $headers[] = 'Connection: close';
    if (!empty($opts['bearer'])) {
        $headers[] = 'Authorization: Bearer ' . $opts['bearer'];
    }
    if ($jar !== []) {
        $pairs = [];
        foreach ($jar as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }

    $headerText = '';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_0,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headerText): int {
            $headerText .= $line;
            return strlen($line);
        },
    ]);
    if (isset($opts['body'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['body'], JSON_UNESCAPED_UNICODE));
    }

    $t0 = microtime(true);
    $body = (string) curl_exec($ch);
    $elapsed = round((microtime(true) - $t0) * 1000);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if (preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;\r\n]*)/mi', $headerText, $m, PREG_SET_ORDER)) {
        foreach ($m as $set) {
            $jar[trim($set[1])] = trim($set[2]);
        }
    }

    $json = json_decode($body, true);
    return [
        'http'    => $code,
        'code'    => is_array($json) ? ($json['code'] ?? '?') : 'invalid-json',
        'data'    => is_array($json) ? ($json['data'] ?? null) : null,
        'ms'      => $elapsed,
        'setCookies' => preg_match_all('/^Set-Cookie:/mi', $headerText),
    ];
}

function check(string $name, bool $ok, array $r, string $expect = ''): void
{
    global $fails;
    if (!$ok) {
        $fails++;
    }
    printf(
        "  %s %-28s http=%d code=%-28s %dms%s\n",
        $ok ? '[PASS]' : '[FAIL]',
        $name,
        $r['http'],
        (string) $r['code'],
        $r['ms'],
        $expect !== '' ? ' expect=' . $expect : ''
    );
}

// 1) 登录
$login = req('POST', '/api/v1/auth/login', [
    'headers' => ['Content-Type: application/json'],
    'body'    => ['username' => 'qa_user', 'password' => $password],
]);
check('login', $login['http'] === 200 && $login['code'] === 'OK', $login);
$token = is_array($login['data']) ? ($login['data']['access_token'] ?? '') : '';
$hasRt = isset($jar['ms_rt']);
$hasCsrf = isset($jar['ms_csrf']);
check('login cookies', is_string($token) && strlen($token) > 100 && $hasRt && $hasCsrf, $login, 'token+cookies');
check('access token format', str_starts_with($token, 'eyJ') && substr_count($token, '.') === 2, $login);

// 2) 会话列表
$sessions = req('GET', '/api/v1/auth/sessions', ['bearer' => $token]);
$list = is_array($sessions['data']) ? ($sessions['data']['list'] ?? []) : [];
check('GET /sessions', $sessions['http'] === 200 && $sessions['code'] === 'OK' && count($list) >= 1, $sessions);
$currentId = (string) ($list[0]['id'] ?? '');

// 2b) /auth/me
$me = req('GET', '/api/v1/auth/me', ['bearer' => $token]);
$meData = is_array($me['data']) ? $me['data'] : [];
check(
    'GET /auth/me',
    $me['http'] === 200 && $me['code'] === 'OK'
        && is_string($meData['user']['id'] ?? null)
        && is_array($meData['permissions'] ?? null)
        && is_array($meData['menus'] ?? null),
    $me
);
$meNoToken = req('GET', '/api/v1/auth/me');
check('GET /auth/me (no token)', $meNoToken['http'] === 401, $meNoToken, '401');

// 3) 登出
$logout = req('POST', '/api/v1/auth/logout', ['bearer' => $token]);
$cleared = ($jar['ms_rt'] ?? '') === '' || !isset($jar['ms_rt']);
check('POST /logout', $logout['http'] === 200 && $logout['code'] === 'OK', $logout, 'cookies cleared=' . ($cleared ? 'yes' : 'n/a'));
check('cookie clear headers', $logout['setCookies'] >= 1, $logout);

// 4) 登出后旧 token 失效
$after = req('GET', '/api/v1/auth/sessions', ['bearer' => $token]);
check('sessions after logout', $after['http'] === 401, $after, '401');

// 5) 强制改密门禁（直接改测试库标记）
$pdo->exec("UPDATE sys_user SET must_change_password=1 WHERE username='qa_user'");
$jar = [];
$login2 = req('POST', '/api/v1/auth/login', [
    'headers' => ['Content-Type: application/json'],
    'body'    => ['username' => 'qa_user', 'password' => $password],
]);
$token2 = is_array($login2['data']) ? ($login2['data']['access_token'] ?? '') : '';
$flag = is_array($login2['data']) && ($login2['data']['user']['must_change_password'] ?? false) === true;
check('login (must change)', $login2['http'] === 200 && $flag, $login2, 'must_change_password=true');

$gated = req('GET', '/api/v1/auth/sessions', ['bearer' => $token2]);
check('gate blocks /sessions', $gated['http'] === 403 && $gated['code'] === 'AUTH_PASSWORD_CHANGE_REQUIRED', $gated, '403');

$meGated = req('GET', '/api/v1/auth/me', ['bearer' => $token2]);
check('gate allows /auth/me', $meGated['http'] === 200 && $meGated['code'] === 'OK', $meGated, '200');

$allowed = req('POST', '/api/v1/auth/logout', ['bearer' => $token2]);
check('gate allows /logout', $allowed['http'] === 200, $allowed, '200');

$pdo->exec("UPDATE sys_user SET must_change_password=0 WHERE username='qa_user'");

// 汇总
printf("\n结果：%s（失败 %d）\n", $fails === 0 ? 'ALL PASS' : 'FAILED', $fails);
exit($fails === 0 ? 0 : 1);
