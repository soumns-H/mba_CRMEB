# 批次 2 最终验收报告 · 认证核心

| 项 | 值 |
|---|---|
| 状态 | **基础设施与安全闭环已完成；批次 2 主体可交付，遗留项明确** |
| 基线 | **`1d732bb`**（R3 一致性 + R4/R4.1 密钥安全） |
| 日期 | 2026-12-11 |
| 测试 | PHPUnit 39 tests / 166 assertions（批次 2 基线；含 BootCheck 3 用例） |

---

## 1. 已交付并验证

| 模块 | 内容 | 验证 |
|---|---|---|
| JWT | RS256 3072、`typ=brandos-access+jwt`、claims 校验、StrictJson 重复键检测 | 单元/集成 |
| 密钥 | Key Registry 加载、摘要缓存、启动自检 | 集成 |
| 登录 | 限流（Redis Lua）、验密、锁内复核、会话上限、审计 | HTTP 冒烟 + 集成 |
| Session | ULID、超时（idle `>=`、absolute）、撤销、归属校验 | 集成 |
| Refresh | S1 轮换、S2 完整轮换（current=N2/prev 保留/rotated_at/grace_used=1）、B4/B5、NULL→503 | `RefreshStateMachineTest`、`RotateGraceTest` |
| 并发 | `proc_open` 双进程同 Token，完整 SHA-256 核对、分支断言、超时回收 | `ConcurrentRefreshTest` |
| 审计失败 | Trigger 注入 → 回滚 + 503 + 熔断 + pending + 恢复 | `AuditFailureInjectionTest` |
| 恢复（R84/R88） | 锁内事实复核、确认/取消/阻塞三态、幂等一致性、post-commit 删除 | `AuditRecoverTest`（15 用例） |
| 密钥生成（R4） | kid 白名单、重复拒绝、`O_EXCL`、Registry 原子替换、并发同名仅一成功 | `KeyStoreTest`（6 用例） |
| HTTP 主链路 | login → sessions → logout → 强制改密门禁 | 10/10 冒烟 |

## 2. R3 一致性闭环

在线与恢复路径现已统一：

- `result = success`（HTTP 仍返回 401）
- `meta.reason` / `pending.end_reason` / Session `end_reason` 均为 `replay_detected`
- `pending.actor_user_id` 在线写入，恢复核对使用
- pending 在业务事务提交后独立删除
- 崩溃恢复用例（业务已提交、pending 残留）可收敛并解除熔断

## 3. R4 密钥安全

| 项 | 结果 |
|---|---|
| kid 白名单 | `^[a-z0-9][a-z0-9._-]{0,63}$` |
| 重复 kid | 拒绝，Registry 不变 |
| 覆盖已有密钥 | `fopen(..., 'x')` 拒绝 |
| Registry 原子性 | `tempnam` + `rename` |
| 失败清理 | 删除已创建密钥与临时文件 |
| 并发同名 | 恰好一个成功，Registry 仅一条 |
| 私钥权限 | 0600；`keys/` 仍被 git 忽略 |

## 4. 未验证项（不计入通过）

| 项 | 说明 |
|---|---|
| D05 / E03 锁内快照注入 | 未实现安全注入点；并发仅提供间接证据 |
| 多 pending 并发恢复 | 未构造 |
| `admin_revoke` 恢复 | 批次 3 |
| 真实在线请求后强杀进程 | 崩溃用例为构造数据库状态，非真实 kill |
| Gitee 远端独立核验 | 以推送记录为准，未二次读取 |

## 5. 环境说明

- MySQL 8.0.12 以 `--skip-log-bin` 启动（`binlog.000093` 缺失导致默认启动失败）
- Redis 由 `E:\redis\redis-server.exe` 启动
- 测试固定 `ms_test` + Redis DB 15，执行后 `.env` 恢复

## 6. 结论

批次 2 的认证核心、审计熔断、恢复协议与密钥管理均已落地并有可复现测试。未验证项已在第 4 节明确列出，不视为通过。可进入批次 3（RBAC）或按需先补 D05/E03。

---

## 7. R4.1 密钥安全收尾（补充）

| 项 | 实现 |
|---|---|
| Registry 跨进程互斥 | 锁文件 + `flock(LOCK_EX)`，不同 kid 并发不丢记录 |
| 完整写入 | `fwrite` 循环累计，`fflush` + 字节数比对，短写即失败 |
| 私钥权限时机 | 创建后、写入内容前立即收紧 |
| POSIX | 目录 0700、私钥 0600，`assertSecure` 校验 |
| Windows | `icacls` 移除继承与 Everyone/Users/Authenticated Users，`assertSecure` 校验 |
| 启动自检 | `AppService::boot()` → `BootCheck::assertKeyPermissions()`，不满足即抛错（fail-closed） |

测试：`KeyStoreTest` 9 用例 / 22 断言（含不同 kid 并发保留双记录、宽权限拒绝、生成后权限合规）。

未验证：短写/写失败注入未做（无安全注入点，未构造伪测试）。