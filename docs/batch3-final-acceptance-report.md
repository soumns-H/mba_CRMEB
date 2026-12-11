# 批次 3 最终验收报告 · RBAC 核心与管理员撤销

| 项 | 值 |
|---|---|
| 阶段集合 | B3-1、B3-2、B3-3、B3-3-H、B3-S、B3-S-H、B3-S-F、B3-FINAL-FIX |
| 设计基线 | T02 v0.2.4、T03 v0.6、T04 v1.0（均未修改） |
| 日期 | 2026-12-11 |
| 全量测试 | **91 tests / 372 assertions** |
| HTTP 冒烟 | 认证 ALL PASS / 审计 16/16 / 管理员撤销 17/17 |
| Composer audit | 无已知漏洞 |

---

## 1. 各阶段交付

| 阶段 | 交付 | 证据 |
|---|---|---|
| B3-1 | `PermissionResolver`、`PermissionAuthorizer`、`RouteAccess` 描述符、`AccessGuard` 权限分支 | `RbacCoreTest` 8/21 |
| B3-2 | `GET /auth/me`、`MenuResolver`（去重/过滤/补父链/环检测/三层） | `AuthMeTest` 8/29；HTTP 冒烟含 `/auth/me` |
| B3-3 | `PermissionCatalog`、`PermissionSynchronizer`、`perm:sync`、审计查询 API | `PermissionSyncTest` 9、`AuditQueryTest` 10/50 |
| B3-3-H | 严格 ISO-8601、UTC 审计时间、审计 HTTP 冒烟 | 审计冒烟 16/16 |
| B3-S | `SessionRevokeService`、管理员撤销路由、`admin_revoke` 恢复 | `AdminRevokeTest` 13/56 |
| B3-S-H | 16 项 HTTP 验收、每例 CLI 释放熔断 | 管理员撤销冒烟 17/17 |
| B3-S-F | pending 一致性、attempts、并发恢复 | `AdminRevokeAttemptsTest` 3/19、`AdminRevokeConcurrentRecoveryTest` 1/8 |
| B3-FINAL-FIX | pending 声明校验前置（有/无审计两条路径）、真实 barrier 并发、CLI 告警断言 | 上述套件回归通过 |

## 2. 已通过（有实测证据）

- RBAC 权限并集、禁用角色、废弃权限、超管审计 fail-closed、权限不足 403
- 菜单合并去重、父链补齐、父级权限过滤、隐藏/禁用/缺失父/环、三层限制、字段契约
- `perm:sync` 首次/幂等/更新/恢复/废弃/非法声明拒绝、角色绑定不变
- 审计查询默认窗口、边界、过滤、分页、排序、字段类型、`audit_read`、审计失败不阻断
- 管理员撤销 active / 已终止、审计字段、pending 先行、熔断、CLI 恢复、并发恢复单审计
- attempts 异常路径 5 次上限、计数失败告警、blocked 计数
- R3 `replay_candidate` 恢复回归（`AuditRecoverTest` 15/51）

## 3. 已实现但未做专项实测

| 项 | 风险 | 阻塞 V1.0 |
|---|---|---|
| 多 pending 混合调度 | 单条异常不影响其他条（已有循环隔离），但未做混合压测 | 否 |
| `already_terminated` 的 `from_reason` 异常分支 | 已按 blocked 处理，未构造缺失值用例 | 否 |

## 4. 明确未验证

| 项 | 影响 | 阻塞 V1.0 |
|---|---|---|
| `perm:sync` 1062/1213/1205 注入 | 事务重试策略未用故障验证 | 否（代码含重试/失败路径） |
| 真实角色菜单数据的 `/auth/me` HTTP E2E | Service 已测，HTTP 仅空数据用户 | 否 |
| 角色权限变更后下一请求实时生效（HTTP） | 每次查库，无缓存；未做 HTTP 断言 | 否 |
| 真实进程 kill 崩溃恢复 | 使用数据库状态构造，非 kill | 否 |
| attempts 更新遇真实数据库不可用 | 仅 Trigger 注入 | 否 |
| D05/E03 锁内快照注入 | 并发仅间接证据 | 否（记录为技术债） |
| KeyStore 短写注入 | 无安全注入点 | 否 |
| 多 pending 调度优化 | 性能层面 | 否 |

## 5. 冻结设计遵守

- 未修改 T02/T03/T04 文档
- 未新增 Migration / 数据表
- `permission` 路由默认拒绝；菜单不参与 API 授权
- 熔断释放仅由 CLI；HTTP 不写 healthy
- 审计 meta 严格白名单

## 6. 结论

批次 3 功能与安全边界均已实现，关键路径有实测证据；未验证项已逐项列出且不阻塞 V1.0。建议签署「有条件通过」，条件为第 4 节未验证项在后续专项中补齐。
