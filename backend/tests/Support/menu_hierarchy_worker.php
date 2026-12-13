<?php
declare(strict_types=1);

/**
 * 菜单层级并发 Worker：
 * php menu_hierarchy_worker.php <ready> <go> <create|move|delete> <arg1> <arg2> [name]
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$action = (string) ($argv[3] ?? '');
$arg1 = (string) ($argv[4] ?? '');
$arg2 = (string) ($argv[5] ?? '');
$name = (string) ($argv[6] ?? 'worker');

file_put_contents($ready, '1');
$deadline = microtime(true) + 5;
while (!is_file($go) && microtime(true) < $deadline) {
    usleep(5000);
}

try {
    $svc = app(app\system\Service\MenuService::class);
    if ($action === 'create') {
        $svc->create(1, 'menu-hier', '127.0.0.1', 'worker', [
            'type' => 'directory', 'name' => $name, 'path' => $arg2, 'parent_id' => $arg1, 'sort' => 1,
        ]);
    } elseif ($action === 'move') {
        $svc->update(1, 'menu-hier', '127.0.0.1', 'worker', $arg1, ['parent_id' => $arg2]);
    } else {
        $svc->delete(1, 'menu-hier', '127.0.0.1', 'worker', $arg1);
    }
    echo json_encode(['ok' => true]), PHP_EOL;
    exit(0);
} catch (app\support\ApiException $e) {
    echo json_encode(['ok' => false, 'status' => $e->getHttpStatus(), 'message' => $e->getMessage()]), PHP_EOL;
    exit(0);
}
