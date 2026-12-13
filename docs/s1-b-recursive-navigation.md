# S1-b 前端递归导航与空状态

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `b0c216d` |
| 范围 | 前端导航解析、递归展示、空状态区分；未改后端/Seeder/RBAC |
| 状态 | 待验收 |

## 1. 实现

### 1.1 递归菜单解析

`frontend/src/app/routeRegistry.tsx`：

- `NavNode = NavLeaf | NavGroup`，分组 children 可为分组或叶子；
- `buildMenuNavDetailed(menus)` 递归解析到任意深度（后端仍限制 3 层）；
- 未知 component / path 不匹配 → 跳过并记录诊断（不动态加载）；
- 未知 type、children 非数组 → 跳过并记录 `malformed`；
- 同一 path 去重；
- 目录无合法子节点时整棵子树不渲染；
- 保留 `buildMenuNav()` 兼容旧调用，返回分组数组。

### 1.2 布局与空状态

`frontend/src/layouts/BasicLayout.tsx`：

- 递归渲染分组，二级目录缩进并带分组标题；
- 空状态区分：
  - `menus.length === 0` → 「暂无已授权菜单，请联系管理员为账号绑定菜单」；
  - 有菜单但全部无法映射 → 「菜单数据无法映射到已注册页面，请联系管理员检查菜单配置」；
  - 存在被忽略项 → 额外显示「已忽略 N 个无效菜单项」；
- 认证加载/失败由 `RequireAuth` 处理（加载中 / 认证服务错误 + 重试 / 未登录跳转），不再混为“暂无菜单”。

## 2. 验证

### 2.0 第一阶段：开发库真实 `/auth/me` 基线（先验证，后改代码）

使用临时用户（绑定 `super_admin`，验证后已删除）在真实 Chromium 中登录开发库：

| 项 | 结果 |
|---|---|
| 环境 | 前端 5173 / 后端 8000 / `management_system` |
| `GET /api/v1/auth/me` | **200** |
| 用户 | 临时用户（已清理，不记录密码/Token/Cookie） |
| 权限数量 | 19 |
| 菜单根节点 | 1 个：`系统管理`（id=1, parent_id=0, type=directory, path=/system） |
| 子节点 | 用户管理 / 角色管理 / 菜单管理 / 权限清单（均为 menu，parent_id=1） |

脱敏证据：[docs/evidence/s1-b/auth-me.json](evidence/s1-b/auth-me.json)。

结论：接口已返回完整菜单树，继续前端导航修改。

### 2.1 单元测试

```
前端 Vitest: 20 files / 122 tests passed
TypeScript:  exit 0
Lint:        0 errors / 0 warnings
Build:       ✓ built
```

新增用例：三级目录递归、父目录无合法子节点隐藏、重复 path 去重、未知组件/类型诊断、children 非法诊断、排序保持、空菜单 vs 数据无法映射。

### 2.1.1 认证/菜单加载失败状态

`authStore.reload()` 修正：只有明确 401/未认证才清 Token 并转匿名；`503`/网络/CSRF 等依赖故障保留 Token，进入 `status=error`，由 `RequireAuth` 显示错误与「重试」按钮，不再被误判为空菜单或未登录。

### 2.2 开发库真实浏览器验证

使用临时用户（绑定 `super_admin`，验证后已删除）在开发库执行：

| 项 | 结果 |
|---|---|
| `GET /api/v1/auth/me` | **200** |
| `menus` 根节点数 | 1 |
| 根节点名称 | 系统管理 |
| 侧栏链接 | 用户管理 / 角色管理 / 菜单管理 / 权限清单 |
| 点击「用户管理」 | 进入 `/system/users`，标题正确 |
| 页面刷新后 | 菜单仍完整显示 |

临时用户、会话、角色绑定及该用户审计记录已清理；未修改任何菜单数据。

### 2.3 Chromium E2E（ms_test）

```
menu-navigation.spec.ts: 4 passed
1. 超管显示 4 个菜单，可进入四个页面；刷新后仍显示
2. 未绑定菜单的用户显示「暂无已授权菜单」且无链接
3. `/auth/me` 503 时显示可重试错误，不显示空菜单；重试后菜单恢复
4. 受限用户只显示已授权菜单；直接访问受限页面被拒绝
```

## 3. 限制与说明

- 后端组件白名单限定 4 个固定页面，无法在真实环境创建三级“页面”菜单；三级递归由 Vitest 覆盖，E2E 覆盖真实两级系统菜单与刷新恢复。
- 未修改后端三级限制、MenuResolver、RBAC 或 Seeder。
- “无菜单绑定”和“正常空菜单”目前共用同一条空状态文案；后端 `/auth/me` 未提供角色/绑定元数据，前端无法区分两者，文案选择覆盖两种情况的「暂无已授权菜单」。

## 4. 未做

- S1-c Seeder `parent_id` 保护；
- 阶段 2–5。
