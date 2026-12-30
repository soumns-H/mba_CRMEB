<?php
declare(strict_types=1);

use app\auth\Middleware\AccessGuard;
use app\auth\Support\RouteAccess;
use app\support\ApiRoutes;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Container;
use think\Http;

#[CoversNothing]
final class ApiRoutesTest extends TestCase
{
    public function testRegisteredRoutesAreUniqueGuardedAndBackedByTheCatalog(): void
    {
        $root = dirname(__DIR__, 2);
        $permissions = (require $root . '/config/permissions.php')['codes'];
        $declared = [];
        foreach (ApiRoutes::GROUPS as $prefix => $routes) {
            foreach ($routes as [$method, $path, $action, $policy]) {
                $key = $method . ' ' . $prefix . '/' . $path;
                $this->assertArrayNotHasKey($key, $declared);
                $declared[$key] = [$action, $policy];
            }
        }

        // 仅使用框架实际路由加载器，不初始化服务、连接数据库或运行控制器。
        $previous = Container::getInstance();
        try {
            $app = new App($root);
            $app->config->set(require $root . '/config/route.php', 'route');
            $app->route->clear(); // 排除本地已有的 URL 生成缓存
            $http = new class ($app) extends Http {
                public function loadRoutes(): void
                {
                    parent::loadRoutes();
                }
            };
            // 多应用入口已经消费 /api，框架在 admin 下注册 v1/...。
            $http->setRoutePath($root . '/app/admin/route/');
            $http->loadRoutes();
            $registered = $app->route->getRuleList();
            // getRuleList() 会按路径和动作去重，只有路由名称表能反映重复加载。
            $names = array_merge(...array_values($app->route->getName()));
            $this->assertCount(count($declared), array_filter(
                $names,
                static fn ($item) => str_starts_with($item['rule'], 'v1/')
            ));
        } finally {
            Container::setInstance($previous);
        }

        foreach ($registered as $route) {
            if (!str_starts_with($route['rule'], 'v1/')) {
                continue;
            }
            $method = strtoupper($route['method']);
            $template = 'api/' . preg_replace('/<(\w+)>/', ':$1', $route['rule']);
            $key = $method . ' ' . $template;
            $this->assertArrayHasKey($key, $declared);
            [$action, $policy] = $declared[$key];
            unset($declared[$key]);

            $this->assertSame($action, $route['route'], $key);
            [$controller, $handler] = explode('@', $action);
            $this->assertTrue((new ReflectionMethod($controller, $handler))->isPublic(), $key);
            $this->assertContains(AccessGuard::class, array_column($route['option']['middleware'], 0), $key);

            $path = strtr($template, [':id' => '1', ':uid' => '2', ':sid' => '01JABCDEFGHJKMNPQRSTVWXYZ0']);
            $access = RouteAccess::match($method, $path);
            $this->assertNotNull($access, $key);
            $this->assertSame($policy, $access['permission'] ?? $access['type'], $key);
            if ($access['type'] === 'permission') {
                foreach ((array) $access['permission'] as $permission) {
                    $this->assertArrayHasKey($permission, $permissions, $key);
                }
            }
        }
        $this->assertSame([], $declared, '存在未注册的路由声明');
    }
}
