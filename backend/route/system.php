<?php

use app\auth\Controller\AdminSessionController;
use app\auth\Controller\AuditController;
use app\auth\Middleware\AccessGuard;
use app\system\Controller\MenuController;
use app\system\Controller\RoleController;
use app\system\Controller\UserController;
use think\facade\Route;

Route::group('api/v1/system', function () {
    Route::get('audit', AuditController::class . '@index');
    Route::get('sessions', AdminSessionController::class . '@index');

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

    Route::get('users/:id', UserController::class . '@show');
    Route::get('users', UserController::class . '@index');
    // 具体 POST 子路由必须先于 POST /users，避免被前缀匹配
    Route::post('users/:id/reset-password', UserController::class . '@resetPassword');
    Route::post('users', UserController::class . '@store');
    Route::put('users/:id/status', UserController::class . '@status');
    Route::put('users/:id/roles', UserController::class . '@roles');
    Route::put('users/:id', UserController::class . '@update');
    Route::get('user-role-options', UserController::class . '@roleOptions');

    // 菜单管理：具体路径先于 /menus/:id
    Route::get('menus/:id', MenuController::class . '@show');
    Route::get('menu-options', MenuController::class . '@options');
    Route::get('menus', MenuController::class . '@index');
    Route::post('menus', MenuController::class . '@store');
    Route::put('menus/:id/status', MenuController::class . '@status');
    Route::delete('menus/:id', MenuController::class . '@destroy');
    Route::put('menus/:id', MenuController::class . '@update');
})->middleware(AccessGuard::class);
