<?php

use app\ExceptionHandle;
use app\Request;

// 容器Provider定义文件
return [
    'think\Request'          => Request::class,
    'think\exception\Handle' => ExceptionHandle::class,
    \app\auth\Contract\SessionValidatorInterface::class => \app\auth\Service\SessionService::class,
    \app\auth\Contract\PermissionResolverInterface::class => \app\auth\Service\PermissionResolver::class,
];
