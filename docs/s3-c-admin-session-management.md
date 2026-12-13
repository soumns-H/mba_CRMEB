# S3-c 管理员 Session 列表 API + 前端

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `339b7ce` |
| 范围 | 管理员跨用户 Session 查询、只读页面、复用既有撤销接口 |
| 状态 | 实施完成，待审查 |

## 1. 新增 API 契约

`GET /api/v1/system/sessions`，权限 `sys.session.read`。

| 参数 | 约束 |
|---|---|
| keyword | 字符串，≤64；匹配 username / nickname / Session ID |
| status | active / revoked / expired / all，默认 active |
| page | 正整数，默认 1；`IntInput::fits` |
| page_size | 正整数，默认 20，≤100；偏移量 `offsetFits` |

返回：

```json
{
  "list": [{
    "id": "ULID", "user_id": "1", "username": "u", "nickname": "n",
    "status": "active", "login_ip": "127.0.0.1", "user_agent": "...",
    "device_label": "...", "created_at": "2026-12-13T10:00:00Z",
    "last_seen_at": "2026-12-13T10:00:00Z",
    "absolute_expires_at": "2026-12-13T18:00:00Z",
    "ended_at": null, "end_reason": null
  }],
  "total": 1, "page": 1, "page_size": 20
}
```

- `id`/`user_id` 字符串；`username`/`nickname` 可 null；
- 时间统一 UTC ISO-8601；`ended_at`/`end_reason` 可为 null；
- 排序 `id DESC`；总数与分页同一过滤条件；
- Repository 显式字段白名单，不返回 `current_token_hash`、`prev_token_hash`、`rotated_at`、`grace_used` 等内部字段；
- 只读：不开启事务、不锁行、不更新 `last_seen_at`、不写 `audit_read`；
- LEFT JOIN `sys_user`，用户缺失仍保留 Session，但前端不显示强制下线。

## 2. 权限与复用

| 接口 | 权限 |
|---|---|
| `GET /api/v1/system/sessions` | `sys.session.read` |
| `DELETE /api/v1/auth/users/{uid}/sessions/{sid}` | 既有 `sys.session.revoke` |

撤销继续复用 `SessionController::adminDestroy()` / `SessionRevokeService::adminRevoke()`；未修改 pending、breaker、事务、审计和恢复机制。只读用户调用撤销返回 403。

## 3. 前端

`SystemSessionsPage.tsx`：

- 默认有效 Session；状态筛选全部/有效/已撤销/已过期；
- 用户名/昵称/Session ID 关键字；查询/重置/刷新；
- 表格：用户、Session ID、设备、IP、可展开 UA、创建/最近刷新/绝对过期、状态、终止原因、操作；
- 状态中文：有效/已撤销/已过期；终止原因中文映射，未知值原样；
- 仅 active + `Can("sys.session.revoke")` + 有效用户显示强制下线；
- 二次确认展示用户、设备、IP、Session ID；成功不乐观更新，重查当前页；
- 分页、请求序号、错误/空/加载状态；横向滚动。

## 4. 菜单接入

- `menu_components.php`：`system/sessions`，`/system/sessions` protected；
- `SysMenuSeeder`：第 6 个页面，sort 6，幂等；
- `MenuSeederTest`：7 菜单（1 目录 + 6 页面）、超管树 6 子页面；
- `e2e_seed.php`：`e2e_sessions`（读+撤销）、`e2e_sessions_viewer`（只读）、`e2e_session_target`；均按需绑定菜单。

## 5. 测试

```
后端全量:          OK (218 tests, 975 assertions)
AdminSessionQueryTest: OK (5 tests, 39 assertions)
MenuSeederTest:    OK (5 tests, 39 assertions)
HTTP Session 冒烟:  13 通过 / 0 失败
前端 Vitest:       23 files / 150 tests passed
TypeScript/ESLint/Build: 通过
```

HTTP 冒烟覆盖：无 Token 401、只读 200、无 read 403、非法 422、字段/字符串 ID、无 hash 字段、只读 DELETE 403、撤销 200、revoked/admin_revoked。

Chromium E2E（真实后端 + ms_test）：

```
sessions.spec.ts: 3 passed
1. 独立 BrowserContext 登录目标用户产生真实 Session；管理员导航进入、查询并强制下线，已撤销列表显示
2. 只读账号可查看、无按钮；真实 DELETE 返回 403
3. 无 sys.session.read 直接访问被拒绝
```

撤销成功会按 T04 触发持久熔断，读接口短暂 503。E2E 在断言到 503 后调用运维恢复命令（测试辅助 `tests/e2e_recover.php`）再继续查询；生产运维同样使用 `auth:audit-recover`。

## 6. 数据库与边界

- **无数据库迁移/表字段变更**；
- 未修改 T04 正文、认证状态机、Refresh/登录/超时、SessionRevokeService pending/breaker/事务/审计；
- 未新增权限码、批量撤销、统计/导出/轮询；
- 未启动阶段四。
