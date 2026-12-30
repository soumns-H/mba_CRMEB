# 通用管理系统基座 V1.0 · 项目状态

> 本文件是项目进度的**唯一入口**。冻结设计文档（T02/T03/T04）只描述设计，不再代表实施状态；历史验收报告保留原始数字与结论。

| 项 | 值 |
|---|---|
| 状态盘点日期 | 2026-12-16 |
| 改造起点 | `99a5da2`（V1.0.0 UI/UX 改版后） |
| 基线历史 | 原型权限矩阵 `b885917`；权限与角色合并 `f14717d`；全量弹窗/原型样式 `ff17ead`；原型对齐 `c5161b2`；表单弹窗 `d2d771d`；表格模板 `8dc24cc`；紧凑页头 `5944f6b`、系统入口 `5d4c669`；UI 改版 `14f2cbf`；V1.0 功能基线 `07d9a59` |
| 当前状态 | [通用基座审查与改造](base-review.md)已完成本地回归，未发布 |
| 历史主线 / 评审分支 | `master`（GitHub `main`）/ `review/t04-rc6`，四路同 SHA |
| 仓库 | GitHub `soumns-H/mba_CRMEB`；Gitee `johnjie/mab_crmeb` |
| 技术栈 | ThinkPHP 8.1 / PHP 8.4；React 19 + TypeScript + Vite；MySQL 8；Redis（Predis） |
| 架构 | ThinkPHP 8 多应用，admin 与 mobile 共享业务数据，后台使用 RBAC0 |
| 微信会员 | [小程序登录与配置](mobile-wechat.md)。支持首次登录自动注册、令牌轮换、会员资料和退出。需配置真实小程序凭据后联调 |

## 本轮工作区验证

本轮审查、架构调整、页面变化、兼容限制与扩展步骤见 [基座审查记录](base-review.md)。下文 V1.0 发布验收数字和 UI 截图仅对应历史版本。

| 检查 | 2026-12-16 结果 |
|---|---|
| 后端 | 隔离副本，PHP 8.4.17、MySQL 8.0.12、Redis 5.0.14。11 项迁移和初始化完成，PHPUnit 231 项、1,425 个断言通过 |
| 前端 | Vitest 28 个文件、177 项通过。Oxlint 无警告，TypeScript 项目构建和 Vite 生产构建通过，六个管理页面独立分包 |
| 浏览器 | Playwright Chromium 13 个文件、44 项通过。覆盖一次保存权限与关联菜单、历史权限解绑、只读管理员、授权后刷新导航及窗口高度变化，另覆盖可选改密、账号面板、用户与角色删除、菜单类型选择和表格加载高度。见[本轮桌面与移动截图](frontend-ui-design.md) |
| 交付边界 | 角色授权新增联合写入接口，保留两个原接口。菜单管理新增只读字段 is_protected。已有安装执行[管理功能升级脚本](../backend/database/upgrade_admin_access.sql)，清理合并入口并向内置超管补充用户删除权限。测试数据仅写入隔离库 |

## 1. 本地启动

```powershell
cd backend
composer install
php think run --host 127.0.0.1 --port 8000

cd frontend
npm install
npm run dev          # http://127.0.0.1:5173
```

环境变量复制 `backend/.example.env` 为 `.env`；测试前将 `DB_NAME` 切到 `ms_test`、`REDIS_SELECT` 切到 15，测试后恢复，禁止 `FLUSHDB`。

## 2. 后端进度

| 模块 | 状态 | 代码 / 接口 | 测试 / 验收 |
|---|---|---|---|
| T01 工程基础（响应、异常、追踪、健康检查） | 已实现/已验收 | `app/support`、`app/middleware`、`/api/ping`、`/api/health` | `t01-acceptance-closure.md` |
| 11 张表 Migration + 7 个 Seeder | 已实现/已验收 | `database/migrations`、`database/seeds` | `batch1-acceptance-report.md`、`MenuSeederTest` |
| 认证核心（登录/Refresh/Session/密码/审计） | 已实现/已验收 | `app/auth/Service`、`/api/v1/auth/*` | `batch2-final-acceptance-report.md` |
| JWT / Refresh / Session / 密钥 Registry | 已实现 | `app/auth/Service` | 认证集成测试 |
| RBAC（权限解析、并集、超管、RouteAccess） | 已实现/已验收 | `PermissionResolver`、`RouteAccess` | `RouteAccessTest` |
| 角色管理（CRUD、权限/菜单绑定） | 已关闭 | `/api/v1/system/roles*` | `RoleManagementTest` |
| 用户管理（CRUD、状态、角色、重置密码） | 已关闭 | `/api/v1/system/users*` | `UserManagementTest`、`http_user_smoke.php` |
| 权限同步 / 查询 | 已实现 | `perm:sync`、`/api/v1/system/permissions` | `PermissionSyncTest` |
| 菜单管理（7 接口、树、审计、并发保护） | 已关闭 | `/api/v1/system/menus*`、`/system/menu-options` | `MenuManagementTest`、`http_menu_smoke.php` |
| 审计查询 API | 已实现 | `/api/v1/system/audit` | 审计集成/冒烟 |
| 本人 Session / 管理员单 Session 撤销 | 部分实现 | `/api/v1/auth/sessions*` | 认证测试 |
| 管理员 Session 列表查询 | 已关闭（S3-c） | `/api/v1/system/sessions` | `AdminSessionQueryTest`、`http_admin_session_smoke.php` |

后端模块边界：Controller → Service → Repository；Service 唯一开启事务；版本化业务路由由 ApiRoutes 声明，经 AccessGuard 和 RouteAccess 校验。存活及健康探针独立注册。

## 3. 前端进度

| 页面/能力 | 状态 | 位置 |
|---|---|---|
| 登录、认证状态、Refresh/CSRF、single-flight | 已实现 | `shared/auth`、`shared/api` |
| 强制改密与主动改密 | 已实现 | `ChangePasswordPage` |
| 基础布局、动态导航 | 已实现/已关闭（三级导航 S1-b 已修复，P1-01 已关闭） | `BasicLayout`、`routeRegistry` |
| 用户管理 | 已实现/已关闭 | `pages/system/SystemUsersPage.tsx` |
| 权限与角色 | 已实现（角色管理 + 权限目录合并，主从布局） | `pages/system/SystemRolesPage.tsx` |
| 菜单管理 | 已实现（S3-a：树表、创建、编辑、启停、删除） | `pages/system/SystemMenusPage.tsx` |
| 审计日志查询 | 已实现（S3-b：只读页面、过滤、分页） | `pages/system/SystemAuditPage.tsx` |
| Session 管理 | 已实现（S3-c：跨用户查询、状态筛选、强制下线） | `pages/system/SystemSessionsPage.tsx` |

## 4. 历史测试进度

| 测试 | 最近本地执行记录 | 说明 |
|---|---|---|
| 后端 PHPUnit | `OK (218 tests, 1038 assertions)` | `32aca63`，DSH 本地执行 |
| S4-0 后端全量 | `OK (218 tests, 975 assertions)` | `857597b`，功能代码仍为 `d715e63`，DSH 本地重跑 |
| S4-0 前端 | Vitest 23 files / 150 tests；TS/Lint/Build 通过 | `857597b`，功能代码仍为 `d715e63`，DSH 本地执行 |
| S4-0 Playwright 全量 | **28 passed / 5 failed（33 项）** | `857597b`，失败为测试脚本/共享数据问题，详见 `s4-integration-acceptance-plan.md` |
| S4-1a 后端全量 | **218 tests / 1038 assertions 通过** | `985bef4`，测试代码修复，DSH 本地执行 |
| S4-1a 前端 | Vitest 23 files / 150 tests；TS/Lint/Build 通过 | `985bef4`，DSH 本地执行 |
| S4-1a Playwright | roles/users/menus **13/13 通过** | 真实后端 + `ms_test`，`985bef4` |
| S4-1a 隔离验证 | seed 连续三次：静态角色 11、role_permission 26、role_menu 8、user_role 11 稳定，孤立关联 0；字面前缀反例保留；cleanup 两次幂等；`super_admin` 稳定 | DSH 本地执行（`863d2bf`） |
| S4-1b 前端 | Vitest **25 files / 156 tests 通过**；TS/Lint/Build 通过 | `7a1fb18`，DSH 本地执行 |
| S4-1b Playwright | 菜单重命名/启停、自身角色权限、自身角色菜单绑定 **3/3 通过** | 真实后端 + `ms_test`，`7a1fb18` |
| S4-1b 后端回归 | `OK (218 tests, 1038 assertions)` | `7a1fb18`，DSH 本地执行 |
| S4-1c Playwright | 独立 Context 多角色并集/移除/恢复 2/2；S4-1b 回归 3/3 | 真实后端 + `ms_test`，`77ca604` |
| S4-1c 超管边界 | 精确移除/恢复 super_admin 的 `sys.role.bind_permission`；GET 200 / 普通 403 / 匿名与无效 Token 401；POST 非 GET 方法 404 | `77ca604`，DSH 本地执行 |
| S4-1c 后端回归 | `OK (218 tests, 1038 assertions)` | `77ca604`，DSH 本地执行 |
| S4-1c Fixture | seed/cleanup 连续幂等；S4-1c/E2E 用户角色、孤立 Session/关联 = 0；`super_admin` 3730 与权限关联恢复 | DSH 本地执行 |
| V1.0 完整 Playwright | **38 / 38 通过** | `07d9a59`，真实后端 + `ms_test` |
| V1.0 P1 回归 | `UserManagementTest` + `PasswordResetTest`：19 tests / 78 assertions | `d4ea882` |
| AdminSessionQueryTest | `5 tests / 39 assertions` | `d715e63`，DSH 本地执行 |
| MenuSeederTest | `5 tests / 39 assertions` | `d715e63`（7 菜单：1 目录 + 6 页面） |
| HTTP Session Smoke | `13/13` | `d715e63`，`tests/http_admin_session_smoke.php` |
| 菜单 HTTP Smoke | `17/17` | 历史记录，基线 `0a6383e` 前 |
| 用户 HTTP Smoke | `22/22` | 历史记录，基线 `0a6383e` 前 |
| 并发 Worker | 菜单层级 3 组 + 角色/菜单删除 + 超管 2 组 | 历史记录，未在本轮重跑 |
| 前端 Vitest | `25 files / 156 tests` | `32aca63`，DSH 本地执行 |
| TypeScript / ESLint / Build | 通过 / 0 errors 0 warnings / ✓ | `d715e63`，DSH 本地执行 |
| Playwright Chromium | Session 3/3；审计 3/3；菜单 2/2 | `d715e63` 前后端真实联调，DSH 本地执行 |

未覆盖：生产部署、备份、CI。

## 5. 已知缺陷与技术债

| 编号 | 级别 | 问题 | 位置 | 处理阶段 |
|---|---|---|---|---|
| P0-01 | P0 | `/system` 菜单自引用形成环，`MenuResolver` 返回空树，导航不可用（本地开发库已证实并修复；截图环境待确认） | `sys_menu` 数据 / `MenuResolver` | 1（开发库已修，见 `s1-a-menu-integrity-repair.md`） |
| P1-01 | P1 | 前端导航只解析两层，三级目录下的页面被跳过（S1-b 已修复，已关闭） | `routeRegistry.tsx` | 1（S1-b） |
| P1-02 | P1 | `SysMenuSeeder` 覆盖管理员调整的 `parent_id`，违反 T03 D21（S1-c 已修复，已关闭） | `SysMenuSeeder::ensure()` | 1 |
| P1-03 | P1 | Session 空闲判断用 `>` 且每个请求 `touch()`，与 T04 的 `>=`/仅 Refresh 更新不一致（S2-a 已修复，已关闭） | `SessionService::validate()` | 2 |
| P1-03b | P1 | 空闲/绝对超时写入 `end_reason='timeout'`，不在 T04 §3.2 九种合法值内（S2-a 已修复，已关闭） | `SessionService`、`RefreshService`、`LoginService` | 2 |
| P2-01 | P2 | 登录成功事务异常统一映射 401，依赖/审计失败应为 503（S2-b 已修复，已关闭） | `LoginService` | 2 |
| P2-02 | P2 | Seeder 无 D24/D26 的 1062/1213 重试协调（S2-c 已修复，已关闭） | `database/seeds/*` | 2 |
| P2-03 | P2 | Role/Audit 数字入参未做 `PHP_INT_MAX` 边界比较（S2-d 已修复，已关闭） | `RoleService`、`AuditQueryService` | 2 |
| P2-04 | P2 | 测试全局删除角色/权限/菜单表且不恢复，造成 `ms_test` 跨轮污染、超管基线与 E2E 假失败（S4-1a 已修复，已关闭） | `tests/Integration/*`、`tests/e2e_seed.php` | 4 |
| P1-04 | P1 | `PasswordService::reset()` 与 `UserService::resetPassword()` 两套管理员重置逻辑（已收敛，已关闭） | `app/auth/Service`、`app/system/Service` | V1.0（`d4ea882`） |
| P2-05 | P2 | 路由与访问策略双声明及重复注册已修复，增加实际注册一致性测试 | ApiRoutes、RouteAccess、ApiRoutesTest | 本轮已关闭 |
| P2-06 | P2 | 根 LICENSE 与 Composer 许可证/包名不一致 | `LICENSE`、`backend/composer.json` | 公开发布前 |
| P2-07 | P2 | GitHub 无分支保护、仓库无 CI | 仓库治理 | 发布治理 |
| P3-01 | P3 | `/system` 首页存在过期 T06 文案（已修复，已关闭） | `SystemHomePage.tsx` | V1.0（`07d9a59`） |
| — | 待决 | 生产配置、部署、备份、CI 未形成交付 | 全仓 | G |

详细整改方案见 [repository-audit-remediation-plan.md](repository-audit-remediation-plan.md)。

## 6. V1.0 阶段记录

| 阶段 | 内容 | 状态 |
|---|---|---|
| 0 | V1.0 全仓盘点与路线图（[盘点](v1.0-repository-inventory.md) / [路线图](v1.0-complete-project-roadmap.md)） | 文档已交付，待评审 |
| A | 状态同步与整改设计（本文档） | 已关闭（`def322e`） |
| 1 | 系统可用性恢复（导航/数据/两级→三级） | 已关闭 |
| 2 | 认证与数据一致性整改（Session/审计/Seeder/边界） | 已关闭 |
| 3 | 系统管理功能补齐（菜单/审计/Session） | 已关闭（S3-a `6d4c182`；S3-b `339b7ce`；S3-c `d715e63`） |
| 4 | 全系统集成验收 | 已关闭：S4-0、S4-1a、S4-1b、**S4-1c** |
| 5 | V1.0 发布验收（原 S4-2–S4-5 合并） | **已关闭（V1.0.0 验收通过，`07d9a59`）** |

## 7. V1.0 发布结论

**V1.0.0 发布验收通过**：P1-04 密码重置职责已收敛，审计默认时间边界与首页过期文案已修复；完整 Playwright **38/38**、后端 **218/1038**、前端 **156** 全部通过。历史 S4-0 的 28/33 仅作为历史记录保留。公开发布前仍需处理 P2-06（许可证/Composer 元数据）与 P2-07（分支保护/CI）。

## 8. V1.0.0 UI/UX 改版

| 项 | 值 |
|---|---|
| 实施提交 | `14f2cbf` |
| 紧凑页头 | `5944f6b`（全系统页头 64–76px、标题 20px、描述同行）；系统入口对齐 `5d4c669` |
| 表格模板 | `8dc24cc`（筛选折叠、右侧固定操作列、状态圆点、批量条、空状态引导） |
| 表单弹窗 | `d2d771d`（新增/编辑/分配角色统一 dialog；`c5161b2` 后全部详情也改为 dialog，不再使用抽屉） |
| 原型对齐 | `c5161b2`（深色 SaaS 侧栏、品牌区、蓝色导航高亮、全局主题色与顶栏结构）；`ff17ead` 完成全量详情/表单弹窗与原型表格样式 |
| 权限与角色合并 | 角色管理与权限清单合并为 `权限与角色`，左侧角色列表 + 右侧原型权限矩阵；权限/菜单绑定与旧地址重定向保留 |
| 范围 | 设计变量、全局布局、工作台、登录/改密、全部管理页面、共享组件与响应式 |
| 说明 | [frontend-ui-design.md](frontend-ui-design.md) |
| 截图 | `docs/evidence/ui/before/`、`docs/evidence/ui/after/` |
| 回归 | Vitest 25/157；TS/Lint/Build 通过；完整 Playwright 38/38 |
| 边界 | 未修改后端、API、认证、RBAC、数据库或业务规则 |
