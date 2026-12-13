<?php
declare(strict_types=1);

/**
 * S2-a-FIX 锁内时间 Worker：
 * php session_locktime_worker.php <ready> <go> <refresh|login> <clockFile> <arg1> <arg2>
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root);
$app->initialize();

$ready = (string) ($argv[1] ?? '');
$go = (string) ($argv[2] ?? '');
$action = (string) ($argv[3] ?? '');
$clockFile = (string) ($argv[4] ?? '');
$arg1 = (string) ($argv[5] ?? '');
$arg2 = (string) ($argv[6] ?? '');

$clock = new class($clockFile) extends app\auth\Support\Clock {
    public function __construct(private string $file)
    {
    }

    public function now(): int
    {
        $v = (int) @file_get_contents($this->file);
        return $v > 0 ? $v : time();
    }
};

file_put_contents($ready, '1');
$deadline = microtime(true) + 5;
while (!is_file($go) && microtime(true) < $deadline) {
    usleep(5000);
}

try {
    app()->instance(app\auth\Support\AuditContext::class, new app\auth\Support\AuditContext('req-locktime', '127.0.0.1', 'worker'));
    if ($action === 'refresh') {
        $svc = new app\auth\Service\RefreshService(
            app(app\auth\Repository\SessionRepository::class),
            app(app\auth\Repository\UserRepository::class),
            app(app\auth\Support\JwtIssuer::class),
            app(app\auth\Service\Breaker::class),
            app(app\auth\Repository\PendingOpRepository::class),
            app(app\auth\Service\AuditWriter::class),
            $clock
        );
        $result = $svc->refresh($arg1, '127.0.0.1', 'worker', 'req-locktime-refresh');
        echo json_encode(['ok' => true, 'refresh' => isset($result['refresh'])]), PHP_EOL;
    } else {
        $svc = new app\auth\Service\LoginService(
            app(app\auth\Repository\UserRepository::class),
            app(app\auth\Repository\SessionRepository::class),
            app(app\auth\Support\JwtIssuer::class),
            app(app\auth\Support\RateLimiter::class),
            app(app\auth\Service\AuditWriter::class),
            $clock,
            app(app\auth\Support\CookieJar::class),
            app(app\auth\Support\Csrf::class)
        );
        $result = $svc->login($arg1, $arg2, '127.0.0.1', 'worker', 'req-locktime-login');
        echo json_encode(['ok' => true, 'sid' => $result['tokens']['access_token'] !== '']), PHP_EOL;
    }
    exit(0);
} catch (app\support\ApiException $e) {
    echo json_encode(['ok' => false, 'status' => $e->getHttpStatus(), 'message' => $e->getMessage()]), PHP_EOL;
    exit(0);
}
