<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2019 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------

// [ 应用入口文件 ]
namespace think;

require __DIR__ . '/../vendor/autoload.php';

// 执行HTTP应用并响应
$http = (new App())->http;

$response = $http->run();

$response->send();

// 日志落盘发生在 end()（Log::save → File::save），位置在全局中间件与异常处理器之外：
// 日志目录不可写时，失败无法被 RequestTrace / ExceptionHandle 的守卫覆盖，
// 会让一个已经成功返回的请求额外变成 500。此处兜底，降级到 error_log。
try {
    $http->end($response);
} catch (\Throwable $e) {
    @error_log('[http-end] ' . $e->getMessage());
}
