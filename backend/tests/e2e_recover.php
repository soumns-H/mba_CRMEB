<?php
declare(strict_types=1);

/** E2E 辅助：管理员撤销后释放 T04 持久熔断（仅 ms_test）。 */

require_once __DIR__ . '/Support/TestDatabase.php';
$pdo = TestDatabase::connect();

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
