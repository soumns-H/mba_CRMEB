<?php

namespace app\auth\Support;

use app\support\ApiException;
use app\support\ErrorCode;
use think\facade\Cache;

/** 登录限流：Redis Lua 原子 INCR + EXPIRE。 */
final class RateLimiter
{
    public function attempt(string $key): bool
    {
        $full = (string) config('auth.rate_limit.prefix') . $key;
        $window = (int) config('auth.rate_limit.window');
        $max = (int) config('auth.rate_limit.max');

        $script = <<<'LUA'
local c = redis.call('INCR', KEYS[1])
if c == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end
if c > tonumber(ARGV[2]) then return 0 end
return 1
LUA;

        try {
            $client = Cache::store('redis')->handler();
            // ThinkPHP 在安装 phpredis 时优先使用原生扩展，两种驱动的 EVAL 参数顺序不同。
            $ok = $client instanceof \Redis
                ? $client->eval($script, [$full, $window, $max], 1)
                : $client->eval($script, 1, $full, $window, $max);
            if ($ok === false) {
                throw new \RuntimeException('Redis EVAL failed');
            }
            return (int) $ok === 1;
        } catch (\Throwable $e) {
            throw new ApiException(ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE, '限流服务不可用', 503);
        }
    }

    public function clear(string $key): void
    {
        try {
            Cache::store('redis')->delete((string) config('auth.rate_limit.prefix') . $key);
        } catch (\Throwable $e) {
            // 清除失败不阻塞登录成功路径；下个窗口自然过期
        }
    }
}