<?php

// +----------------------------------------------------------------------
// | JWT 配置（Access Token）
// +----------------------------------------------------------------------

$root = app()->getRootPath();
$dir = env('JWT_KEY_DIR', $root . 'keys');

return [
    'issuer'   => env('JWT_ISSUER', 'management-system'),
    'audience' => env('JWT_AUDIENCE', 'management-system-web'),
    'ttl'      => (int) env('JWT_TTL', 900),
    'leeway'   => (int) env('JWT_LEEWAY', 30),

    // 密钥目录与 Registry（registry 只存相对路径）
    'key_dir'  => $dir,
    'registry' => env('JWT_REGISTRY', $root . 'keys/registry.json'),
    // 显式指定的密钥或多实例共享目录由运维管理，不触发自动初始化。
    'auto_provision' => !env('JWT_KEY_DIR') && !env('JWT_REGISTRY')
        && filter_var(env('JWT_AUTO_PROVISION', true), FILTER_VALIDATE_BOOLEAN),
];
