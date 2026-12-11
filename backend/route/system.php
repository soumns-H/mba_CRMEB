<?php

use app\auth\Controller\AuditController;
use app\auth\Middleware\AccessGuard;
use think\facade\Route;

Route::group('api/v1/system', function () {
    Route::get('audit', AuditController::class . '@index');
})->middleware(AccessGuard::class);
