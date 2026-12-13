<?php
declare(strict_types=1);

/**
 * 普通请求 Session 锁内复核 Worker：
 * php session_validate_worker.php <ready> <go> <sid> <userId>
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$sid = (string) ($argv[3] ?? '');
$userId = (int) ($argv[4] ?? 0);

file_put_contents($ready, '1');
$deadline = microtime(true) + 5;
while (!is_file($go) && microtime(true) < $deadline) {
    usleep(5000);
}

try {
    app()->instance(app\auth\Support\AuditContext::class, new app\auth\Support\AuditContext('req-worker', '127.0.0.1', 'worker'));
    $ctx = app(app\auth\Service\SessionService::class)->validate($sid, $userId);
    echo json_encode(['ok' => true, 'sid' => $ctx->sid]), PHP_EOL;
    exit(0);
} catch (app\support\ApiException $e) {
    echo json_encode(['ok' => false, 'status' => $e->getHttpStatus(), 'message' => $e->getMessage()]), PHP_EOL;
    exit(0);
}
