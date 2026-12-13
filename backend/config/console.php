<?php

// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        \app\auth\Command\KeyGenerateCommand::class,
        \app\auth\Command\AuditRecoverCommand::class,
        \app\auth\Command\PermissionSyncCommand::class,
        \app\system\Command\MenuIntegrityCommand::class,
        \app\system\Command\SeedBootstrapCommand::class,
    ],
];
