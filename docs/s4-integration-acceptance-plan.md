# 阶段四 · S4-0 全系统集成验收基线与覆盖矩阵

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 代码功能基线 | `d715e63` |
| S4-0 前文档基线 | `b459c46` |
| S4-0 执行记录 | `857597b` |
| S4-0 性质 | 基线核验、环境安全检查、覆盖矩阵；不修复业务代码 |
| 状态 | S4-0、S4-1a、S4-1b、S4-1c 已关闭；S4-2–S4-5 合并为 V1.0 发布验收并通过 |

## 1. 基线与环境安全

### 1.1 Git

- 分支 `master`，HEAD `b459c46f1daf4d458238af469fe383a3cb31a8a0`，工作区干净；
- GitHub `main` / `review/t04-rc6` 均为 `b459c46`，差异 0；Gitee `master` / `review/t04-rc6` 本地跟踪引用同为 `b459c46`；
- 功能基线仍为 `d715e63`，文档收口提交 `b459c46` 未改变功能。

### 1.2 测试环境隔离

- 开发 `.env`：`DB_NAME = management_system`、`REDIS_SELECT = 0`（未输出密码/密钥）；
- 测试执行时临时切换为 `ms_test` / Redis 15，执行后恢复；未执行 `FLUSHDB`/`FLUSHALL`，未重建开发库；
- `e2e_seed.php` 首行守卫 `SELECT DATABASE()` 必须为 `ms_test`；仅删除明确 E2E 用户名/角色、`/e2e-%` 菜单及关联 Session；
- `e2e_recover.php` 同样守卫 `ms_test`，只把 `auth_runtime_state` 的 `tripped_at` 回拨并调用 `auth:audit-recover`；
- PHPUnit `BaseTestCase` 对数据库/Redis 隔离有断言；本轮后端全量通过。

**已发现环境隔离风险（P2）**：

1. 测试会留下额外角色，包括 `um_role_super_*` 与动态 `e2e_ui_*`，造成共享测试库数据累积。
2. 本轮另观察到 `super_admin.is_super=0` 状态异常，但**根因尚未确认**，暂不归因于任何具体测试或代码。
3. 共享 `ms_test` 未在每轮测试前归一化，可能使后续 Smoke/E2E 对数据历史敏感。

## 2. 本轮实际执行结果

| 项 | 命令 | 实际结果 |
|---|---|---|
| 后端全量 | `php vendor/bin/phpunit --no-coverage`（`ms_test`/Redis 15） | **通过：218 tests / 975 assertions** |
| HTTP 通用 | `php tests/http_smoke.php` | 通过：ALL PASS |
| HTTP 用户 | `php tests/http_user_smoke.php` | 通过：22 / 0 |
| HTTP 角色 | `php tests/http_role_smoke.php` | 通过：18 / 0 |
| HTTP 角色权限 | `php tests/http_role_permissions_smoke.php` | 通过：18 / 0 |
| HTTP 菜单 | `php tests/http_menu_smoke.php` | 通过：17 / 0 |
| HTTP 审计 | `php tests/http_audit_smoke.php` | **初始失败**：`uk_super` 1062，因残留测试超管角色；清理仅 `um_role_super_*` 测试角色后重跑 **16 / 0** |
| HTTP 管理员 Session | `php tests/http_admin_session_smoke.php` | 通过：13 / 0 |
| HTTP 管理员撤销 | `php tests/http_admin_revoke_smoke.php` | 通过：17 / 0 |
| 前端 Vitest | `npm run test` | **通过：23 files / 150 tests** |
| TypeScript | `npx tsc --noEmit` | 通过 |
| ESLint | `npm run lint` | 0 errors / 0 warnings |
| Build | `npm run build` | 通过 |
| Playwright 全量 | `npm run test:e2e`（11 个 spec，单 worker） | **28 passed / 5 failed（33 项，4.6m）** |

### 2.1 Playwright 失败清单

| # | 用例 | 失败现象 | 初步归类 |
|---|---|---|---|
| 1 | `auth-password-change.spec.ts` 强制改密 | 新密码输入被 `maxlength=12` 截为 `E2e-NewPass-`，确认框为 16 位，提示两次不一致，未回到登录 | 测试数据与 6–12 位密码策略不一致（P2 测试脚本） |
| 2 | `menus.spec.ts` 菜单树创建/编辑/启停/删除 | 断言 `系统管理`，实际基础菜单名为 `系统` | 测试期望与 Seeder 数据不一致（P2 测试脚本） |
| 3 | `menus.spec.ts` 受保护菜单删除 409 | 同上，定位 `系统管理` 行超时 | 同上 |
| 4 | `roles.spec.ts` 角色详情/绑定 | 角色列表第 1/2 页共 38 条，新建的 `e2e_ui_*` 在第 2 页，用例只在第 1 页找 | 共享库数据量 + 分页假设（P2 测试隔离） |
| 5 | `roles.spec.ts` 超管启停入口 | 行 `超级管理员` 是 `super_admin` 但 `is_super=0`，按钮为 enabled | 共享库被测试改为非超管（P2 数据污染） |

以上均为测试侧/共享数据问题，未发现由本轮业务代码引起的回归；S4-0 不修复。

## 3. 集成覆盖矩阵

矩阵共 **49 个场景**：A 用户—角色—权限—菜单 6、B RBAC/超管 7、C 认证与 Session 10、D 审计一致性 8、E 动态导航 7、F 浏览器与异常网络 11。

| 编号 | 验收内容 | 现有测试 | 已有证据 | 本轮实际 | 覆盖 | 风险 | 后续 |
|---|---|---|---|---|---|---|---|
| A-01 | 管理员创建用户并分配角色 | `users.spec.ts`、`UserManagementTest` | 浏览器/集成 | 通过 | 部分（未用目标用户重新登录验证） | P1 | S4-1 |
| A-02 | 创建角色、绑定权限/菜单 | `roles.spec.ts`、`RoleManagementTest` | 浏览器/集成 | 浏览器失败（分页）；后端通过 | 部分 | P1 | S4-1 |
| A-03 | 目标用户登录后 `/auth/me` 权限/菜单正确 | 无专项 | — | 未执行 | 缺失 | P0 | S4-1 |
| A-04 | 角色绑定变化后目标用户权限/菜单变化 | 无专项 | — | 未执行 | 缺失 | P0 | S4-1 |
| A-05 | 角色禁用、菜单停用/解绑后的效果 | 后端部分 | 集成 | 未系统执行 | 部分 | P1 | S4-1 |
| A-06 | 多角色权限并集 | `PermissionResolver` 单元/集成 | 集成 | 后端通过 | 部分（无浏览器） | P1 | S4-1 |
| B-01 | 角色 A/B 权限并集 | 权限解析测试 | 集成 | 通过 | 部分 | P1 | S4-1 |
| B-02 | 移除角色后权限消失 | 无端到端 | — | 未执行 | 缺失 | P1 | S4-1 |
| B-03 | enabled `is_super` 角色获得超管能力 | `RoleManagementTest`、`UserManagementTest` | 集成 | 后端通过；浏览器超管用例失败（数据污染） | 部分 | P1 | S4-1 |
| B-04 | 超管不能绕过路由声明/页面白名单 | `RouteAccessTest` | 单元/集成 | 通过 | 完整（后端） | P2 | 保持 |
| B-05 | 最后一个有效超管保护 | `UserManagementTest` | 集成 | 通过 | 后端完整；浏览器缺失 | P1 | S4-1 |
| B-06 | 禁用/修改超管角色被拒绝 | `RoleManagementTest` | 集成 | 通过 | 后端完整 | P2 | 保持 |
| B-07 | 页面/按钮/API 三层权限一致 | `roles.spec.ts`、`roles-http.spec.ts` | 浏览器/HTTP | 按钮用例失败；API 403 通过 | 部分 | P1 | S4-1 |
| C-01 | 正常登录、Cookie/CSRF | `auth-login.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| C-02 | 管理员重置密码 | `PasswordResetTest`、用户 E2E | 集成/浏览器 | 通过 | 部分 | P1 | S4-2 |
| C-03 | 重置后强制改密门禁 | `auth-password-change.spec.ts` | 浏览器 | 失败（测试密码 16 位 vs 6–12 策略） | 部分 | P1 | S4-2 |
| C-04 | 强制改密前受限 API 行为 | 后端部分 | 集成 | 未系统执行 | 部分 | P1 | S4-2 |
| C-05 | 改密后旧 Session 失效 | `PasswordResetTest` | 集成 | 通过 | 后端完整；浏览器未验证 | P1 | S4-2 |
| C-06 | Refresh 轮换 | `RefreshStateMachineTest`、`auth-refresh.spec.ts` | 集成/浏览器 | 通过 | 完整 | P1 | 保持 |
| C-07 | Refresh 宽限/重放 | `RotateGraceTest`、`ConcurrentRefreshTest` | 集成 | 通过 | 后端完整；浏览器部分 | P2 | S4-2 |
| C-08 | 空闲/绝对超时 | `SessionTimeoutTest` | 集成 | 通过 | 后端完整；浏览器未执行 | P2 | S4-2 |
| C-09 | 浏览器刷新恢复登录 | `auth-refresh.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| C-10 | 401 与 503 处理区别 | 认证测试、`roles-http.spec.ts` | 集成/浏览器 | 部分通过 | 部分 | P1 | S4-4 |
| D-01 | 用户创建/修改/状态/角色分配审计 | `UserManagementTest`、审计页 E2E | 集成/浏览器 | 后端通过；页面抽查通过 | 部分 | P1 | S4-3 |
| D-02 | 密码重置审计 | `PasswordResetTest` | 集成 | 通过 | 部分 | P2 | S4-3 |
| D-03 | 角色权限/菜单绑定审计 | `RoleManagementTest` | 集成 | 通过 | 部分 | P1 | S4-3 |
| D-04 | 菜单创建/编辑/启停/删除审计 | `MenuManagementTest` | 集成 | 通过 | 部分 | P1 | S4-3 |
| D-05 | 管理员撤销 Session 审计 | `AdminRevokeTest`、`http_admin_revoke_smoke.php` | 集成/HTTP | 通过 | 完整（后端） | P2 | 保持 |
| D-06 | 登录/Refresh/改密审计 | 认证测试 | 集成 | 通过 | 部分 | P2 | S4-3 |
| D-07 | 回滚不产生错误成功审计 | 审计失败注入测试 | 集成 | 通过 | 后端完整 | P2 | 保持 |
| D-08 | 审计页面查询/筛选/分页 | `audit.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| E-01 | 菜单新增后侧栏立即出现 | 无刷新链路 | — | 未执行；代码检查确认未调用 `authStore.reload()` | 缺失 | P0 | S4-1 |
| E-02 | 菜单重命名/排序/启停/隐藏即时变化 | 无 | — | 未执行；同上 | 缺失 | P0 | S4-1 |
| E-03 | 菜单删除后侧栏立即消失 | 无 | — | 未执行；同上 | 缺失 | P1 | S4-1 |
| E-04 | 角色菜单绑定变更后当前用户菜单刷新 | 无 | — | 未执行；`SystemRolesPage` 未刷新 authStore | 缺失 | P0 | S4-1 |
| E-05 | 权限绑定变更后按钮权限刷新 | 无 | — | 未执行；同上 | 缺失 | P1 | S4-1 |
| E-06 | 浏览器刷新后菜单与后端一致 | `menu-navigation.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| E-07 | 未知 component/path 被白名单拒绝 | `routeRegistry.test.ts` | 单元 | 通过 | 完整 | P2 | 保持 |
| F-01 | 登录后刷新深层页面 | `menu-navigation.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| F-02 | 未登录直接访问受保护 URL | `auth-login.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| F-03 | 已登录无页面权限直接访问 URL | `audit.spec.ts`、`sessions.spec.ts` | 浏览器 | 通过 | 完整 | P1 | 保持 |
| F-04 | API 401 | 认证测试 | 集成/浏览器 | 通过 | 完整 | P2 | 保持 |
| F-05 | API 403 | `roles-http.spec.ts` | 浏览器 | 通过 | 完整 | P2 | 保持 |
| F-06 | API 422 | 审计页非法时间、后端测试 | 浏览器/集成 | 通过 | 完整 | P2 | 保持 |
| F-07 | API 503 浏览器场景 | 后端故障注入；无浏览器专项 | 集成 | 未执行 | 部分 | P1 | S4-4 |
| F-08 | 网络中断/超时恢复 | 无 | — | 未执行 | 缺失 | P1 | S4-4 |
| F-09 | 连续请求/Refresh single-flight | `ConcurrentRefreshTest`、`auth-refresh.spec.ts` | 集成/浏览器 | 部分通过 | 部分 | P2 | S4-4 |
| F-10 | 恢复网络后重新查询 | 无 | — | 未执行 | 缺失 | P2 | S4-4 |
| F-11 | 多次点击提交去重 | 无专项 | — | 未执行 | 缺失 | P2 | S4-4 |

## 4. 缺口与风险

### P0

1. **菜单/角色变更不刷新认证状态**：`SystemMenusPage`、`SystemRolesPage` 保存成功后未调用 `authStore.reload()`；侧栏与按钮权限可能保持旧值。已复现路径：管理员修改菜单 → 菜单管理页自身刷新正常，侧栏不变。留给 S4-1 修复切片。
2. **目标用户权限/菜单闭环无真实浏览器证据**：A-03/A-04 完全缺失，必须用独立 BrowserContext 重新登录验证 `/auth/me` 与页面。

### P1

- 全量 Playwright 非全绿：3 个测试脚本/数据假设问题（密码长度、菜单名、角色分页），2 个共享库污染问题（超管被降级、动态角色残留）；
- 浏览器 503/网络中断/恢复/重复提交无专项；
- 强制改密、旧 Session 失效的浏览器证据不完整。

### P2

- 共享 `ms_test` 未每轮归一化，已定位的测试隔离问题：
  1. `frontend/e2e/roles.spec.ts` 动态创建 `e2e_ui_${Date.now()}` 角色，未删除；`e2e_seed.php` 的 cleanup 也未覆盖 `e2e_ui_*`，共享库会累积。
  2. `backend/tests/Integration/UserManagementTest.php` 创建随机 `um_role_super_*` 角色，测试开始会清理旧角色，但整个套件结束后仍存在残留风险。
  3. `super_admin.is_super=0` 是本轮观察到的状态异常，**根因尚未确认**，不得推断为某一具体测试或代码。
- 上述问题作为 S4-1 前的测试隔离整改项，本次不修改代码。
- 审计 Smoke 初始失败属于测试数据问题，清理后 16/16 通过；
- 菜单 Seeder 名称与 E2E 断言不一致（`系统` vs `系统管理`）；
- Playwright 角色用例未按 38 条数据/分页处理。

## 5. 后续切片建议（历史计划）

> S4-2–S4-5 不再逐切片开发，已合并为固定范围的 [V1.0 发布验收](v1.0-release-acceptance.md)。

| 切片 | 内容 | 状态 |
|---|---|---|
| S4-1a | 测试数据隔离、超管基线保护 | 已关闭（独立复核通过） |
| S4-1b | 菜单/角色保存后 `authStore.reload()` 与即时刷新 | 已关闭（独立复核通过，`e497e47`） |
| S4-1c | 目标用户独立 BrowserContext 权限/菜单闭环；多角色并集/移除；超管边界 | 已关闭（独立复核通过，`32aca63`） |
| S4-2 | 强制改密、旧 Session、Refresh 宽限/重放、超时 | 合并至 V1.0 发布验收（已通过） |
| S4-3 | 管理动作审计一致性 | 合并至 V1.0 发布验收（已通过） |
| S4-4 | 503/网络中断/恢复/重复提交 | 合并至 V1.0 发布验收（已通过） |
| S4-5 | 完整回归与交付收口 | 合并至 V1.0 发布验收（已通过） |

## 6. 本轮边界

S4-0、S4-1a、S4-1b、S4-1c 已关闭；S4-2–S4-5 已合并至 V1.0 发布验收，未启动；阶段 5 未启动。S4-0 的历史 5 项 Playwright 失败保留，各专项均未重跑全量 E2E。

## 7. S4-1a 测试数据隔离与超管基线保护

| 项 | 值 |
|---|---|
| 功能基线 | `d715e63` |
| 文档起点 | `92c32eb` |
| S4-1a 实施 | `fc4b265` |
| S4-1a 补充修正 | `985bef4`、`863d2bf`、`2e655af`、`5f80da2` |
| 独立复核 | 2026-12-13 通过，S4-1a 已关闭 |
| 状态 | 已关闭（独立复核通过）；S4-1b、S4-1c 已关闭；剩余工作合并至发布验收 |

### 7.1 根因与修复

1. 多个测试类在 `setUp` 全局删除 `sys_role` / `sys_permission` / `sys_menu` / 关联表，结束后未恢复，导致共享 `ms_test` 被逐轮清空或污染：`AuthMeTest`、`RbacCoreTest`、`RoleManagementTest`、`PermissionSyncTest`、`MenuSeederTest`、`MenuIntegrityTest`。
   - 新增测试支持 trait `AuthTableSnapshot`：快照六张表到临时表，测试清空，`tearDown` 精确恢复；`sys_role` 恢复时排除生成列 `super_uniq`。
2. `UserManagementTest::superRoleId()` 在无超管时随机创建 `um_role_super_*`；`testMissingSuperRoleFailsClosed()` 全局把 `is_super=0` 后只恢复单个角色。
   - 改为只接受规范 `super_admin`，异常即失败；不再创建临时超管。
   - 三处超管用户状态修改改为精确快照/恢复原状态；`is_super` 全局变更恢复全部原值。
   - `setUp` / `tearDown` 清理仅限 `tu_um_*`、`um_role_*` 及其 Session/pending/关联。
3. `RoleManagementTest` 改为复用规范超管；审计回滚断言只检查 `fail_role`，不再假设全表为空；新增 `t36.old_*` 权限清理。
4. `e2e_seed.php`：
   - 超管固定使用规范 `super_admin`；不存在/停用/`is_super` 错误时失败退出，不再创建 `e2e_super_role`；
   - 新增 `cleanupDynamicFixtures()`：清理 `e2e_ui_*`、`e2e_page_*`、`e2e_super_role`、`e2e_legacy_role`、`/e2e-%` 菜单，以及 `e2e_user_*`、`e2e_edit_*`、`e2e_create_only_*` 动态用户的 Session/pending/绑定；
   - cleanup 幂等，仅处理明确测试前缀，不触碰 `super_admin`。
5. `roles.spec.ts` 使用稳定 `e2e_ui_role` 并在详情用例前搜索定位；`menus.spec.ts` 用路径 `/system` 定位，不依赖 Seeder 菜单名称。
6. 补充修正 `985bef4`：
   - seed 删除静态 Fixture 用户前，先按旧用户名取旧 ID，清理旧 Session/pending 和 `sys_user_role`，再删用户；修复重建同名用户后旧 Session 成为孤儿的问题；
   - 动态用户/角色/菜单及 `UserManagementTest` 清理全部改字面前缀 `LEFT(column, CHAR_LENGTH(prefix)) = prefix`，避免 `_` 被 LIKE 当通配符；
   - `MenuManagementTest` 增加 `t36_actor_*` 用户/Session/pending 清理和 `/t36/`、`t36_role_*`、`t36.old_*` 断言；
7. 补充修正 `863d2bf`：
   - seed 删除静态 Fixture 角色前，先按 `$roles` 精确代码取旧 ID，清理 `sys_user_role`、`sys_role_permission`、`sys_role_menu`，再删角色；
   - seed/cleanup 共用 `cleanupStaticFixtureRoles()`，移除各角色单独直接删除父记录的绕过路径；
   - 清理历史遗留孤立关联一次，之后连续 seed 不再产生；

### 7.2 超管状态快照

| 时点 | id | code | is_super | status |
|---|---|---|---|---|
| S4-1a 开始时（污染） | `3433` | `super_admin` | `0` | `1` |
| 根因修复并恢复后 | `3730` | `super_admin` | `1` | `1` |
| 全量 PHPUnit 后 | `3730` | `super_admin` | `1` | `1` |
| E2E cleanup 两次后 | `3730` | `super_admin` | `1` | `1` |

说明：污染期间原 `super_admin` 行曾被测试全局删除；修复测试隔离后由官方 `SysRoleSeeder` 在无冲突超管时重建，ID 由 3433 变为 3730。重建后所有测试与 E2E cleanup 均保持同一 ID/身份。

### 7.3 本轮实际测试

| 项 | 结果 |
|---|---|
| 后端全量 PHPUnit | **218 tests / 1038 assertions 通过** |
| UserManagementTest | 17 tests / 71 assertions 通过 |
| MenuManagementTest | 15 tests / 70 assertions；t36 用户/菜单/角色/权限残留均为 0 |
| seed 连续三次 | 旧 Fixture Session/pending 清 0；新 Fixture 正常；无孤立 Session |
| 三次 seed 角色关联 | 静态角色 11、`role_permission=26`、`role_menu=8`、`user_role=11` 稳定；孤立关联 = 0 |
| 反例 `e2eXlimitedXrole` | cleanup 两次后角色及其权限/菜单关联仍存在；验证后已删除 |
| 前缀反例 | `e2eXuserXkeep` 等 6 个相似名称全部保留；真实动态前缀全部清理 |
| 全量后残留 | `um_role_* = 0`、`tu_um_* = 0`、`t36_* = 0`、`super_admin id/is_super/status` 不变 |
| E2E cleanup 两次 | 均输出 `cleaned`；`e2e_ui_*`、动态用户、`/e2e-%` 菜单均为 0 |
| 前端 Vitest | 23 files / 150 tests 通过 |
| TypeScript / ESLint / Build | 通过；0 errors 0 warnings；✓ |
| Playwright roles/users/menus | **13 / 13 通过** |
| 全量 E2E | 本轮未重跑；S4-0 历史结果仍为 28/33 |

### 7.4 未完成

- S4-1c：目标用户真实浏览器、多角色并集、超管边界；
- 强制改密 16 位测试密码属于 S4-2，未处理；
- 全量 E2E 未重跑，S4-0 的 5 项失败保持历史记录。

## 8. S4-1b 菜单/角色变更后的认证状态刷新

| 项 | 值 |
|---|---|
| 功能基线 | `d715e63` |
| 实施提交 | `3af462d` |
| 刷新结果修正 | `7a1fb18` |
| 最终关闭基线 | `e497e47` |
| 状态 | 已关闭（独立复核通过） |
| 后续 | S4-1c 已关闭；S4-2 合并至 V1.0 发布验收，未启动 |

### 8.1 实现

- 新增 `shared/auth/refreshAfterWrite.ts`：包装现有 `useAuth().reload()`，reload 抛出异常或正常结束但返回 false 均告警并返回 false，不反向判定写操作失败；
- `AuthContext.reload()` 改为 `Promise<boolean>`；`AuthProvider` 通过 `reloadAuthWithResult()` 在 Store.reload 完成后读取快照，只有 `authenticated` 才返回 true；未修改 authStore 内部状态机；
- `SystemMenusPage`：创建/编辑/启停/删除成功后调用一次 `reload()`，随后刷新本页列表并展示成功；
- `SystemRolesPage`：角色启停、权限绑定、菜单绑定成功后调用一次 `reload()`；创建角色/改名称不调用；
- 权限/菜单绑定在 API 成功提交后、`detailSeq` 旧请求判断前执行 reload，避免详情请求序号变化跳过认证刷新；
- 未修改 `authStore.reload()`、BasicLayout、Can、后端 API 或权限规则。

### 8.2 浏览器验收

真实后端 + `ms_test`，`s4-1b.spec.ts` **3/3 通过**：

1. 菜单重命名后侧栏立即显示新名称；恢复原名；停用后侧栏立即消失，页面仍可访问；启用后立即恢复。
2. `e2e_roles` 移除自身 `sys.role.create` 后“新建角色”按钮立即消失；恢复后立即出现。
3. 自身角色绑定 `/system` + `/system/roles` 后侧栏立即出现“角色管理”；清空后立即消失。

测试 finally/seed 恢复菜单名称、状态及角色绑定；cleanup 后菜单为 `name=菜单管理, status=1, visible=1`，E2E Fixture 用户/角色为 0。

### 8.3 测试结果

| 项 | 结果 |
|---|---|
| 前端 Vitest | **25 files / 156 tests 通过**（含 reload false、reject、Store error/anonymous 快照） |
| TypeScript / ESLint / Build | 通过；0 errors 0 warnings；✓ |
| S4-1b Playwright | **3 / 3 通过** |
| 后端全量 PHPUnit | **218 tests / 1038 assertions 通过** |
| 全量 E2E | 未重跑；S4-0 历史 28/33 保留 |

### 8.4 未完成

- S4-2 强制改密、旧 Session、Refresh 宽限/重放浏览器闭环未启动；
- S4-3/S4-4/S4-5 未启动。

## 9. S4-1c 目标用户独立 BrowserContext 权限与菜单闭环

| 项 | 值 |
|---|---|
| 功能基线 | `d715e63` |
| 实施提交 | `4faebe2` |
| 补充提交 | `77ca604` |
| 最终基线 | `32aca63` |
| 状态 | 已关闭（独立复核通过） |
| 后续 | S4-2 合并至 V1.0 发布验收，未启动 |

### 9.1 Fixture

| 对象 | 配置 |
|---|---|
| `e2e_s4c_target` | 静态目标用户，初始绑定角色 A+B |
| `e2e_s4c_user_read_role` | `sys.user.read`；菜单 `/system`、`/system/users` |
| `e2e_s4c_role_read_role` | `sys.role.read`；菜单 `/system`、`/system/roles` |

Fixtures 纳入静态用户/角色名单；seed 先按旧用户 ID/角色 ID 清理 Session、pending、`sys_user_role`、`sys_role_permission`、`sys_role_menu`，再重建；cleanup 连续幂等。S4-1b 的 `e2e_roles`/`e2e_menus`、`e2e_users` 未受影响。

### 9.2 独立 BrowserContext 验收

`s4-1c.spec.ts` 使用两个真实独立 `browser.newContext()`：

- Context A：`e2e_users`，通过用户管理页面修改目标用户角色；
- Context B：`e2e_s4c_target`，独立登录、读取 `/auth/me`、侧栏和页面/API。

验证过程：

1. 初始 A+B：`/auth/me` 权限含 `sys.user.read`+`sys.role.read`；菜单含 `/system/users`+`/system/roles` 且无重复；两个页面可达；两个受保护 API 200。
2. 移除 B：`sys.role.read`、`/system/roles` 菜单消失；`sys.user.read` 和用户管理保留；角色 API 403、用户 API 200；直接访问角色页面被拒。
3. 恢复 B：权限、菜单、页面与 API 恢复。
4. 移除 A：`sys.user.read`、`/system/users` 消失；角色权限保留；用户 API 403、角色 API 200；直接访问用户页面被拒。
5. 测试 `finally` 通过现有 API 恢复 A+B 并关闭两个 Context。

### 9.3 超管边界

`SysRolePermissionSeeder` 会为 `super_admin` 绑定全部 `sys.*` 权限，因此不能直接以 `sys.role.bind_permission` 的普通关联证明绕过。补充测试改为：

1. 测试脚本 `e2e_super_permission.php` 先确认规范超管对该权限的精确关联存在；
2. 临时删除 `super_admin + sys.role.bind_permission` 这一条关联，不修改角色 id/is_super/status；
3. 使用 `e2e_super` Token 请求 `GET /system/role-permission-options` → **200**，证明 `is_super=1` 绕过生效；
4. 普通目标用户 → **403**；
5. 匿名 → **401**；
6. 无效 Token → **401**；
7. 有效超管 Token 对仅声明 GET 的同一路径发送 POST → **404**（当前 ThinkPHP 路由实际行为，非 2xx）；
8. 在 finally 中恢复精确关联并断言恢复成功；seed/cleanup 也兜底恢复。

测试后 `super_admin` 仍为 `id=3730, is_super=1, status=1`，`sys.role.bind_permission` 关联已恢复。

### 9.4 测试结果

| 项 | 结果 |
|---|---|
| S4-1c Playwright | **2 / 2 通过** |
| S4-1b 回归 | **3 / 3 通过** |
| 前端 Vitest | **25 files / 156 tests 通过** |
| TypeScript / ESLint / Build | 通过；0 errors 0 warnings；✓ |
| 后端 PHPUnit | **218 tests / 1038 assertions 通过** |
| Fixture | seed/cleanup 连续幂等；S4-1c 用户/角色、E2E 用户/角色、孤立 Session/关联均为 0 |
| `super_admin` | id `3730`、is_super `1`、status `1` 前后不变；临时移除的权限关联已恢复 |
| 角色恢复 | `restoreViaApi()` 校验登录/查询/选项/PUT 状态，并回读目标用户角色集合恰为 A+B |

全量 E2E 未重跑；S4-0 历史 28/33 保留。

### 9.5 未完成

- 原 S4-2–S4-5 已合并为 [V1.0 发布验收](v1.0-release-acceptance.md)，**2026-12-14 验收通过**；
- 公开发布前的 P2-06 许可证/Composer 元数据与 P2-07 分支保护/CI 治理不属于 S4-1c。
