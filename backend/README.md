# backend · ThinkPHP 8 后端

通用管理系统基座 V1.0 的后端（单应用、模块化单体、单组织单实例）。

| 项 | 值 |
|---|---|
| 基线 | `0a6383e` |
| PHP / 框架 | PHP 8.4 / ThinkPHP 8.1 |
| 数据库 | MySQL 8（`management_system`） |
| 缓存 | Redis（Predis） |
| 项目状态 | [docs/project-status.md](../docs/project-status.md) |

## 1. 启动

```powershell
cd backend
composer install
Copy-Item .example.env .env    # 修改 DB_* / REDIS_*
php think run --host 127.0.0.1 --port 8000
```

健康检查：`GET /api/ping`、`GET /api/health`。

## 2. 目录

| 目录 | 内容 |
|---|---|
| `app/auth` | 登录、Refresh、Session、JWT、密码、RBAC、审计、AccessGuard |
| `app/system` | 用户、角色、菜单的 Controller / Service / Repository |
| `app/support` | `ApiResponse`、`ApiException`、`ErrorCode` |
| `app/middleware` | 请求追踪与访问日志 |
| `config/permissions.php` | 权限码唯一声明源 |
| `config/menu_components.php` | 菜单组件白名单（与前端 routeRegistry 对应） |
| `database/` | 迁移、Seeder、只读校验（见 `database/README.md`） |
| `route/` | `app.php`、`auth.php`、`system.php` |
| `tests/` | PHPUnit Integration、并发 Worker、HTTP Smoke |

## 3. 分层约定

- Controller → Service → Repository；Controller 不写 SQL、不编排事务。
- Service 是业务事务的唯一开启者；审计与业务同事务。
- 所有受保护 API 经 `AccessGuard` + `RouteAccess` 逐条声明；菜单不参与 API 授权。
- 统一 envelope `{code,message,data,request_id}`；业务错误码与 HTTP 状态分离。
- 数字 ID 与分页参数**应统一**进行 `PHP_INT_MAX` 十进制比较后再转 int。
  - 已实现：`UserService`、`MenuService` 的相关 ID/分页校验。
  - 尚未完成：`RoleService::roleId()` / `positiveInt()`、`AuditQueryService::positiveInt()` / `actor_user_id`（见 P2-03）。

## 4. 主要接口

| 模块 | 接口 |
|---|---|
| 认证 | `/api/v1/auth/login|refresh|logout|me|change-password|sessions` |
| 角色 | `/api/v1/system/roles*` |
| 用户 | `/api/v1/system/users*`、`/system/user-role-options` |
| 菜单 | `/api/v1/system/menus*`、`/system/menu-options` |
| 审计 | `GET /api/v1/system/audit` |

## 5. 测试

```powershell
# 切到 ms_test / Redis 15 后
php vendor/bin/phpunit --no-coverage
php tests/http_menu_smoke.php
php tests/http_user_smoke.php
```

最近记录：`OK (153 tests, 694 assertions)`；菜单 Smoke 17/17；用户 Smoke 22/22。

## 6. 文档

- [项目状态](../docs/project-status.md)
- [整改方案](../docs/repository-audit-remediation-plan.md)
- [数据库说明](database/README.md)
- T02/T03/T04 冻结设计位于 `docs/`
