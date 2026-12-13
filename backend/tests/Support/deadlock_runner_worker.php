<?php
declare(strict_types=1);

/**
 * 让 SeederBatchRunner 成为死锁受害者的 Worker：
 * php deadlock_runner_worker.php <ready> <go> <ownerId> <csvLockIds>
 * 先锁 csv 行（较重），等待 go 后请求 owner；Runner 锁 owner 后请求 csv 第一行形成死锁。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/database/seed_support.php';

$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$owner = (int) ($argv[3] ?? 0);
$lockIds = array_values(array_filter(array_map('intval', explode(',', (string) ($argv[4] ?? '')))));

$conn = think\facade\Db::connect('mysql');
$conn->startTrans();
try {
    foreach ($lockIds as $id) {
        $conn->name('sys_permission')->where('id', $id)->lock(true)->find();
        $conn->name('sys_permission')->where('id', $id)->update(['name' => 'deadlock-worker-' . $id]);
    }
    file_put_contents($ready, '1');
    $deadline = microtime(true) + 5;
    while (!is_file($go) && microtime(true) < $deadline) {
        usleep(5000);
    }
    $conn->name('sys_permission')->where('id', $owner)->lock(true)->find();
    $conn->commit();
    echo json_encode(['ok' => true]), PHP_EOL;
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }
    echo json_encode(['ok' => false, 'code' => seederMysqlErrorCode($e)]), PHP_EOL;
}
