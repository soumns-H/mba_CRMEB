<?php
declare(strict_types=1);

/**
 * 并发恢复 Worker 包装：
 * php recover_worker.php <readyFile> <goFile>
 * 1) 写 ready 文件；2) 等待 go 文件（≤5s）；3) 执行 auth:audit-recover；4) 以其退出码退出。
 */

$root = dirname(__DIR__, 2);
$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');

if ($ready === '' || $go === '') {
    fwrite(STDERR, "usage: recover_worker.php <ready> <go>\n");
    exit(2);
}

file_put_contents($ready, (string) getmypid());

$deadline = microtime(true) + 5.0;
while (!is_file($go) && microtime(true) < $deadline) {
    usleep(5000);
}
if (!is_file($go)) {
    fwrite(STDERR, "barrier timeout\n");
    exit(3);
}

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/think') . ' auth:audit-recover 2>&1';
passthru($cmd, $code);
exit((int) $code);
