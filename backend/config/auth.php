<?php

// +----------------------------------------------------------------------
// | 认证核心配置（T04 v1.0）
// +----------------------------------------------------------------------

return [
    // 会话期限（秒）
    'refresh_ttl'   => (int) env('AUTH_REFRESH_TTL', 28800),
    'idle_ttl'      => (int) env('AUTH_IDLE_TTL', 1800),
    'absolute_ttl'  => (int) env('AUTH_ABSOLUTE_TTL', 28800),
    'grace_seconds' => (int) env('AUTH_GRACE_SECONDS', 10),
    'max_sessions'  => (int) env('AUTH_MAX_SESSIONS', 5),

    // Cookie
    'cookie' => [
        'profile' => env('AUTH_COOKIE_PROFILE', 'dev'),
        'secure'  => filter_var(env('AUTH_COOKIE_SECURE', false), FILTER_VALIDATE_BOOL),
        'names'   => [
            'dev'  => ['refresh' => 'ms_rt', 'csrf' => 'ms_csrf'],
            'prod' => ['refresh' => '__Secure-ms_rt', 'csrf' => '__Host-ms_csrf'],
        ],
        'paths' => ['refresh' => '/api/v1/auth', 'csrf' => '/'],
    ],

    // 来源与代理
    'trusted_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'AUTH_TRUSTED_ORIGINS',
        'http://127.0.0.1:5173,http://localhost:5173'
    ))))),
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('AUTH_TRUSTED_PROXIES', ''))))),

    // 登录限流
    'rate_limit' => [
        'window' => (int) env('AUTH_LOGIN_WINDOW', 900),
        'max'    => (int) env('AUTH_LOGIN_MAX', 5),
        'prefix' => 'rl:login:',
    ],

    // 熔断
    'breaker_cooldown' => (int) env('AUTH_BREAKER_COOLDOWN_SECONDS', 30),

    // 测试环境隔离（测试夹具强制校验）
    'test' => [
        'database'    => 'ms_test',
        'redis_db'    => 15,
        'key_prefix'  => 'ms_batch2_test:',
    ],
];
