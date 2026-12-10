<?php
declare(strict_types=1);

/**
 * R2-E Worker：独立进程执行 Refresh。
 * 参数：{"token":"...","barrier":"/path/file","worker_id":"a"}
 * 输出：单行 JSON（仅哈希指纹，不含 Token）。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$app = new think\App($root);
$app->initialize();

$payload = json_decode((string) ($argv[1] ?? '{}'), true) ?: [];
$token = (string) ($payload['token'] ?? '');
$barrier = (string) ($payload['barrier'] ?? '');
$workerId = (string) ($payload['worker_id'] ?? 'w');

$env = [];
foreach (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim(trim($v), "\"'");
    }
}
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env['DB_HOST'], $env['DB_PORT'], 'ms_test'),
    $env['DB_USER'],
    $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$finish = function (array $data) use ($pdo): void {
    echo json_encode($data, JSON_UNESCAPED_UNICODE), PHP_EOL;
};

$hash = hash('sha256', $token);
$stmt = $pdo->prepare('SELECT id, current_token_hash, prev_token_hash FROM auth_session WHERE current_token_hash = ? OR prev_token_hash = ? LIMIT 1');
$stmt->execute([$hash, $hash]);
$pre = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

// 栅栏同步：等待 go 文件出现
if ($barrier !== '') {
    $deadline = microtime(true) + 3.0;
    while (!is_file($barrier) && microtime(true) < $deadline) {
        usleep(5000);
    }
}

try {
    $result = app(\app\auth\Service\RefreshService::class)->refresh(
        $token,
        '127.0.0.1',
        'worker-' . $workerId,
        'r2e-' . $workerId
    );

    $sid = (string) ($pre['id'] ?? '');
    $after = $pdo->prepare('SELECT current_token_hash, grace_used, rotated_at FROM auth_session WHERE id = ?');
    $after->execute([$sid]);
    $row = $after->fetch(PDO::FETCH_ASSOC) ?: [];

    // 用本 Worker 的 request_id 精确归属审计，避免读到其他 Worker 的记录
    $rid = (string) ($payload['request_id'] ?? ('r2e-' . $workerId));
    $audit = $pdo->prepare('SELECT event_type FROM auth_audit_log WHERE request_id = ? LIMIT 1');
    $audit->execute([$rid]);
    $event = (string) ($audit->fetchColumn() ?: '');
    $branch = match ($event) {
        'refresh_grace'   => 'S2',
        'refresh_success' => 'S1',
        default           => 'UNKNOWN',
    };

    $finish([
        'ok'                    => true,
        'code'                  => 200,
        'worker_id'             => $workerId,
        'pid'                   => getmypid(),
        'branch'                => $event === 'refresh_grace' ? 'S2' : 'S1',
        'issued_refresh_hash8'  => substr(hash('sha256', (string) $result['refresh']), 0, 8),
        'issued_refresh_sha256' => hash('sha256', (string) $result['refresh']),
        'session_current_hash8' => substr((string) ($row['current_token_hash'] ?? ''), 0, 8),
        'grace_used'            => (int) ($row['grace_used'] ?? 0),
        'rotated_at'            => $row['rotated_at'] ?? null,
    ]);
} catch (\app\support\ApiException $e) {
    $finish([
        'ok'        => false,
        'code'      => $e->getHttpStatus(),
        'error'     => $e->getErrorCode(),
        'worker_id' => $workerId,
        'pid'       => getmypid(),
    ]);
} catch (\Throwable $e) {
    $finish(['ok' => false, 'code' => 500, 'error' => 'INTERNAL', 'worker_id' => $workerId, 'pid' => getmypid()]);
}
