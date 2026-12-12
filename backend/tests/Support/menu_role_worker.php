<?php
declare(strict_types=1);

/**
 * 菜单并发 Worker：
 * php menu_role_worker.php <ready> <go> <action:delete|bind> <menuId> <roleId>
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$action = (string) ($argv[3] ?? '');
$menuId = (string) ($argv[4] ?? '');
$roleId = (string) ($argv[5] ?? '');

file_put_contents($ready, '1');
$deadline = microtime(true) + 5;
while (!is_file($go) && microtime(true) < $deadline) {
    usleep(5000);
}

try {
    if ($action === 'delete') {
        app(app\system\Service\MenuService::class)->delete(1, 'menu-conc', '127.0.0.1', 'worker', $menuId);
    } else {
        app(app\system\Service\RoleService::class)->updateMenus(1, 'menu-conc', '127.0.0.1', 'worker', $roleId, [$menuId]);
    }
    echo json_encode(['ok' => true]), PHP_EOL;
    exit(0);
} catch (app\support\ApiException $e) {
    echo json_encode(['ok' => false, 'status' => $e->getHttpStatus(), 'message' => $e->getMessage()]), PHP_EOL;
    exit(0);
}
