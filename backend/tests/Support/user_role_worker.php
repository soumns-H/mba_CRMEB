<?php
declare(strict_types=1);

/**
 * 用户角色并发 Worker：
 * php user_role_worker.php <ready> <go> <actorId> <targetId> [roleIdsJson]
 * 等待 go 后调用 UserService::updateRoles(target, roleIds)，输出 JSON。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$actor = (int) ($argv[3] ?? 0);
$target = (string) ($argv[4] ?? '');
$roleIds = json_decode((string) ($argv[5] ?? '[]'), true);
$roleIds = is_array($roleIds) ? array_values($roleIds) : [];

file_put_contents($ready, '1');
$deadline = microtime(true) + 5;
while (!is_file($go) && microtime(true) < $deadline) {
    usleep(5000);
}

try {
    $before = think\facade\Db::name('sys_user_role')->where('user_id', $actor)->column('role_id');
    app(app\system\Service\UserService::class)->updateRoles($actor, 'um-conc-1', '127.0.0.1', 'worker', $target, $roleIds);
    echo json_encode(['ok' => true, 'before' => $before]), PHP_EOL;
    exit(0);
} catch (app\support\ApiException $e) {
    echo json_encode(['ok' => false, 'status' => $e->getHttpStatus(), 'message' => $e->getMessage(), 'before' => $before ?? null]), PHP_EOL;
    exit(0);
}
