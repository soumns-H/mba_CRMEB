<?php
declare(strict_types=1);

use app\mobile\Controller\CouponController;
use app\mobile\Controller\MemberController;
use app\mobile\Controller\PointController;
use think\facade\Route;

Route::post('member/auth/login', MemberController::class . '@login');
Route::post('member/auth/refresh-token', MemberController::class . '@refresh');
Route::post('member/user/profile', MemberController::class . '@uploadProfile');
Route::post('member/auth/logout', MemberController::class . '@logout');
Route::put('member/user/update', MemberController::class . '@update');
Route::get('member/level/list', MemberController::class . '@levels');
Route::get('member/user/get', MemberController::class . '@profile');

Route::get('promotion/coupon-template/page', CouponController::class . '@offers');
Route::post('promotion/coupon/receive', CouponController::class . '@claim');
Route::get('promotion/coupon/page', CouponController::class . '@wallet');
Route::get('promotion/coupon/get', CouponController::class . '@show');

Route::get('trade/points-goods/page', PointController::class . '@goods');
Route::post('trade/order/create', PointController::class . '@createOrder');
Route::get('trade/order/page', PointController::class . '@orders');
Route::get('trade/order/get', PointController::class . '@order');
Route::post('trade/order/cancel', PointController::class . '@cancelOrder');
Route::get('points/account/get', PointController::class . '@account');
Route::get('points/record/page', PointController::class . '@records');
Route::post('points/sign-in', PointController::class . '@checkIn');
