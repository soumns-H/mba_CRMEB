<?php

// +----------------------------------------------------------------------
// | JWT 配置（Access Token）
// +----------------------------------------------------------------------

$root = app()->getRootPath();

return [
    'issuer'   => env('JWT_ISSUER', 'management-system'),
    'audience' => env('JWT_AUDIENCE', 'management-system-web'),
    'ttl'      => (int) env('JWT_TTL', 900),
    'leeway'   => (int) env('JWT_LEEWAY', 30),

    // 密钥目录与 Registry（registry 只存相对路径）
    'key_dir'  => env('JWT_KEY_DIR', $root . 'keys'),
    'registry' => env('JWT_REGISTRY', $root . 'keys/registry.json'),
];
