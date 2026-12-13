# S3-b 审计日志前端与导航接入

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `6d4c182` |
| 范围 | 审计只读页面、API 封装、路由/菜单接入、测试 |
| 状态 | 实施完成，待审查 |

## 1. API 契约（未修改后端）

`GET /api/v1/system/audit`，前端经 `authorizedClient` 请求 `/system/audit`，权限 `sys.audit.read`。

- 查询参数：`from`、`to`、`event_type`、`actor_user_id`、`request_id`、`page`、`page_size`；
- 空过滤参数不发送；分页按服务端返回为准；
- `id`、`actor_user_id` 字符串；`actor_user_id` 可为 null；
- `meta` 对象或 null；不展示 `user_agent` 等未返回字段。

## 2. 页面

`SystemAuditPage.tsx`：

- 查询区：开始/结束时间（`datetime-local`）、事件类型、操作者 ID、Request ID、查询/重置；
- 本地时间转 UTC `Z` 提交，展示转本地时间；
- 默认最近 7 天；前端校验时间顺序、90 天跨度、event_type/actor/request_id；
- 表格：时间、事件、操作者（null=未登录）、目标类型/ID、结果、Request ID、IP、可展开 meta JSON；
- 分页：上一页/下一页、页码/总页数/总条数、20/50/100；
- 查询按钮触发，请求序号防止旧响应覆盖；
- 403/422/503 统一错误提示，失败不显示成功/空结果误报；
- 新查询开始即清空旧结果；校验失败/请求失败不保留旧表格与旧分页，错误状态不渲染表格/分页。

## 3. 路由与菜单接入

- `routeRegistry.tsx`：`system/audit` → `/system/audit`，权限 `sys.audit.read`；
- `config/menu_components.php`：新增 `system/audit`，`/system/audit` 加入 protected_paths；
- `SysMenuSeeder`：`/system` 下新增审计菜单（sort 5），保留运营字段，幂等；
- `MenuSeederTest`：基础菜单 6（1 目录 + 5 页面）、超管树 5 子菜单、审计路径/组件/权限断言；
- `e2e_seed.php`：`e2e_audit` + `e2e_audit_role`，仅 `sys.audit.read`，绑定根与审计菜单；超管菜单/权限同步。

## 4. 测试

```
后端全量:      OK (213 tests, 928 assertions)
MenuSeederTest: OK (5 tests, 35 assertions)
HTTP 审计冒烟:  16 通过 / 0 失败
前端 Vitest:    22 files / 145 tests passed（审计 10 tests）
TypeScript:     exit 0
ESLint:         0 errors / 0 warnings
Build:          ✓ built
```

Chromium E2E（真实后端 + ms_test）：

```
audit.spec.ts: 3 passed
1. e2e_audit 从导航进入；默认查询、event_type 过滤、meta 展开、page_size 切换
2. 无 sys.audit.read 直接访问被拒绝
3. 非法时间范围显示错误且不误报成功；旧表格/旧分页不再显示
```

## 5. 已知限制

- 仅只读查询；无导出、统计、实时刷新、编辑/删除；
- 操作者仅展示用户 ID，不补查用户名；
- 浏览器级 503 未单独造场景，统一错误处理由现有规范覆盖；
- 未启动 S3-c。

## 6. 边界

未新增审计 API、未改 AuditQueryService/Repository/Writer、未改权限与 RouteAccess、未新增表/字段/Migration。
