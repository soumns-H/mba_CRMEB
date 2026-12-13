<?php

/**
 * 菜单组件白名单（与 frontend/src/app/routeRegistry.tsx、SysMenuSeeder 保持一致）。
 * 数据库中的 component 只能是这里的键；path 必须与注册 path 完全一致。
 * 新增页面必须先在代码中注册，不能由运营人员创建任意组件标识。
 */

return [
    'components' => [
        'system/users' => [
            'path'  => '/system/users',
            'label' => '用户管理',
        ],
        'system/roles' => [
            'path'  => '/system/roles',
            'label' => '角色管理',
        ],
        'system/menus' => [
            'path'  => '/system/menus',
            'label' => '菜单管理',
        ],
        'system/permissions' => [
            'path'  => '/system/permissions',
            'label' => '权限清单',
        ],
        'system/audit' => [
            'path'  => '/system/audit',
            'label' => '审计日志',
        ],
        'system/sessions' => [
            'path'  => '/system/sessions',
            'label' => 'Session 管理',
        ],
    ],

    /** SysMenuSeeder 管理的基础菜单：运营界面不可硬删除，只能停用/隐藏 */
    'protected_paths' => [
        '/system',
        '/system/users',
        '/system/roles',
        '/system/menus',
        '/system/permissions',
        '/system/audit',
        '/system/sessions',
    ],
];
