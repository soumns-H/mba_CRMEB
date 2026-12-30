<?php
declare (strict_types = 1);

namespace app;

use think\Service;

/**
 * 应用服务类
 */
class AppService extends Service
{
    public function register()
    {
        // 服务注册
    }

    public function boot()
    {
        // 由实际处理请求的 PHP 用户创建文件，避免终端执行迁移时以 root 身份生成私钥。
        if (PHP_SAPI !== 'cli' && config('jwt.auto_provision')) {
            \app\auth\Support\BootCheck::prepareManagedKeys();
            return;
        }
        \app\auth\Support\BootCheck::assertKeyPermissions();
    }
}
