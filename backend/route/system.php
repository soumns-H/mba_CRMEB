<?php

use app\auth\Controller\AuditController;
use app\system\Controller\RoleController;
use app\auth\Middleware\AccessGuard;
use think\facade\Route;

Route::group('api/v1/system', function () {
    Route::get('audit', AuditController::class . '@index');

    Route::get('roles', RoleController::class . '@index');
    Route::post('roles', RoleController::class . '@store');
    Route::get('roles/:id', RoleController::class . '@show');
    Route::put('roles/:id', RoleController::class . '@update');
    Route::put('roles/:id/status', RoleController::class . '@status');
    Route::put('roles/:id/permissions', RoleController::class . '@permissions');
    Route::put('roles/:id/menus', RoleController::class . '@menus');
    Route::get('permissions', RoleController::class . '@permissionCatalog');
})->middleware(AccessGuard::class);
