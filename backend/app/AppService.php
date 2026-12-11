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
        // 启动自检：密钥目录/私钥权限不满足即 fail-closed
        \app\auth\Support\BootCheck::assertKeyPermissions();
    }
}
