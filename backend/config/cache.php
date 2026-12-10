<?php

// +----------------------------------------------------------------------
// | 缓存设置
// +----------------------------------------------------------------------

return [
    // 默认缓存驱动：默认走 redis（单组织单实例，依赖 Redis 承载缓存）
    'default' => env('CACHE_DRIVER', 'redis'),

    // 缓存连接方式配置
    'stores'  => [
        'file'  => [
            // 驱动方式
            'type'       => 'File',
            // 缓存保存目录
            'path'       => '',
            // 缓存前缀
            'prefix'     => '',
            // 缓存有效期 0表示永久缓存
            'expire'     => 0,
            // 缓存标签前缀
            'tag_prefix' => 'tag:',
            // 序列化机制 例如 ['serialize', 'unserialize']
            'serialize'  => [],
        ],

        // Redis：TP8 驱动原生支持 phpredis 与 predis 两种客户端，
        // 本机无 phpredis 扩展，故走 predis（verify: vendor/topthink/framework/src/think/cache/driver/Redis.php:58-88）
        'redis' => [
            'type'       => 'redis',
            'host'       => env('REDIS_HOST', '127.0.0.1'),
            'port'       => (int) env('REDIS_PORT', 6379),
            'password'   => env('REDIS_PASSWORD', ''),
            'select'     => (int) env('REDIS_SELECT', 0),
            // 连接超时：1s（与 DB 的 2s 相加保证依赖故障 ≤3s 返回）
            'timeout'    => (float) env('REDIS_TIMEOUT', 1),
            // 前缀必须留空（D-A5-4）：TP8 的 predis 分支会把 prefix 传给 Predis，
            // 而 getCacheKey 在 handler() 之前执行，非空前缀会造成 set/get 键不一致。
            // 默认值同样必须是空——否则 env 一旦读不到就会静默退回这个 bug。
            'prefix'     => env('REDIS_PREFIX', ''),
            'tag_prefix' => 'tag:',
            'expire'     => 0,
            'persistent' => false,
            'serialize'  => [],
        ],
    ],
];
