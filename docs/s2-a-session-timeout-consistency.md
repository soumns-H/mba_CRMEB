# S2-a Session 超时语义与终止原因一致性

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `befe4d3` |
| 范围 | Session 空闲/绝对超时、`last_seen_at`、`end_reason`、`session_timeout` 审计 |
| 状态 | 实施完成，待验收 |

## 1. 设计核对

### 1.1 `last_seen_at` 写入点（全仓核对）

| 位置 | 场景 | 结论 |
|---|---|---|
| `LoginService::login()` | 创建 Session 时初始化 | 保留 |
| `SessionRepository::rotate()` | Refresh current 正常轮换 | 保留 |
| `SessionRepository::rotateGrace()` | Refresh 宽限轮换 | 保留 |
| `SessionRepository::useGrace()` | 宽限使用 | 保留 |
| `SessionService::validate()` | 普通认证请求 | **删除 `touch()`** |
| 其他业务请求 | — | 未发现 |

### 1.2 超时路径

| 路径 | 位置 | 处理 |
|---|---|---|
| 普通认证请求 | `SessionService::validate()` | 疑似超时 → 事务 + 行锁 → 重读 → 复核 → 终止 + 审计 |
| Refresh | `RefreshService::refresh()` | 用户锁 + Session 锁内判定 → 终止 + 审计 → 401 |
| 登录 | `LoginService::login()` | 用户锁内锁定该用户过期 Session → 逐条终止 + 审计 → 再建新会话 |

`end_reason`：绝对优先 `absolute_timeout`，否则 `idle_timeout`；状态统一 `expired`。已终止 Session 不覆盖原因。

### 1.3 请求审计上下文方案

`SessionValidatorInterface` 保持 `validate(string $sid, int $userId)` 不变；`SessionService` 不依赖 `think\Request`。

- `AccessGuard` 在调用 `validate()` 前，将当前请求的 `request_id / ip / user_agent` 绑定为容器实例 `AuditContext`；
- `SessionService` 仅在需要写 `session_timeout` 时通过 `app(AuditContext::class)` 读取；未绑定（直接 Service 测试/CLI）使用 `AuditContext::background()`；
- 每次请求由中间件覆盖绑定，无静态变量、无跨请求可变状态。

## 2. 代码变更

| 文件 | 变更 |
|---|---|
| `SessionService.php` | 删除普通请求 `touch`；`>`→`>=`；疑似超时加锁复核；`session_timeout` 审计；审计失败回滚 503 |
| `SessionRepository.php` | 新增 `expire()`（`status=expired` + 原因）、`lockExpiredForUser()`；删除 `markExpired()` |
| `RefreshService.php` | 超时拆分绝对/空闲原因；`expire()`；同事务审计；审计失败回滚 503 且不触发 pending/熔断 |
| `LoginService.php` | 逐条锁定/终止过期 Session 并审计；会话上限原因改为合法 `concurrency_evicted` |
| `AccessGuard.php` | 绑定请求级 `AuditContext` |
| `AuditContext.php` | 新增请求审计上下文值对象 |

## 3. 测试

`SessionTimeoutTest`：**13 tests / 58 assertions**

- 空闲 29:59 有效，且普通请求不更新 `last_seen_at`；
- 空闲 30:00 整 → 401 + `expired/idle_timeout` + 审计 `{"reason":"idle_timeout"}`；
- 绝对到期（同时空闲超时）→ `absolute_timeout`；
- 已终止 Session 原因不被覆盖；
- 审计失败 → 503，终止回滚，Session 仍 active；
- Refresh 空闲超时 → `idle_timeout` + 审计，pending 不增加；
- Refresh 超时审计失败 → 503，终止回滚，pending 不增加；
- 登录时逻辑过期 Session → 逐条终止 + 审计；
- 登录审计失败 → 过期终止与新建会话整体回滚；
- Refresh 绝对超时 → `absolute_timeout`；
- 并发：普通请求等待 Session 锁期间 Refresh 更新 `last_seen_at`，锁内复核后不误终止。

回归：

```
后端全量: OK (184 tests, 797 assertions)   （ms_test）
HTTP Smoke: ALL PASS（失败 0）
RefreshStateMachineTest / ConcurrentRefreshTest 包含于全量
```

## 4. 历史数据

只读统计：

| 数据库 | `end_reason='timeout'` 行数 |
|---|---|
| `management_system`（开发） | 5 |
| `ms_test` | 0 |

历史行未修改；未新增 Migration。代码侧已无 `end_reason='timeout'` 写入；`AuditEventValidator` 的 `session_revoked` meta 枚举仍保留历史值以兼容既有审计解析，不是写入路径。

## 5. 未做

- 未修改 JWT / Refresh 非超时状态机 / 限流 / pending-Breaker 协议 / Migration / 前端；
- 未处理 S2-b（登录异常 503 映射）、S2-c、S2-d；
- `SessionController` 本人撤销仍使用 `user_revoke`（历史值，不在本切片超时范围，记录待后续评估）。

## 6. S2-a-FIX：锁内时间口径

T04 §1.3 要求锁内复核用例不得复用进锁前时间。修正：

- `RefreshService`：删除事务前的 `now/utc`；在取得 `sys_user` 锁与 `auth_session` 锁并确认 active 后调用 `Clock::now()`，同一快照用于绝对/空闲判断、宽限窗口与轮换写入。
- `LoginService`：删除事务前的 `now/utc`；先锁用户、再 `lockActiveForUser()` 锁定全部 active Session，之后取当前时间判断过期、写新会话与绝对过期时间。

确定性验证（独立 Worker + 文件 Clock + 主连接持锁）：

- Refresh：T0 时未过期；Worker 在用户锁上等待；期间时钟推进到 T0+1800 后提交；Worker 用锁内时间判定 `idle_timeout`，不签发新 Refresh。
- Login：T0 时未过期；Worker 等待用户锁；时钟推进到 T0+1800 后提交；旧 Session 终止并审计，新 Session 的 `created_at/last_seen_at/absolute_expires_at` 均使用 T0+1800。
