<?php
// +----------------------------------------------------------------------
// | 应用路由定义
// +----------------------------------------------------------------------

use app\auth\Middleware\AccessGuard;
use app\support\ApiRoutes;
use think\exception\HttpException;
use think\facade\Route;

// ── 探针：无版本前缀，零业务依赖 ──────────────────────────────
Route::get('ping', \app\controller\Health::class . '@ping');
Route::get('health', \app\controller\Health::class . '@check');

// ── 同路径的非 GET 请求：显式 405 ─────────────────────────────
// TP8 不会自动产生 405：方法不匹配时规则被跳过，最终回落到默认控制器分发，
// 结果是 404「controller not exists」。所以必须显式兜底。
// '*' 规则注册在 GET 之后，TP 按注册顺序匹配，GET 命中在前，不受影响。
$methodNotAllowed = static function () {
    throw new HttpException(405);
};

Route::rule('ping', $methodNotAllowed, '*');
Route::rule('health', $methodNotAllowed, '*');

// 多应用解析已消费 api/，声明保留完整外部路径供鉴权和审计使用。
foreach (ApiRoutes::GROUPS as $prefix => $routes) {
    Route::group(substr($prefix, strlen('api/')), static function () use ($routes) {
        foreach ($routes as [$method, $path, $action]) {
            Route::rule($path, $action, $method);
        }
    })->middleware(AccessGuard::class);
}

// ── 兜底 ─────────────────────────────────────────────────────
// 不注册 Route::miss()：框架默认 404 已经是 HttpException，
// ExceptionHandle 会按 API / 非 API 分流（A4 已实测）。
// miss 会接管所有未匹配请求并绕过默认分发，反而有打挂欢迎页的风险。
// 严禁在此处产出响应：一旦 return json()，非 API 路径会被误伤成 JSON。
