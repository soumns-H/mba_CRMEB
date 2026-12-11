# B3-S 验收报告 · 管理员单会话撤销与恢复协议

| 项 | 值 |
|---|---|
| 基线 | `f25f7ae`（B3-3-H）→ 本轮 B3-S |
| 设计依据 | T04 v1.0 §7.5.2–§7.5.5、§10.3（未修改） |
| 日期 | 2026-12-11 |
| 结论 | 在线撤销、恢复协议、HTTP 16 项验收通过；并发恢复与异常计数已验证 |

---

## 1. 实现范围

| 文件 | 内容 |
|---|---|
| `app/auth/Service/SessionRevokeService.php` | 管理员撤销：预检 → `trip` 登记 pending+breaker → User/Session 锁 → 审计同事务 → 提交 → 删除 pending |
| `app/auth/Controller/SessionController.php` | 新增 `adminDestroy` |
| `route/auth.php` | `DELETE /api/v1/auth/users/:uid/sessions/:sid`（`sys.session.revoke`） |
| `app/auth/Command/AuditRecoverCommand.php` | `admin_revoke` 恢复分支；pending 与审计一致性核对；异常路径累计 `attempts` |
| `app/auth/Repository/PendingOpRepository.php` | `incrementAttempts()` |

## 2. 终态处理

| 场景 | Session | 审计 meta |
|---|---|---|
| active | `revoked/admin_revoked` | `{reason: admin_revoked}` |
| 已终止 | 保留原 `status` 与 `end_reason` | `{reason: already_terminated, from_reason: <原值>}` |

## 3. 熔断与 pending（T04 原方案）

- 在线撤销成功后 **不** 在 HTTP 内改写 healthy；`auth:audit-recover` 在冷却后释放。
- 删除 pending 失败不回滚已提交业务，由恢复命令通过一致性核对清理。
- blocked（用户/Session 缺失、归属不一致、actor 缺失、pending 字段异常、时间异常）保留 pending 与 tripped，并累计 attempts。

## 4. 测试证据

| 套件 | 结果 |
|---|---|
| `AdminRevokeTest`（含篡改 pending 字段、有/无审计、request_id 非法） | 14 tests / 61 assertions |
| `AdminRevokeAttemptsTest`（异常计数 / 计数失败 + CLI 告警 / blocked） | 3 tests / 19 assertions |
| `AdminRevokeConcurrentRecoveryTest`（ready/GO barrier 两 Worker） | 1 test / 8 assertions，双退出码 0、单条审计、pending=0、healthy |
| 全量 PHPUnit | **92 tests / 377 assertions** |

### HTTP 验收（`http_admin_revoke_smoke.php`）

16 项 / 17 次断言全部通过，覆盖：普通管理员与超管身份分离、active 撤销、字段与审计、pending 清理、CLI 释放、already_terminated + from_reason、401/403/404×3、审计失败 503 回滚与 CLI 恢复。

## 5. 未验证项（不计入通过）

| 项 | 说明 |
|---|---|
| 真实进程 kill 后的崩溃恢复 | 使用数据库状态构造模拟（业务已提交、pending 残留），非真实 kill |
| `attempts` 更新的独立触发路径 | 仅通过 Trigger 注入验证，未覆盖数据库不可用场景 |
| B3-3 遗留：`perm:sync` 1062/1213/1205 注入 | 未测 |
| B3-2 遗留：真实角色菜单 HTTP E2E、权限变更实时生效 | 未测 |
| D05/E03 锁内快照、短写注入、多 pending 调度优化 | 未测（按计划保留） |

## 6. 结论

B3-S 在线撤销与恢复协议已实现并通过 16 项 HTTP 验收与并发/计数专项测试；未验证项未计入通过。批次 3 可进入最终汇总验收。
