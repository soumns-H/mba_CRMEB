# 阶段四 · S4-0 全系统集成验收基线与覆盖矩阵

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 代码功能基线 | `d715e63` |
| S4-0 前文档基线 | `b459c46` |
| S4-0 执行记录 | `857597b` |
| S4-0 性质 | 基线核验、环境安全检查、覆盖矩阵；不修复业务代码 |
| 状态 | 独立复核通过，S4-0 已关闭 |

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

## 5. 后续切片建议

| 切片 | 优先处理 |
|---|---|
| S4-1 | 菜单/角色保存后 `authStore.reload()`；目标用户独立 BrowserContext 权限/菜单闭环；多角色并集/移除；超管边界 |
| S4-2 | 强制改密 E2E 修正为 6–12 位测试密码；改密后旧 Session、Refresh 宽限/重放、超时浏览器链路 |
| S4-3 | 管理动作审计逐项关联；失败回滚无成功审计；meta 白名单 |
| S4-4 | 503/网络中断/超时/恢复/重复提交；深层刷新与直接 URL 回归 |
| S4-5 | 修完缺口后全量回归，产出 `docs/v1.0-integration-acceptance-report.md` |

## 6. 本轮边界

未修改任何业务代码、测试代码、配置、Seeder、Migration；未修复上述缺口；S4-1 未启动，阶段 5 未启动。测试数据仅做环境切换与一次针对 `um_role_super_*` 的测试角色清理以复跑审计 Smoke。
