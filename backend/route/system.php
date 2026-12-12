<?php

use app\auth\Controller\AuditController;
use app\auth\Middleware\AccessGuard;
use app\system\Controller\RoleController;
use think\facade\Route;

Route::group('api/v1/system', function () {
    Route::get('audit', AuditController::class . '@index');

    // 具体子路由必须先于 /roles/:id 注册，避免被通用动态路由前缀匹配
    Route::get('roles/:id', RoleController::class . '@show');
    Route::get('roles', RoleController::class . '@index');
    Route::post('roles', RoleController::class . '@store');
    Route::put('roles/:id/status', RoleController::class . '@status');
    Route::put('roles/:id/permissions', RoleController::class . '@permissions');
    Route::put('roles/:id/menus', RoleController::class . '@menus');
    Route::put('roles/:id', RoleController::class . '@update');
    Route::get('permissions', RoleController::class . '@permissionCatalog');
    Route::get('role-menu-options', RoleController::class . '@menuOptions');
    Route::get('role-permission-options', RoleController::class . '@permissionOptions');
})->middleware(AccessGuard::class);
