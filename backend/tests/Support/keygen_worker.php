<?php
declare(strict_types=1);

/** KeyStore 并发测试 Worker：php keygen_worker.php <dir> <registry> <kid> */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$dir = (string) ($argv[1] ?? '');
$registry = (string) ($argv[2] ?? '');
$kid = (string) ($argv[3] ?? '');

try {
    $result = (new \app\auth\Support\KeyStore())->generate($kid, $dir, $registry);
    echo 'ok:' . $result['kid'], PHP_EOL;
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
