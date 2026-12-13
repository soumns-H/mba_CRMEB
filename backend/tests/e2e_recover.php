<?php
declare(strict_types=1);

/** E2E 辅助：管理员撤销后释放 T04 持久熔断（仅 ms_test）。 */

$pdo = new PDO('mysql:host=127.0.0.1;dbname=ms_test;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'ms_test') {
    fwrite(STDERR, "ABORT: 数据库不是 ms_test\n");
    exit(2);
}

$pdo->exec("UPDATE auth_runtime_state SET tripped_at='" . gmdate('Y-m-d H:i:s', time() - 120) . "' WHERE id=1");
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/think') . ' auth:audit-recover 2>&1';
exec($cmd, $out, $code);

$state = (string) $pdo->query('SELECT state FROM auth_runtime_state WHERE id=1')->fetchColumn();
$pending = (int) $pdo->query('SELECT COUNT(*) FROM auth_pending_op')->fetchColumn();
if ($code !== 0 || $state !== 'healthy' || $pending !== 0) {
    fwrite(STDERR, "recover failed: code={$code} state={$state} pending={$pending}\n");
    exit(1);
}
echo "recovered\n";
