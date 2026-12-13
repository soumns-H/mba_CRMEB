<?php
declare(strict_types=1);

/**
 * php deadlock_worker.php <ready> <go> <ownRowId> <otherRowId>
 * 用 ThinkORM 事务制造真实死锁并输出识别到的错误码。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/database/seed_support.php';

$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$own = (int) ($argv[3] ?? 0);
$other = (int) ($argv[4] ?? 0);

$conn = think\facade\Db::connect('mysql');
$conn->startTrans();
try {
    $conn->name('sys_permission')->where('id', $own)->lock(true)->find();
    file_put_contents($ready, '1');
    $deadline = microtime(true) + 5;
    while (!is_file($go) && microtime(true) < $deadline) {
        usleep(5000);
    }
    $conn->name('sys_permission')->where('id', $other)->lock(true)->find();
    $conn->commit();
    echo json_encode(['ok' => true]), PHP_EOL;
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }
    echo json_encode(['ok' => false, 'code' => seederMysqlErrorCode($e), 'message' => $e->getMessage()]), PHP_EOL;
}
