<?php

use app\auth\Controller\LoginController;
use app\auth\Controller\LogoutController;
use app\auth\Controller\MeController;
use app\auth\Controller\PasswordController;
use app\auth\Controller\RefreshController;
use app\auth\Controller\SessionController;
use app\auth\Middleware\AccessGuard;
use think\facade\Route;

Route::group('api/v1/auth', function () {
    Route::post('login', LoginController::class . '@store');
    Route::post('refresh', RefreshController::class . '@store');
    Route::post('logout', LogoutController::class . '@store');
    Route::post('change-password', PasswordController::class . '@change');
    Route::get('me', MeController::class . '@show');
    Route::get('sessions', SessionController::class . '@index');
    Route::delete('sessions/:sid', SessionController::class . '@destroy');
    Route::delete('users/:uid/sessions/:sid', SessionController::class . '@adminDestroy');
})->middleware(AccessGuard::class);
