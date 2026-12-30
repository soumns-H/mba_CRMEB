<?php
declare(strict_types=1);

namespace app\support;

use app\auth\Controller\AdminSessionController;
use app\auth\Controller\AuditController;
use app\auth\Controller\LoginController;
use app\auth\Controller\LogoutController;
use app\auth\Controller\MeController;
use app\auth\Controller\PasswordController;
use app\auth\Controller\RefreshController;
use app\auth\Controller\SessionController;
use app\system\Controller\CouponController;
use app\system\Controller\PointsProductController;
use app\system\Controller\PointsOrderController;
use app\system\Controller\MemberController;
use app\system\Controller\MemberAssetsController;
use app\system\Controller\MenuController;
use app\system\Controller\RoleController;
use app\system\Controller\UserController;

/**
 * 业务路由和访问策略共用同一份声明，按 ThinkPHP 注册顺序排列。
 * 每行依次为 HTTP 方法、相对路径、控制器动作、访问类型或权限码。权限码数组要求全部满足。
 * 路径参数 :id / :uid 为正整数，:sid 为 ULID，由 RouteAccess 严格匹配。
 * 新增权限码还需加入 config/permissions.php 并执行 perm:sync。
 */
final class ApiRoutes
{
    public const GROUPS = [
        'api/v1/auth' => [
            ['POST', 'login', LoginController::class . '@store', 'public'],
            ['POST', 'refresh', RefreshController::class . '@store', 'refresh_cookie'],
            ['POST', 'logout', LogoutController::class . '@store', 'authenticated'],
            ['POST', 'change-password', PasswordController::class . '@change', 'authenticated'],
            ['GET', 'me', MeController::class . '@show', 'authenticated'],
            ['GET', 'sessions', SessionController::class . '@index', 'authenticated'],
            ['DELETE', 'sessions/:sid', SessionController::class . '@destroy', 'authenticated'],
            ['DELETE', 'users/:uid/sessions/:sid', SessionController::class . '@adminDestroy', 'sys.session.revoke'],
        ],
        'api/v1/marketing' => [
            ['GET', 'points-orders', PointsOrderController::class . '@index', 'marketing.exchange.read'],
            ['POST', 'points-orders/preview', PointsOrderController::class . '@preview', ['marketing.exchange.read', 'marketing.exchange.verify']],
            ['POST', 'points-orders/verify', PointsOrderController::class . '@verify', ['marketing.exchange.read', 'marketing.exchange.verify']],
            ['GET', 'points-products', PointsProductController::class . '@index', 'marketing.product.read'],
            ['GET', 'points-products/:id', PointsProductController::class . '@show', 'marketing.product.read'],
            ['POST', 'points-products', PointsProductController::class . '@store', 'marketing.product.create'],
            ['PUT', 'points-products/:id/status', PointsProductController::class . '@publish', 'marketing.product.publish'],
            ['PUT', 'points-products/:id', PointsProductController::class . '@update', 'marketing.product.update'],
            ['DELETE', 'points-products/:id', PointsProductController::class . '@destroy', 'marketing.product.delete'],
            ['GET', 'coupon-recipients', CouponController::class . '@recipients', 'marketing.coupon.issue'],
            ['POST', 'coupon-preview', CouponController::class . '@preview', 'marketing.coupon.redeem'],
            ['POST', 'coupon-redeem', CouponController::class . '@redeem', 'marketing.coupon.redeem'],
            ['GET', 'coupons/:id/records', CouponController::class . '@records', 'marketing.coupon.read'],
            ['POST', 'coupons/:id/issue', CouponController::class . '@issue', 'marketing.coupon.issue'],
            ['GET', 'coupons/:id', CouponController::class . '@show', 'marketing.coupon.read'],
            ['GET', 'coupons', CouponController::class . '@index', 'marketing.coupon.read'],
            ['POST', 'coupons', CouponController::class . '@store', 'marketing.coupon.create'],
            ['PUT', 'coupons/:id', CouponController::class . '@update', 'marketing.coupon.update'],
            ['DELETE', 'coupons/:id', CouponController::class . '@destroy', 'marketing.coupon.delete'],
        ],
        'api/v1/system' => [
            ['GET', 'member-levels', MemberController::class . '@levels', ['sys.member.read', 'sys.member.level_manage']],
            ['PUT', 'member-levels', MemberController::class . '@saveLevels', ['sys.member.read', 'sys.member.level_manage']],
            ['GET', 'members/:id/points', MemberAssetsController::class . '@records', 'sys.member.read'],
            ['POST', 'members/:id/points/adjust', MemberAssetsController::class . '@adjust', ['sys.member.read', 'sys.member.points_adjust']],
            ['POST', 'members/:id/points/reverse', MemberAssetsController::class . '@reverse', ['sys.member.read', 'sys.member.points_reverse']],
            ['GET', 'members/:id/coupons', MemberAssetsController::class . '@tickets', ['sys.member.read', 'marketing.coupon.read']],
            ['GET', 'members/:id/coupon-options', MemberAssetsController::class . '@options', ['sys.member.read', 'marketing.coupon.read', 'marketing.coupon.issue']],
            ['POST', 'members/:id/coupons/undo-redemption', MemberAssetsController::class . '@undoRedemption', ['sys.member.read', 'marketing.coupon.read', 'marketing.coupon.undo_redeem']],
            ['GET', 'members/:id', MemberController::class . '@show', 'sys.member.read'],
            ['GET', 'members', MemberController::class . '@index', 'sys.member.read'],
            ['POST', 'members', MemberController::class . '@store', 'sys.member.create'],
            ['PUT', 'members/:id', MemberController::class . '@update', 'sys.member.update'],
            ['DELETE', 'members/:id', MemberController::class . '@destroy', 'sys.member.delete'],

            ['GET', 'audit', AuditController::class . '@index', 'sys.audit.read'],
            ['GET', 'sessions', AdminSessionController::class . '@index', 'sys.session.read'],

            // 先注册具体的 PUT 子路由，避免被 /roles/:id 前缀匹配。
            ['GET', 'roles/:id', RoleController::class . '@show', 'sys.role.read'],
            ['GET', 'roles', RoleController::class . '@index', 'sys.role.read'],
            ['POST', 'roles', RoleController::class . '@store', 'sys.role.create'],
            ['PUT', 'roles/:id/status', RoleController::class . '@status', 'sys.role.update'],
            ['PUT', 'roles/:id/permissions', RoleController::class . '@permissions', 'sys.role.bind_permission'],
            ['PUT', 'roles/:id/menus', RoleController::class . '@menus', 'sys.role.bind_menu'],
            ['PUT', 'roles/:id/access', RoleController::class . '@access', ['sys.role.bind_permission', 'sys.role.bind_menu']],
            ['DELETE', 'roles/:id', RoleController::class . '@destroy', 'sys.role.delete'],
            ['PUT', 'roles/:id', RoleController::class . '@update', 'sys.role.update'],
            ['GET', 'permissions', RoleController::class . '@permissionCatalog', 'sys.permission.read'],
            ['GET', 'role-menu-options', RoleController::class . '@menuOptions', 'sys.role.bind_menu'],
            ['GET', 'role-permission-options', RoleController::class . '@permissionOptions', 'sys.role.bind_permission'],

            ['GET', 'users/:id', UserController::class . '@show', 'sys.user.read'],
            ['GET', 'users', UserController::class . '@index', 'sys.user.read'],
            // 具体 POST 子路由必须先于 POST /users，避免被前缀匹配
            ['POST', 'users/:id/reset-password', UserController::class . '@resetPassword', 'sys.user.reset_password'],
            ['POST', 'users', UserController::class . '@store', 'sys.user.create'],
            ['PUT', 'users/:id/status', UserController::class . '@status', 'sys.user.disable'],
            ['PUT', 'users/:id/roles', UserController::class . '@roles', 'sys.user.assign_role'],
            ['DELETE', 'users/:id', UserController::class . '@destroy', 'sys.user.delete'],
            ['PUT', 'users/:id', UserController::class . '@update', 'sys.user.update'],
            ['GET', 'user-role-options', UserController::class . '@roleOptions', 'sys.user.assign_role'],

            // 菜单管理：具体路径先于 /menus/:id
            ['GET', 'menus/:id', MenuController::class . '@show', 'sys.menu.read'],
            ['GET', 'menu-options', MenuController::class . '@options', 'sys.menu.read'],
            ['GET', 'menus', MenuController::class . '@index', 'sys.menu.read'],
            ['POST', 'menus', MenuController::class . '@store', 'sys.menu.create'],
            ['PUT', 'menus/:id/status', MenuController::class . '@status', 'sys.menu.update'],
            ['DELETE', 'menus/:id', MenuController::class . '@destroy', 'sys.menu.delete'],
            ['PUT', 'menus/:id', MenuController::class . '@update', 'sys.menu.update'],
        ],
    ];
}
