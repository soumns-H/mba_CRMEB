# T04 · 身份认证与授权核心服务详细设计（v1.0 · 定稿）

| 项 | 值 |
|---|---|
| 版本 | **v1.0 · 定稿**（终审：有条件通过，F01–F08 已收口） |
| 上一版 | v1.0-rc6（终审：有条件通过） |
| 状态 | **设计冻结（内容不变）**。实施状态：认证核心、RBAC、审计已于批次 2 实施并验收，见 [batch2-final-acceptance-report.md](batch2-final-acceptance-report.md) |
| 上游 | T02 v0.2.4、T03 v0.6（8 表 66 字段，不因 T04 改动） |
| T04 自有新增 | `auth_audit_log`、`auth_runtime_state`、`auth_pending_op` 三张表 + `sys.audit.read` 权限码 |
| 基线完整性 | **本文档自包含**：不依赖"同 vX"拼接；T04 全部设计在此 |

## v1.0-rc5 → v1.0-rc6 差异清单

| # | 级别 | 修改项 | rc5 | rc6 |
|---|---|---|---|---|
| **R99** | **P0（结构简化）** | 熔断状态存储 | `runtime/auth/` 文件协议（`healthy.ok` + `UNHEALTHY` + sidecar 锁 + 目录 fsync） | **数据库表** `auth_runtime_state` + `auth_pending_op`；行锁 + 事务；跨平台一致 |

**触发原因（S1 实测）**：本机 Windows 上 PHP **无法打开目录流做 `fsync`**（`fopen($dir,'r')` 失败），文件方案承诺的"落盘可验证"在该平台不成立；同时实测 `flock` 排他锁可保证并发写不丢失（800/800，对照组 246/800）。

**净效果**：删除约 200 行文件协议（锁文件、原子替换、fsync 顺序、bootstrap、哨兵人工清除），改为两张表 + 行锁；Windows/Linux 同一套实现。

## v1.0-rc4 → v1.0-rc5 差异清单

| # | 级别 | 修改项 | rc4 | rc5 |
|---|---|---|---|---|
| **R91** | **P0** | 熔断状态协议 | 无锁读 + 重建哨兵失败即"保持 503" | **放行凭证 `healthy.ok`**：HTTP 只有持有效凭证才放行；**解除熔断必须最后写凭证**，中间状态天然 503 |
| **R92** | **P0** | 双重持久化失败 | 未定义 | **台账优先**（凭证靠 `ledger_hash` 自动失效）；台账失败 → 哨兵；都失败 → 503 + critical + 部署层摘流量 |
| **R93** | P1 | Cookie 验收矛盾 | Y 要求"检测 Domain Cookie" | Y 改为"重复/非法/错误名称拒绝"；**Domain 属性不可检测**，子域隔离为部署前提 |
| **R94** | P1 | 配置命名 | `AUTH_KEY_DIR` 与 `JWT_KEY_DIR` 并存 | 统一为 **`JWT_KEY_DIR`**，覆盖 Registry/私钥/轮换/自检 |
| **R95** | P1 | 恢复目标缺失 | `admin_revoke` 未定义缺失分支 | Session/User/归属/操作者异常 → **保留 pending + 熔断 + 人工**，不改写 `actor_user_id` |
| **R96** | P1 | 锁获取失败 | 未定义 | HTTP 共享锁失败/超时 → **直接 503**，禁止无锁读；CLI 长持锁有上限 |
| **R97** | P1 | 恢复事务语义 | 未写隔离级别 | 初始查询仅为优化；锁后 `FOR UPDATE` 读**最新已提交**；初始命中路径也需在锁内复核终态 |
| **R98** | P1 | Cookie/配置/`meta`/Seeder/契约收尾 | 分散缺失 | Cookie 名称单一配置源 + 启动自检；`meta` 字段级类型；Seeder 补两项；§10 引用 T01 envelope |

## v1.0-rc3 → v1.0-rc4 差异清单

| # | 级别 | 修改项 | rc3 | rc4 |
|---|---|---|---|---|
| **R88** | **P0** | 在线与恢复判定顺序 | 在线先判时钟；恢复先判 Session/用户 | 统一为：Session → 用户 → 摘要 → 超时 → rotated_at/Δ → 宽限；已终止不再被时钟拦截；**禁用→取消候选**，缺失→保留；CLI 不做业务清理 |
| **R89** | P1 | 并发恢复复核 | 锁前查一次 operation_id | **锁后用 `FOR UPDATE` 复查**，出现记录即走完整核对，不沿用旧快照 |
| **R90** | **P0** | 熔断读写原子性 | HTTP 无锁读、CLI 直接删哨兵 | HTTP **共享锁**读三项；CLI **排他锁**至 fsync 完成；哨兵创建/删除均须文件+目录持久化；删除后 fsync 失败则重建 |

## v1.0-rc2 → v1.0-rc3 差异清单

| # | 级别 | 修改项 | rc2 | rc3 |
|---|---|---|---|---|
| **R84** | **P0** | 候选意图恢复 | 只重判 hash_slot/Δ/B9 | **重跑完整 B1–B11 事实检查**；只有 B9 真成立才撤销；其他终态一律取消候选且不写重放审计 |
| **R85** | **P0** | 人工恢复流程 | 备份后"删除台账/哨兵" | **禁止先删台账**：先冻结 → 备份只读 → 逐条核对 → 重建 pending → 恢复命令解除 |
| **R86** | P1 | Cookie 解析 | "扫描原始头统计名称" | 明确**按 Cookie Pair 语法解析、精确名匹配**；禁止子串搜索；格式不合法即拒绝 |
| **R87** | P1 | `session_revoked` 失败策略 | 未区分三种来源 | 普通 logout / T04 检测禁用 / 管理员撤销，三者 pending 与失败策略分开 |

## v1.0-rc1 → v1.0-rc2 差异清单

| # | 级别 | 修改项 | rc1 | rc2 |
|---|---|---|---|---|
| **R74** | **P0** | `rotated_at` 适用范围 | 对所有刷新请求算 Δ | 仅 `hash_slot=prev` 才判 B9/时钟；`current` 不判；`prev` 且 `rotated_at` 为空 → 数据异常 503；**禁止把 NULL 当 0** |
| **R75** | **P0** | 取消候选意图 | 步骤④无条件写审计 | 取消分支**不写 `refresh_replay`**、提交空事务、删 pending；在线与恢复一致 |
| **R76** | **P0** | 管理员撤销正常路径 | 只在恢复里定义两种终态 | 正常事务同样处理 `already_terminated` + `from_reason` |
| **R77** | **P0** | 恢复核对字段 | `SELECT` 未取 `meta` | 查询含 `meta`，并核对 `reason` / `from_reason` 与终态一致 |
| **R78** | **P0** | Cookie 可检测边界 | 声称能识别 Domain Cookie | **明确不可检测**：只统计原始 Cookie 头中同名出现次数；域隔离属部署边界 |
| **R79** | **P0** | 哈希条件更新 | 普通 `=` 比较 | **二进制比较** `CAST(... AS BINARY)`；明确在登录事务提交后执行 |
| **R80** | P1 | 登录锁清单 | §12 仅 `sys_user` | 改为 `sys_user → auth_session` |
| **R81** | P1 | `user_disabled` 语义 | T04 检测到禁用也记 user_disabled | T04 侧记 `session_revoked` + `meta.reason=user_disabled`；`anomaly=user_missing` |
| **R82** | P1 | §5.3 与 §7.5.4 顺序 | §5.3 先熔断后解析；未说明自身请求放行 | 与 §2.2.5 对齐；**已登记 pending 的本次请求可继续完成**，其余阻断 |
| **R83** | P1 | `UNHEALTHY` 解除 | 只写"存在即 503" | 明确清除者、清除前检查、目录 fsync、失败保持、人工升级路径 |

| 实施授权 | ❌ 未授权 |

## v0.9 → v1.0-rc1 差异清单

| # | 级别 | 修改项 | v0.9 | v1.0-rc1 |
|---|---|---|---|---|
| **R67** | **P0** | 事件字典失败策略 | §7.2 仍是"回滚 → 503 + 熔断" | 与台账范围对齐：**只有两类进入持久熔断**；其余回滚 503、**不建 pending、不留熔断** |
| **R68** | **P0** | 熔断检查顺序 | 先 `public` 放行，再检查熔断（可被绕过） | **先解析类型 → 再检查熔断 → 才 `public` 放行**；§5.3 同步为全局前置 |
| **R69** | **P0** | 负时间差登记 | 阶段一按 `!grace_ok` 登记候选（会把时钟回拨误当重放） | 阶段一**先算 Δ**：Δ<0 → 时钟异常 503，**不登记**；Δ≥0 才判 B9；恢复遇时钟异常**保留 pending 等待** |
| **R70** | **P0** | 管理员撤销的终态归因 | 只写"不覆盖归因"，未定义审计语义 | 分两种结果：active→`admin_revoked`；已终止→`already_terminated` + `from_reason`；台账 `end_reason` 定义为**期望原因** |
| **R71** | P1 | Cookie 名称与子域边界 | 生产名与检测名不一致；`__Secure-` 被当作域隔离 | 生产/开发**两套完整名称**，下发/解析/去重/清除共用；**V1.0 禁止不可信子域**；重复 `__Secure-ms_rt` 一律拒绝 |
| **R72** | P1 | JWT 过期边界 | `now > exp+30` 才过期（与库实现冲突） | 对齐库：**`now >= exp+30` 即过期**；验收改为 exp+29 接受、exp+30 拒绝 |
| **R73** | P1 | 一致性补丁 | 改密锁清单缺 Session；`needs_rehash` 会覆盖并发新密码 | §12 补双表锁；重算哈希改为**条件更新**（旧哈希仍一致才写） |

## v0.8 → v0.9 差异清单

| # | 级别 | 修改项 | v0.8 | v0.9 |
|---|---|---|---|---|
| **R60** | **P0** | 意图类型与恢复判定 | 恢复一律按 `revoke_session` 执行 | 区分 **`replay_candidate`**（恢复时**重判 B9**，不中则取消）与 **`admin_revoke`**（明确撤销，直接完成）；台账记录原始 Token 摘要 |
| **R61** | P1 | 恢复一致性核对 | 仅 1062 路径核对 | **所有"已存在 operation_id"路径**统一核对 7 项并校验 Session 终态；台账补 `actor_user_id` |
| **R62** | P1 | A 类失败处理 | §13 写成"所有 A 类进台账" | 仅两类进台账；其余回滚 + 503 + 重试；`session_revoked` 注明只有管理员撤销入台账 |
| **R63** | P1 | 临时文件位置 | 写入 `tmp/` 子目录 | 临时文件与台账**同目录**；`fsync` 该目录；Windows 持久化单独验收 |
| **R64** | P1 | CSRF Cookie 生产约束 | `__Host-` 可选 | 生产**强制 `__Host-`**；**拒绝重复同名 Cookie**；禁止 Domain 覆盖 |
| **R65** | P1 | 时钟回拨归因 | 负时间差进 B9（误判重放） | 负差 → **时钟异常**：告警 + fail-closed，**不记 replay** |
| **R66** | P1 | 文档一致性 | 风险表仍写"30s 自动恢复" | 改为"pending 收敛且冷却结束才解除"；补 Windows 兼容性验收组 |

## v0.7 → v0.8 差异清单

| # | 级别 | 修改项 | v0.7 | v0.8 |
|---|---|---|---|---|
| **R53** | **P0** | Refresh B9 与意图先行 | B9 在事务内判定，意图却要求先落盘（矛盾） | 引入**两阶段协议**：只读预判 → 登记意图 → 加锁重判 → 命中则撤销/不中则撤单；并处理**反向竞争** |
| **R54** | **P0** | 台账锁文件 | 对 `audit_breaker.json` 直接 flock，rename 后锁失效 | **独立稳定 sidecar 锁文件** `audit_breaker.lock`；锁不随台账替换；同目录临时文件 + 目录 fsync |
| **R55** | **P0** | 台账适用范围 | 含糊覆盖"A 类事件" | 明确映射表：**仅 `refresh_replay` 与管理员单会话撤销**入台账；多会话/登录/改密类不入 |
| **R56** | P1 | 恢复并发 | 未定义 1062 处理 | 1062 → 回滚 → 新事务重查 → **核对记录一致性** → 一致删 pending / 不一致保持熔断告警 |
| **R57** | P1 | Cookie 前缀 | `ms_rt` 可选 `__Host-`（Path 冲突） | 移除；改用 **`__Secure-`**（仅生产）；`ms_csrf` 可选 `__Host-` |
| **R58** | P1 | 运行环境 | 只要求 64 位 | 增加 **PHP ≥ 8.1**（`fsync`）、同文件系统、唯一临时名、目录 fsync、Windows 验证 |
| **R59** | P1 | 宽限公式与登录熔断 | `§2.4.2` 仍写单边公式；登录不受熔断约束 | 统一 `0 ≤ Δ ≤ AUTH_GRACE_SECONDS`；**登录入口同样检查熔断**，503 且不建会话 |

## v0.6 → v0.7 差异清单

| # | 级别 | 修改项 | v0.6 | v0.7 |
|---|---|---|---|---|
| **R47** | **P0** | 熔断与事务顺序 | 先事务、失败后才写台账（回滚与落盘之间可崩溃） | **先落意图**：生成 `operation_id` → 持久化台账成功 → 熔断生效 → 才开事务 |
| **R48** | **P0** | 恢复幂等 | 撤销与审计拆两次、重复恢复会重复写审计 | 恢复走**单事务**；`auth_audit_log.operation_id` 唯一约束保证幂等；事务成功后才删台账项 |
| **R49** | **P0** | 哨兵与锁降级 | 只检查 `audit_breaker.json`；flock 不可用时"仅追加" | **三处都检查 `UNHEALTHY`**；**flock 不可用即 fail-closed**，取消模糊降级；启动自检锁与目录 |
| **R50** | **P0** | CSRF Cookie 路径 | `Path=/api/v1/auth`（SPA 读不到） | Refresh 保持 `/api/v1/auth`；**CSRF 改 `Path=/`**；明确同站点部署假设与跨站重评条件 |
| **R51** | P1 | 登录签发顺序 | §2.1 主流程缺签发步骤，与 R41 冲突 | 主流程补"**先签发 Access，失败回滚**"；明确 revoked 密钥**不加载文件** |
| **R52** | P1 | 事件语义与排序规则 | `user_disabled` 语义自相矛盾；`request_id` 用表默认 `unicode_ci` | 区分 event_type / end_reason / meta.reason；`request_id` 改 **ascii / ascii_bin** |

## v0.5 → v0.6 差异清单

| # | 级别 | 修改项 | v0.5 | v0.6 |
|---|---|---|---|---|
| **R40** | **P0** | 审计熔断 | 30s 定时熔断，到期自动放行 | **持久熔断 + 待处理操作台账**；30s 只是最短冷却；**补做成功且审计提交后才解除**；文件原子写 + flock；读取失败 fail-closed；检查前置到 AccessGuard |
| **R41** | **P0** | Registry 全 revoked | 要求至少一个非 revoked | **全部 revoked 也合法**（紧急停用）；任何 kid 一律 401；签发 503；**签发失败必须先于状态写入**，登录/刷新回滚不消耗令牌 |
| **R42** | P1 | 时间口径 | `now >= exp` 与 30s leeway 自相矛盾 | 统一：过期 = `now > exp + leeway`；`iat/nbf` 允许 +30s；宽限 `0 ≤ now-rotated_at ≤ 10s`，负值按异常处理 |
| **R43** | P1 | Cookie 契约 | 只写"Set-Cookie(refresh, csrf)" | 补全 HttpOnly/Secure/SameSite/Domain/Path/Max-Age、CSRF 熵与格式、四类操作的生命周期、清除属性一致性 |
| **R44** | P1 | 限流边界 | 并发与清零语义未定 | 明确并发通过前置检查可完成、成功清零失败不得伪装成认证失败 |
| **R45** | P1 | 审计字典 | 事件名混用通用词；`request_id CHAR(36)` | 唯一 `event_type` 字典；`request_id` 改 **VARCHAR(64)** 对齐 T01（8–64 字符）；白名单 14 键 |
| **R46** | P1 | 快照语义 | 只覆盖用户禁用 | 统一覆盖**用户禁用、Session 撤销、密码修改**三类并发 |

## v0.4 → v0.5 差异清单

| # | 级别 | 修改项 | v0.4 | v0.5 |
|---|---|---|---|---|
| **R32** | **P0** | Refresh 锁内判定 | 第⑤步先做条件过滤，第⑥步又处理被过滤掉的状态（自相矛盾） | 第⑤⑥步改为**先读取事实、不预过滤**，再按**优先级单一分支**处理；明确"用户不存在"与"已终止不覆盖"两个边界 |
| **R33** | **P0** | Registry 无 signing | 校验强制"至少一个 signing"，紧急撤销后整体 503 | 允许**无 signing、仅验签**状态（方案 B）；签发类操作 503；撤销仍立即生效；kid 文件不可原地替换 |
| **R34** | **P0** | A 类审计失败 | 只写"整体回滚" | 回滚 + **返回 503** + **审计不可用熔断**（认证入口 fail-closed），防止未撤销的会话继续可用 |
| **R35** | P1 | 审计落地 | 缺清理索引、查询契约、读取事件、`meta` 白名单 | 补 `idx_created_at`、查询 API 行为、`audit_read` 事件、完整 `meta` 白名单与 2KB（UTF-8 字节）规则、禁记清单扩充 |
| **R36** | P1 | 限流语义 | 脚本对每次请求 INCR，语义模糊 | 明确**只对密码失败计数**、阈值、锁定行为、并发清零、Redis 故障 503、XFF 全可信回退 |
| **R37** | P1 | JWT 边界 | 类型已定，边界未定 | `jti` 必填与长度、整数校验、`iat<exp`、`>=` 边界、宽限第 10 秒、重复键专项测试矩阵、`hrtime` 职责澄清 |
| **R38** | P1 | 跨模块审计 | 未定义生产责任 | T04 提供 `AuditWriter`，T06 自产事件、同事务写入、禁止旁路；Seeder 增加权限码幂等验收 |
| **R39** | P1 | 基线完整性 | 多处"同 v0.3/见 v0.3" | 全部展开；决策表汇总 D-T04-01～11 终态 |

---

## 0. 范围与非目标

**做**：认证边界、Session 生命周期、Refresh 轮换/宽限/重放、密码三条路径、RBAC 解析与判定、菜单下发、Seeder 验收、H1 审计、H2 并发上限。

**不做**：找回密码、注册、MFA、数据权限、组织架构、SSO、插件机制、用户/角色/菜单管理接口（T06）。

---

## 1. 分层与边界

### 1.1 职责

| 层 | 只做 | 绝不做 |
|---|---|---|
| **Controller** | 接入、参数校验、调 Service、`ApiResponse` | 不查库、不开事务、不做权限判定 |
| **Service** | 认证/会话/密码/权限/菜单；**唯一事务开启者**；**编排 Session 终态写入**（由 Repository 执行） | 不碰 Request/Response、不写 SQL |
| **Repository** | 单表读写、行锁查询 | 不开事务、不含业务分支 |
| **AccessGuard** | 解析访问类型、调 `SessionValidator`、挂上下文 | 不写库、不开事务、不自行查库 |

### 1.2 依赖

```text
Controller → Service → Repository → ThinkORM
AccessGuard → SessionValidatorInterface
RBAC → PermissionResolverInterface
任意模块 → AuditWriter（基座能力）
```

### 1.3 事务与锁

| 规则 | 内容 |
|---|---|
| 一个用例一个事务 | `$transTimes > 1` 视为实现错误 |
| 统一锁顺序 | **`sys_user` → `auth_session`** |
| 双表用例 | 登录、刷新、改密、管理员重置、用户禁用、管理员撤销会话 |
| **禁止反向** | 持有 `auth_session` 锁后不得再取 `sys_user` 锁 |
| 熔断相关 | 恢复时顺序为 `auth_pending_op` → `sys_user` → `auth_session`；登记（trip）只写状态表，不参与该顺序 |
| 锁内复核 | 先读后写必须在锁内用最新数据复核 |
| 无锁读 | 仅用于定位主键，不作授权或终态依据 |
| 时间基准 | 锁内重新取 **UTC 墙上时钟**；不得复用进锁前快照 |

### 1.4 契约接口

```php
interface SessionValidatorInterface {
    /** @param string $sid  @param string $subjectUserId 规范化十进制字符串 */
    validate(string $sid, string $subjectUserId): SessionContext;
}

interface PermissionResolverInterface {
    permissionsFor(string $userId): array;   // 仅 is_deprecated=0
    isSuper(string $userId): bool;
}
```

### 1.5 目录（D-T04-01）

```text
app/auth/{Controller,Service,Repository,Support,Middleware}
```

### 1.6 并发快照语义（R46）

**规则**：请求通过 AccessGuard 与 SessionValidator 后，即取得**本请求的认证快照**；此后并发发生的用户禁用、Session 撤销、密码修改，**不追溯中断在途请求**。之后**新开始**认证的请求必须看到最新已提交状态。

| 并发场景 | 在途请求 | 新请求 |
|---|---|---|
| 用户禁用（T06） | 允许完成 | 401（每请求查 `sys_user.status`） |
| Session 撤销（本人/管理员/改密） | 允许完成 | 401（Session 已非 active） |
| 密码修改/重置 | 允许完成 | 旧 Access 仍有效至过期，但会话已被撤销 → 新请求 401 |
| 可见延迟 | 最多"一个在途请求"的时长 | 立即生效 |

> 这与"普通请求无锁读"一致，**不为普通请求引入事务或行锁**。需要强一致的只有写路径（登录/刷新/改密/重置/禁用）。

---

## 2. 认证流程

### 2.1 登录

```text
⓪ 入口熔断检查（R59/R99）：`state=tripped` 或 `pending>0`，或状态查询失败 → **503，不进入后续步骤**（不建会话）
① Controller：username 格式（ASCII 小写 3–64）、password 非空
② Service：
   1. 限流检查（§2.6）：已锁定 → 429 AUTH_LOGIN_LOCKED
   2. 读 sys_user（无锁）→ password_verify
      · 用户不存在 → 跑 dummy verify 对齐耗时 → 计一次失败
      · 校验失败 → **失败计数 +1**（§2.6）→ 独立事务 login_failure → 401
   3. BEGIN
   4. SELECT sys_user ... FOR UPDATE
      a. 复核 status=1
      b. 复核 password_hash 与第 2 步读到的一致，否则回滚 → 401
   5. 终止**逻辑过期**会话（超 8h / 空闲超 30min 但状态仍 active）
   6. 统计剩余有效会话；≥5 → 撤销最旧（concurrency_evicted）
   7. 建会话：sid(ULID)、refresh(32B CSPRNG)、last_seen_at=now、absolute_expires_at=now+8h
   8. **用当前 Registry 快照签发 Access Token**（R51）
      └─ 失败（如无 signing）→ **回滚整个事务**（Session 不落库）→ 503
   9. UPDATE last_login_at
  10. 审计 login_success（A 类，同事务）
  11. COMMIT
③ 成功 → 清零失败计数（§2.6）
④ 响应 + Set-Cookie(refresh, csrf)
```

**为什么锁外验、锁内复核**：Argon2id 耗几十毫秒，长时间持锁会放大争用；锁内只复核"哈希未变、状态未变"。

### 2.2 JWT 与 Key Registry

#### 2.2.1 `sub` 的类型契约

| 项 | 规定 |
|---|---|
| JWT 类型 | `sub` **必须是 JSON 字符串**（RFC 7519） |
| 格式 | `^[1-9][0-9]{0,19}$`；禁止空串、正负号、前导零、空白 |
| 数据库 | `sys_user.id BIGINT UNSIGNED` |
| 应用约束 | **`sys_user.id ≤ PHP_INT_MAX`**（D-T04-11） |
| **运行环境** | **`PHP_INT_SIZE === 8`** 且 **`PHP_VERSION_ID >= 80000`**；启动检查，不满足拒绝启动（R25/R99） |
| 比较 | 双方规范化后**字符串严格比较**，禁止隐式数值转换 |
| 越界 | 抛实现错误并记日志，不静默截断 |

#### 2.2.2 Claims 与时间边界（R37）

| Claim | 类型 | 校验 |
|---|---|---|
| `iss` | string | 严格等于配置值 |
| `aud` | string 或 string[] | 字符串→精确等于配置值；数组→**非空**且元素全为 string 且包含配置值 |
| `sub` | string | §2.2.1 |
| `sid` | string | `^[0-9A-HJKMNP-TV-Z]{26}$`，首字符 `0-7` |
| `token_use` | string | 严格 `access` |
| `iat` | **int** | 必须；拒绝 float/string/bool；`iat ≤ now + 30` |
| `nbf` | int | 可选；`nbf ≤ now + 30`；`nbf ≤ exp` |
| `exp` | int | 必须；**`now >= exp + 30` 即过期**（与 `firebase/php-jwt` 一致）；`exp ≤ iat + 900`；`iat < exp` |
| `jti` | string | **必填**；`^[A-Za-z0-9_-]{22}$`，解码后 **16 字节**，**重新编码必须等于原串**（拒非规范编码） |

**时间边界统一口径**

| 判断 | 边界 | 说明 |
|---|---|---|
| Access 过期 | **`now >= exp + 30`** | 与 `firebase/php-jwt` 的 `($timestamp - leeway) >= exp` 一致；密钥保留按 15min + 30s |
| `iat` 未来 | `iat > now + 30` → 拒绝 | 允许 30s 未来偏差 |
| `nbf` 未来 | `nbf > now + 30` → 拒绝 | 同上 |
| 空闲过期 | `now - last_seen_at >= 30min` | 第 30 分钟整即失效 |
| 绝对过期 | `now >= absolute_expires_at` | 到点即失效 |
| 刷新宽限 | **`0 ≤ now - rotated_at ≤ 10s`** | 第 10 秒整仍允许；**负值/超界按异常处理并告警**（视为不可宽限） |
| 时钟容差 | 30s | 只用于 `iat/nbf/exp` |

> **边界口径（R72）**：库实现是 `($timestamp - leeway) >= exp`，即 `now >= exp + 30` 就过期。本设计**跟随库**，不自行接管时间校验；若未来替换实现，必须同步修改本节与验收。

**时钟职责（R37 澄清）**

| 时钟 | 用途 |
|---|---|
| **UTC 墙上时钟**（`time()` / DB `NOW()`） | `iat/exp`、Session 过期、审计时间、任何跨进程/持久化时间 |
| **单调时钟**（`hrtime()`） | 只用于测量**单进程内耗时**（如 Argon2id 计时、超时预算） |

> `hrtime()` **不能**替代 `iat/exp` 判断——它没有绝对纪元语义。

#### 2.2.3 Header 与重复 JSON 键

```text
alg 严格等于 "RS256"（拒绝 none / HS* / RS512）
typ 严格等于 "brandos-access+jwt"
kid 命中 Registry 且状态 ∈ {signing, verify_only}
jku / x5u / jwk 出现即拒
Header 与 Claims 均做重复键检测（firebase/php-jwt 不做）
```

**重复键检测是独立安全组件（R37）**，不是"解码后再判断"：

| 测试项 | 要求 |
|---|---|
| 递归对象重复键 | `{"a":1,"a":2}`、`{"o":{"b":1,"b":2}}` 均拒 |
| Unicode 等价 | `"a"` 与 `"\u0061"` 视为**同一键**，同时出现即拒 |
| 转义 | `"\u0041"` 与 `"A"` 等价判定 |
| 数组内嵌套对象 | 必须递归检查 |
| 非法 UTF-8 | 拒 |
| 最大嵌套深度 | 超限（建议 32）拒 |
| **字节一致性** | 扫描的原始字节必须与 JWT 库最终解析的字节**完全一致**（库若做预处理，须校验前后摘要一致） |

> 实现方式：先取原始 `header`/`payload` 段字节 → 严格扫描器检查重复键与深度 → 再交给库解码；不接受"库解完再看数组"。

#### 2.2.4 Registry（R33：允许无 signing）

```jsonc
{ "keys": [ { "kid": "...", "status": "signing|verify_only|revoked",
              "public_key": "keys/x.pub.pem", "private_key": "keys/x.key.pem",
              "bits": 3072, "not_before": "...", "not_after": "..." } ] }
```

| 状态 | 公钥 | 私钥 | 用途 |
|---|---|---|---|
| `signing` | 必须 | **必须** | 签发 |
| `verify_only` | 必须 | 不需要 | 仅验签 |
| `revoked` | 禁用 | 禁用 | 该 kid 立即失效 |

**校验规则（方案 B）**

| 规则 | 内容 |
|---|---|
| Registry 合法性 | **允许三类状态**：① 有 signing；② 仅 verify_only；③ **全部 revoked（紧急停用）** |
| 验签 | 只用 `signing` / `verify_only`；**全部 revoked 时任何 kid 一律 401** |
| 未知 kid | 401（不泄露是否存在） |
| **签发**（登录、刷新） | 需要 signing；**无 signing → 503 `AUTH_SIGNING_UNAVAILABLE`** |
| 紧急撤销 | 旧钥置 `revoked` 即可；即使 Registry 只剩 revoked，**旧 kid 的请求仍立即 401** |
| Registry 损坏/不可读 | 503（fail-closed） |
| **revoked 密钥的文件** | **只校验 Registry 元数据**，**不加载公钥/私钥文件**，不校验路径是否存在、不重读 PEM |
| 需加载文件的密钥 | 仅 `signing`（公+私）与 `verify_only`（公） |

**为什么选方案 B（并允许全 revoked）**：密钥泄露时，安全优先级是"先停用、再签发"。若强制"必须同时加入新 signing"，最后一把密钥泄露时就无法撤销——撤销动作本身会失败。允许"零可用密钥"的紧急停用态，才能保证 401 的承诺在该场景下成立。

**签发失败不得消耗状态（R41 关键顺序）**

```text
登录：
  ① 校验凭据 → ② 开事务 → ③ 锁用户/清理/建会话 → ④ **签发 Access**
  ├─ ④ 失败（无 signing 等）→ **回滚整个事务**（Session 不落库）
  └─ ④ 成功 → ⑤ last_login_at + 审计 → 提交

刷新：
  ① 定位 → ② 开事务 → ③ 锁用户/会话 → ④ 判定分支
  ⑤ **先签发新 Access**（用当前 Registry 快照）
     失败 → 回滚；**`current_token_hash`、`prev_token_hash`、`rotated_at`、`grace_used` 均不得变化**
  ├─ 失败 → **回滚**（Refresh 不轮换，旧 Token 保持可用）
  └─ 成功 → ⑥ 轮换 current/prev → 审计 → 提交 → 返回新 Access + 新 Cookie
```

> 顺序必须是"**先签发、后写状态**"。反过来会出现"Refresh 已消费、客户端却拿不到新 Token"的悬空状态。

**密钥在请求处理中被撤销（R41）**

| 场景 | 行为 |
|---|---|
| 当前请求已加载 Registry 快照 | **允许按该快照完成**（签发/验签一致） |
| 下一次请求 | 必须重新读取并检测摘要 → 新状态生效 |
| 请求中途不得混用两代密钥 | 同一请求内签发与验签使用同一快照 |

**变更检测（摘要，不用 mtime）**

```text
每次验签前：读取原始字节 → 失败则 503（fail-closed）
digest = SHA-256(字节)；与缓存版本不同才重新解析 + 校验
写入方：临时文件 + 原子 rename；Windows 亦须验证替换原子性
```

| 项 | 规定 |
|---|---|
| **kid 不可原地替换** | 同一 kid 的密钥文件**禁止原地替换**；轮换必须用**新 kid**，否则文件替换无法被 Registry 摘要发现 |
| 私钥路径 | 必须在 `JWT_KEY_DIR` 内，防穿越；只存路径 |
| 权限 | POSIX 600/700；**Windows 用 NTFS ACL**，启动自检 + 部署清单 |
| 启动校验 | RSA 3072-bit；`fileperms`/ACL 检查；不满足拒绝启动 |
| 轮换保留 | 旧公钥保留 **≥16 分钟**（15min + 30s leeway + 余量） |

#### 2.2.5 请求认证（AccessGuard）

```text
1. 解析访问类型；未声明 → 403
2. **审计熔断检查（全局前置，R68）**
   `state=tripped` / `pending>0` / 查询失败 → 503
   ★ 必须在 public 放行之前，否则 public 路由绕过熔断
3. public → 放行
4. refresh_cookie → §2.4.1
5. authenticated / permission：
   a. Bearer 解析（缺失/格式错 → 401 AUTH_TOKEN_INVALID）
   b. 验签 + Header 严格 + 重复键 + claims
      ├─ exp 过期 → 401 AUTH_TOKEN_EXPIRED
      └─ 其他 → 401 AUTH_TOKEN_INVALID
   c. SessionValidator::validate(sid, sub)
   d. Guard 只消费结果，不查库
   e. 挂 user_id / sid / must_change_password
   f. 强制改密门禁
   g. permission → RBAC
```

### 2.3 Session 超时与刷新竞争

```text
普通读（无锁）→ 未超时 → 通过
疑似超时 → BEGIN → SELECT auth_session FOR UPDATE
  ├ status≠active → 401
  ├ last_seen_at 已刷新 → 放弃终止
  └ 仍超时 → 终态 + 审计 → COMMIT → 401
```

该路径**只锁 Session，不取用户锁**，与"双表事务先锁用户"不冲突。

### 2.4 刷新（R32 重写）

#### 2.4.1 前置校验

| 校验 | 规则 | 失败 |
|---|---|---|
| Cookie | 43 字符 base64url | 401 `AUTH_TOKEN_INVALID` |
| Origin | 命中白名单 | 403 `AUTH_ORIGIN_REJECTED` |
| Content-Type | `application/json`（允许 charset） | 415 |
| CSRF | 常量时间比较 | 403 `AUTH_CSRF_FAILED` |

#### 2.4.2 锁内读取事实（不预过滤）

```text
① 无锁定位：SELECT id,user_id FROM auth_session
   WHERE current_token_hash=H OR prev_token_hash=H
   ├─ 未命中 → 401 AUTH_TOKEN_INVALID（无会话可定位，无写入）
   └─ 命中 → (sid, user_id)

② BEGIN
③ SELECT sys_user   WHERE id=? FOR UPDATE
④ SELECT auth_session WHERE id=? FOR UPDATE
⑤ now = UTC 当前时间（锁内取）

⑥ **读取事实，不做过滤**：
   f1 user_exists        = 用户行是否存在
   f2 user_status        = 0/1
   f3 session_exists     = 会话行是否存在
   f4 session_status     = active/revoked/expired
   f5 session_user_id    = 会话归属
   f6 hash_slot          = current / prev / none
   f7 absolute_expired   = now >= absolute_expires_at
   f8 idle_expired       = now - last_seen_at >= 30min
   f9 grace_ok           = hash_slot=prev
                           && rotated_at 非空
                           && 0 <= now - rotated_at <= AUTH_GRACE_SECONDS
                           && grace_used=0
   f10 subject_ok        = session_user_id === user_id（定位一致性）
   f11 clock_anomaly     = hash_slot=prev && rotated_at 非空 && (now - rotated_at) < 0
   f12 time_data_anomaly = hash_slot=prev && rotated_at 为空
```

**时间判定的适用范围（R65/R74）**

`rotated_at` 是"最近一次轮换时刻"，**只对 `hash_slot=prev` 有意义**；`current` 不存在宽限语义。

| 情形 | 处理 |
|---|---|
| `hash_slot=current` | **不做 B9 判定、不算 Δ、不判时钟** |
| `hash_slot=prev` ∧ `rotated_at` 为空 | **数据异常**（`f12`）：503 + 告警；不撤销、不记 replay、不登记意图 |
| `hash_slot=prev` ∧ Δ < 0 | **时钟异常**（`f11`）：503 + 告警；不撤销、不记 replay |
| `hash_slot=prev` ∧ `0 ≤ Δ ≤ grace` | 正常宽限判定 |
| `hash_slot=prev` ∧ `Δ > grace` | 才进入 B9 重放判定 |

> **禁止**把 `rotated_at` 的 NULL 当作 0 参与计算；也**禁止**对 `current` 套用宽限/时钟规则。

#### 2.4.3 单一分支（按优先级，命中即止）

| 序 | 条件 | 动作 | 响应 |
|---|---|---|---|
| B1 | `f10=false`（数据异常） | 不写；告警日志 | 401 `AUTH_TOKEN_INVALID` |
| B2 | `f3=false` | 无行可写 | 401 `AUTH_SESSION_REVOKED` |
| B3 | `f4≠active` | **不覆盖已有 `end_reason`/`ended_at`** | 401 `AUTH_SESSION_REVOKED` |
| B4 | `f1=false`（用户行缺失） | 终止会话（`user_disabled`）+ 审计 + 提交 | 401 `AUTH_SESSION_REVOKED` |
| B5 | `f2=0`（已禁用） | 终止会话（`user_disabled`）+ 审计 + 提交 | 401 `AUTH_SESSION_REVOKED` |
| B6 | `f6=none` | 不写 | 401 `AUTH_TOKEN_INVALID` |
| B7 | `f7=true` | 终止（`absolute_timeout`）+ 审计 + 提交 | 401 `AUTH_SESSION_REVOKED` |
| B8 | `f8=true` | 终止（`idle_timeout`）+ 审计 + 提交 | 401 `AUTH_SESSION_REVOKED` |
| B8.5 | `f6=prev` ∧ `f12=true`（`rotated_at` 为空） | 不写；告警（数据异常） | 503 |
| B9 | `f6=prev` ∧ `f9=false` | 终止（`replay_detected`）+ 审计 + 提交 | 401 `AUTH_REFRESH_REPLAY` |
| B10 | `f6=prev` ∧ `f9=true` | 宽限轮换（S2） | 200 |
| B11 | `f6=current` | 正常轮换（S1） | 200 |

**三个边界写死**

1. **用户不存在**：`sys_user` 不做硬删，`f1=false` 属异常数据 → 按 B4 终止会话（记 `user_disabled` 并在 `meta` 标 `anomaly=user_missing`），不让实现者猜。
2. **已终止会话不覆盖**：B3 只返回 401，**不重写** `end_reason`/`ended_at`，避免历史归因被篡改。
3. **先读事实再分支**：⑥ 不做"必须 active / 必须匹配"之类的断言，所有异常状态都在 ⑦ 有明确归宿。

#### 2.4.4 轮换状态机（S1/S2）

| # | 条件 | 变化 | 响应 |
|---|---|---|---|
| S1 | `hash=current` | `prev:=current; current:=N; rotated_at:=now; grace_used:=0` | 200 |
| S2 | `hash=prev` ∧ `grace_ok` | `current:=N2; **prev 不变**; rotated_at:=now; grace_used:=1` | 200 |
| S3 | `hash=prev` ∧ ¬`grace_ok` | 见 B9（撤销） | 401 `AUTH_REFRESH_REPLAY` |
| S5 | `hash=none` | 见 B6 | 401 `AUTH_TOKEN_INVALID` |
| S6 | 并发/乱序 | 串行化后第二个看到 prev → 走 S2 | 第二个 200；第一个的 N 失效 |

**S2 中 `prev` 必须保持不变**：否则原 R0 从库中消失，再次提交只能落 S5，无法识别重放。

#### 2.4.5 两槽能力边界（已批准，不加第三槽）

只能识别"上一代"重放；更早代与未知 Token 无法定位会话，**也就无法撤销**。

#### 2.4.6 意图登记与两阶段判定（R53）

**矛盾**：B9（重放撤销）是在**取得行锁之后**才能确定的，而 §7.5 要求"关键操作必须先落意图再动数据库"。

**解法**：把判定拆成两阶段——**只读预判**（无副作用）与**锁内终判**（唯一有权写入的阶段）。

**意图分两类（R60）**——预判阶段写入的只是"候选"，不能当作已确认的重放：

| 类型 | 来源 | 恢复时行为 |
|---|---|---|
| **`replay_candidate`** | Refresh 阶段一预判可能命中 B9 | **重新锁定、重新判定 B9**：仍命中 → 撤销；不再命中 → **取消意图**（不撤销） |
| **`admin_revoke`** | 管理员明确撤销单个 Session | **直接完成撤销**（意图已等价于决定） |

> 保守备选（"登记即撤销、不可取消"）会提高并发下误撤销正常会话的概率，**不采用**。

```text
阶段一（只读，不锁、不开事务）：
  ① 按 H 查会话，读 session_id / user_id / status / hash_slot
     / rotated_at / grace_used / absolute_expires_at / last_seen_at
  ② 按 hash_slot 决定是否进入时间判定（R74）
     ├─ hash_slot = current → **不做 B9 判定、不算 Δ**（无宽限语义）→ 进入阶段二
     ├─ hash_slot = prev 且 rotated_at 为空 → **数据异常**：告警 + 503，不登记、不撤销
     └─ hash_slot = prev 且 rotated_at 有效：
           Δ = now - rotated_at
           ├─ Δ < 0 → **时钟异常**：告警 + 503，**不登记任何意图**
           └─ Δ ≥ 0 → 用 Δ 粗判是否可能命中 B9（!grace_ok）
                 ├─ 不可能 → 进入阶段二（不登记）
                 └─ 可能   → 生成 operation_id → **登记 pending（确认落盘）**
                 pending 必须携带：`intent_type=replay_candidate`、
                 `presented_token_hash=H`、`observed_hash_slot`、
                 `observed_rotated_at`、`observed_grace_used`
                 → 熔断生效 → 进入阶段二

阶段二（正式事务）：
  ③ BEGIN → 锁 sys_user → 锁 auth_session
  ④ now = 锁内重新取；重新读全部事实（§2.4.2）
  ⑤ **统一判定顺序（R88）**，与 CLI 恢复完全一致：
     1) Session 存在性 + 归属 + 既有终态      ← B2/B3；不存在时 subject_ok 不适用
     2) 用户存在性 / 启用状态                ← B4/B5
     3) Refresh 摘要是否仍可定位              ← B6
     4) 绝对过期 / 空闲过期                   ← B7/B8
     5) 仅当仍可能 B9 且 hash_slot=prev → 检查 rotated_at / Δ（时钟异常）
     6) 宽限判定 → B9
  ⑥ 结果处理：
     ├─ 仍命中 B9 → 撤销 + 审计（带 operation_id）→ COMMIT → 删 pending
     ├─ 不再命中（含已终止/已禁用/摘要失效/超时/current）→ **取消意图**
     │     → 不写业务、**不写 `refresh_replay` 审计**（R75）
     │     → 空事务 COMMIT → 删 pending
     └─ 命中其它需写入的分支（如超时）→ 按该分支策略处理，**不复用候选 operation_id**，
           提交后删除候选 pending（R84）
```

**反向竞争（阶段一未登记，阶段二却变成 B9）**

```text
① 阶段二发现命中 B9，但本次没有 operation_id
② 立即 ROLLBACK（不写任何状态）
③ 生成 operation_id → 登记 pending（确认落盘）→ 熔断生效
④ 重新 BEGIN → 重新加锁 → 重新判定
⑤ 仍命中 → 撤销 + 审计 + 删除 pending
⑥ 不再命中 → 取消意图（删除 pending）
```

**约束**

| 项 | 规定 |
|---|---|
| 登记必须先于撤销 | 任何执行 `replay_detected` 撤销的路径，**必须先有持久化意图** |
| 只读预判不产生副作用 | 阶段一不得写库、不得改 Session、不得写审计 |
| 意图可安全取消 | 终判不再命中时删除 pending；删除前确认无业务写入 |
| 一个操作一个 `operation_id` | 重试复用同一 id，不新生成 |
| 熔断期间 | 阶段一之后到删除 pending 之前，其他请求 503（预期代价） |
| **其他分支不得复用 id** | 阶段二若落入 B1–B8（非 B9），按各自策略处理，**不得把候选 `operation_id` 复用到其他事件审计**（R84） |
| 其他分支的 pending 处理 | 事务提交后才删除候选 pending；若在"提交后、删除前"崩溃，恢复必须识别该终态并**取消候选**，不得再记重放 |
### 2.5 限流语义（R36）

| 项 | 规定 |
|---|---|
| **计数对象** | **密码校验失败次数**（不是请求次数） |
| 键 | `rl:login:{normalized_username}:{client_ip}` |
| 阈值 | 失败计数达到 **5** → 该键进入锁定 |
| 锁定行为 | 锁定窗口内**任何**登录请求（含密码正确）→ 429 `AUTH_LOGIN_LOCKED` |
| 窗口 | 固定窗口 900s（首次失败时设置 TTL） |
| 成功清零 | 密码正确 → `DEL` 键 |
| 并发语义 | **已通过前置检查的并发请求允许完成**；最坏情况是"第 5 次失败后，仍有已在途的请求完成校验"（见下） |
| 成功清零 | 密码正确且**登录事务提交成功**后 `DEL`；清零失败**不得**改变登录结果（见下） |
| Redis 故障 | **登录 503**（fail-closed），不允许跳过限流；已有 Session 的认证/刷新不受影响 |

**并发边界（R44）**

```text
请求 A、B 同时进入（计数 = 4）
  两者都通过"未锁定"前置检查
  A 校验失败 → INCR → 5（锁定）
  B 仍在途 → B 可能继续完成校验
```

| 结论 | 说明 |
|---|---|
| 允许 | B 完成本次校验（不因 A 的写入而中断） |
| **不接受**的语义 | "第 5 次失败后，所有在途请求立即被拒"——做不到，也不需要 |
| 保证的语义 | 从锁定**生效之后新开始**的登录请求一律 429 |
| 文档口径 | 登录接口注释必须写"失败达到阈值后，**新请求**被拒"，不得宣称实时互斥 |

**成功清零失败的语义（R44）**

| 步骤 | 结果 |
|---|---|
| 登录事务已提交（Session/Refresh 已生成） | **登录成功**，照常返回令牌 |
| Redis `DEL` 失败 | 记 `redis_clear_failed` 告警日志；**不得**返回登录失败、不得回滚、不得重试阻塞 |
| 后果 | 失败计数可能继续存在，下次登录可能被提前 429 |
| 缓解 | 计数键有 900s TTL，自然过期；无需补救动作 |
| 禁止 | 把已成功的登录伪装成失败，或让客户端误以为令牌无效 |

> 原则：**数据库提交是事实**，Redis 只是辅助计数；辅助设施故障不能反转已提交的业务结果。

```lua
-- 仅在密码失败时调用
local n = redis.call('INCR', KEYS[1])
if n == 1 then redis.call('PEXPIRE', KEYS[1], ARGV[1]) end
return n
```

**客户端 IP 解析**

| 情形 | 结果 |
|---|---|
| `REMOTE_ADDR` 不在可信代理（CIDR）内 | 直接用 `REMOTE_ADDR`，**忽略 XFF** |
| 在可信代理内 | 从 XFF **右向左**跳过所有可信代理，取第一个非可信地址 |
| **XFF 全为可信代理** | 取 XFF **最左**地址；XFF 为空则回退 `REMOTE_ADDR` |
| 任一元素非法 / 格式错 | **整段忽略 XFF**，回退 `REMOTE_ADDR` |
| 规范化 | 去空白与端口；IPv4-mapped IPv6 → IPv4；拒绝 zone id；统一小写 |

### 2.6 刷新前置：Origin 与 CSRF

- `AUTH_TRUSTED_ORIGINS` 精确匹配（scheme + host + port）
- CSRF：Cookie 与 `X-CSRF-Token` 均需存在，`hash_equals` 比较，长度不等直接失败

---

### 2.7 Cookie 契约（R43）

**属性**

| 属性 | Refresh Cookie `ms_rt` | CSRF Cookie `ms_csrf` |
|---|---|---|
| 值 | 32B CSPRNG 的 base64url（43 字符） | 32B CSPRNG 的 base64url（43 字符） |
| `HttpOnly` | **必须** | 不设置（前端要读） |
| `Secure` | 生产 **必须** | 生产 **必须** |
| `SameSite` | **`Lax`** | **`Lax`**（与 Refresh 一致） |
| `Domain` | **不设置**（Host-only） | 不设置 |
| `Path` | **`/api/v1/auth`** | **`/`**（R50：SPA 必须能读到） |
| `Max-Age` | ≤ Session 剩余有效期（`absolute_expires_at - now`） | 同 Refresh |
| 前缀 | 生产 **`__Secure-ms_rt`**（要求 Secure，不要求 `Path=/`）；**禁用 `__Host-`**（与固定 Path 冲突） | 生产**强制 `__Host-ms_csrf`**（`Path=/` 且无 Domain，满足前缀条件）；本地开发不加前缀 |

**Cookie 名称：生产与开发两套完整名称（R71）**

浏览器不会自动去掉前缀，服务端必须按**完整名称**读取、下发、去重、清除。

| 环境 | Refresh | CSRF |
|---|---|---|
| 开发（http） | `ms_rt` | `ms_csrf` |
| 生产（https） | **`__Secure-ms_rt`** | **`__Host-ms_csrf`** |

> 两套名称必须由**同一处配置**产出，禁止在代码里硬编码某一个名字。

**重复同名 Cookie（R64/R71）**

| 场景 | 处理 |
|---|---|
| 请求中出现**多个**同名 CSRF Cookie | **直接拒绝**（403 `AUTH_CSRF_FAILED`），不猜测"取第一个/最后一个" |
| 请求中出现多个同名 Refresh Cookie | 同样拒绝（401 `AUTH_TOKEN_INVALID`），避免解析歧义 |
| 名称前缀与实际环境不符 | 拒绝（例如生产里出现 `ms_rt` 而非 `__Secure-ms_rt`） |
| **同名 Cookie 计数方式** | **在框架解析 Cookie 之前**读取原始 `Cookie` 请求头，**按 Cookie Pair 语法解析**（`name=value` 以 `; ` 分隔），用**完整名称精确匹配**统计出现次数 |
| 解析禁止项 | **不得**对整段字符串做子串搜索（值里含目标名称会误判）；**不得**按出现顺序取第一个/最后一个 |
| 格式异常 | 无法按 Cookie Pair 无歧义解析（缺 `=`、非法字符、超长等）→ **拒绝请求** |
| **无法检测的属性** | 服务端**看不到**单个 Cookie 的 `Domain`/`Path`/`Secure`/`HttpOnly`（RFC 6265 只回传名值对）→ **不承诺**识别"该 Cookie 是否 Domain Cookie" |

> 因此"拒绝 Domain Cookie 注入"只能是**部署边界**（V1.0 不允许不可信子域），不能写成运行时可检测的能力。

**子域安全边界（R71）**

`__Secure-` 只要求 `Secure`，**不提供域隔离**：同一注册域下的不可信子域仍可设置带 `Domain` 的同名 Cookie。因此：

| 版本 | 边界 |
|---|---|
| **V1.0** | **不允许**同一注册域下存在不可信子域；重复 `__Secure-ms_rt` 一律拒绝 |
| 未来放开子域 | 必须**重新设计 Refresh Cookie 的域隔离**（例如改 `__Host-` + `Path=/`，或引入绑定机制），**不能只更换 CSRF 算法** |
| CSRF 强化 | 若未来允许不可信同站子域，CSRF 改 session-bound HMAC；但这只解决 CSRF，不解决 Refresh Cookie 注入 |

**为什么两个 Path 不同（R50）**

`document.cookie` 只能读取**当前页面路径**可见的 Cookie。若 CSRF Cookie 的 `Path=/api/v1/auth`，在 `http://host/` 的 SPA 页面就**读不到它**——Cookie 会被浏览器自动发送，但前端拿不到值，无法构造 `X-CSRF-Token`。

| Cookie | Path | 理由 |
|---|---|---|
| `ms_rt` | `/api/v1/auth` | HttpOnly，仅认证接口需要；缩小暴露面 |
| `ms_csrf` | `/` | 非 HttpOnly，**SPA 全站可读**，用于构造请求头 |

**配置单一来源（R98）**

| 项 | 规定 |
|---|---|
| 名称来源 | 开发/生产的 Cookie 名称由**同一环境配置**产出（如 `AUTH_COOKIE_PROFILE=dev|prod`），代码中**禁止硬编码** |
| 一致性 | 创建、读取、重复检测、清除四处必须使用同一配置 |
| `AUTH_COOKIE_SECURE` | 必须与环境一致：prod=true、dev=false；不一致 → **启动失败** |
| 启动自检 | prod 下若配置成开发名称、或 Secure=false → **拒绝启动** |
| 清除属性 | `Path`/`SameSite`/`Secure`/`Domain` 必须与创建时完全一致 |

**部署假设（必须写清）**

| 项 | V1.0 约定 |
|---|---|
| 默认部署 | **前端与 API 同站点（同 Host）**；开发用 Vite 代理形成同源 |
| 跨站部署 | **不得**直接沿用本表（Lax/Host-only 会失效），必须重新评审 `SameSite`、`Secure`、CORS credentials 与 CSRF 交付方式 |
| 跨站替代方案 | 由登录/刷新**响应体**返回 CSRF Token，前端存内存 + 发 Header，不依赖读 Cookie |
| 清除 | 两枚 Cookie 各按**自己创建时的 Path/Domain/属性**清除 |

**为什么 `SameSite=Lax` 而不是 `Strict`**：`Strict` 会导致"从外部链接进入应用时 Cookie 不发送"，刷新失败并要求重新登录；`Lax` 已阻止跨站 POST 携带，配合 CSRF 双提交足够。

**生命周期**

| 操作 | Refresh | CSRF |
|---|---|---|
| 登录成功 | 新建（Max-Age = 剩余绝对期） | 新建 |
| 刷新成功 | **轮换**（新值，属性不变） | **轮换** |
| 登出 | 清除 | 清除 |
| 自助改密成功 | 清除（全部会话已撤销） | 清除 |
| 强制改密期间刷新 | 轮换（门禁不阻断刷新） | 轮换 |

**清除规则**

| 要求 | 内容 |
|---|---|
| 属性一致 | 清除时必须使用与创建**完全相同**的 `Path`、`Domain`、`Secure`、`SameSite`，否则浏览器不会删除 |
| 值 | 空字符串 + `Max-Age=0` + `Expires` 过去时间（双保险） |
| 幂等 | 未携带 Cookie 时也返回清除头（无副作用） |

**CSRF Token 规范**

| 项 | 规定 |
|---|---|
| 生成 | 32 字节 CSPRNG → base64url（无填充） |
| 长度 | 43 字符 |
| 比较 | `hash_equals` 常量时间；长度不等直接失败 |
| 来源 | Header `X-CSRF-Token`（**不从查询串或表单读取**） |
| 绑定 | 与同一浏览器的 Refresh Cookie 成对轮换；不跨会话复用 |

---
## 3. Session 生命周期（自包含）

### 3.1 字段语义（T03 `auth_session`）

| 字段 | 语义 |
|---|---|
| `current_token_hash` | 当前代 Refresh 的 SHA-256（小写 hex） |
| `prev_token_hash` | 上一代摘要；**宽限轮换时不覆盖** |
| `rotated_at` | 最近一次轮换时刻 |
| `grace_used` | 本代宽限是否已用（0/1） |
| `last_seen_at` | **仅刷新成功时更新**；登录时初始化为登录时间（NOT NULL） |
| `absolute_expires_at` | 登录 + 8h |
| `status` | active / revoked / expired |
| `end_reason` | 9 种之一，终止时写入，**不再修改** |

### 3.2 九种归因与写入点

| end_reason | 触发 | 事务 |
|---|---|---|
| `logout` | `/auth/logout` | 同事务 |
| `password_changed` | 自助改密 / 强制改密 / 管理员重置 | 同事务 |
| `admin_revoked` | 管理员撤销某会话 | 同事务 |
| `user_disabled` | 用户禁用（T06）/ 刷新时发现用户缺失或禁用 | 同事务 |
| `replay_detected` | 刷新 B9 | 同事务（先提交再 401） |
| `concurrency_evicted` | 登录超 5 | 同事务 |
| `idle_timeout` | 请求/刷新判定空闲超时 | 同事务（先提交再 401） |
| `absolute_timeout` | 同上（绝对期） | 同事务（先提交再 401） |
| `logout_all` | T06 全端登出 | 同事务 |

### 3.3 终止规则

- 终止 = 同时写 `status`、`end_reason`、`ended_at`
- **已终止的不再改写**（审计不可变）
- 撤销操作必须：`WHERE id=? AND status='active'`，影响行数为 0 视为"已被并发终止"，不报错但记 debug 日志

---

## 4. 密码（自包含）

### 4.1 自助改密

```text
① 锁外校验 old_password（快速失败）
② BEGIN → SELECT sys_user FOR UPDATE
   复核 password_hash 仍等于①的值，否则回滚 → 401
③ 校验新密码：长度 ≥12、≠旧密码、非空
④ UPDATE password_hash, must_change_password=0, password_changed_at=now()
⑤ UPDATE auth_session SET revoked/password_changed/ended_at
   WHERE user_id=? AND status='active'
⑥ 审计 password_changed（A 类，同事务）
⑦ COMMIT → 清 Refresh/CSRF Cookie
```

### 4.2 强制改密门禁

| 规则 | 内容 |
|---|---|
| 生效条件 | `must_change_password=1` |
| 位置 | 认证成功之后、RBAC 之前 |
| 白名单 | `POST /auth/change-password`、`POST /auth/logout`、`GET /auth/me` |
| 其它 | 403 `AUTH_PASSWORD_CHANGE_REQUIRED` |
| `refresh_cookie` | **不受门禁影响**（否则 15 分钟后卡死），但刷新不清除标记 |
| `public` | 不执行门禁 |
| 超管 | 同样受限 |

### 4.3 管理员重置

```text
① BEGIN → SELECT sys_user(target) FOR UPDATE
② UPDATE password_hash, must_change_password=1
   **不改 password_changed_at**（语义：仅用户本人改密时更新）
③ UPDATE auth_session SET revoked/password_changed/ended_at WHERE user_id=? AND status='active'
④ 审计 password_reset_by_admin（A 类）
⑤ COMMIT
```

### 4.4 密码策略

Argon2id；参数化配置；禁止自造 salt / md5 / 明文比较。

**`password_needs_rehash` 的条件更新（R73）**

登录成功后静默重算是"基于旧哈希"的计算，必须防止覆盖并发改密：

```sql
UPDATE sys_user
   SET password_hash = :new_hash
 WHERE id = :id
   AND CAST(password_hash AS BINARY) = CAST(:old_hash_verified AS BINARY)
```

**为什么必须二进制比较（R79）**：`password_hash` 用的是 `utf8mb4_unicode_ci`，普通 `=` 会**大小写不敏感**地判等；密码哈希是大小写敏感的编码，必须按字节比较。`CAST(... AS BINARY)` 强制二进制语义。

**执行时机（R79）**

| 步骤 | 规定 |
|---|---|
| 计算 | 用**已验证的旧密码**算新哈希——发生在**登录事务提交之后**，不在持锁期间跑 Argon2id |
| 更新 | 登录事务已完成；再执行上面的条件更新（独立语句） |
| 影响 0 行 | 期间已被改密/重置 → **放弃重算**，不影响登录结果 |
| 数据库错误 | **不得反转已提交的登录**；只记非敏感告警（不含哈希） |
| `password_changed_at` | **不修改** |
| 锁 | 不为此持行锁（条件更新即乐观并发控制） |

---

## 5. 授权（自包含）

### 5.1 访问类型

| 类型 | 认证 | 权限 |
|---|---|---|
| `public` | 无 | 无 |
| `refresh_cookie` | Cookie + Origin + CT + CSRF | 无 |
| `authenticated` | Bearer + Session + user.status | 无 RBAC，但有资源归属校验 |
| `permission` | 同上 | 必须声明并判定权限码 |

**未声明类型 → 403**（默认拒绝）。

### 5.2 权限解析

```text
P(u) = ⋃ { P(r) | r ∈ R(u), status(r)=1 }，P(r) 只含 is_deprecated=0
isSuper(u) = ∃ r ∈ R(u): is_super=1 ∧ status(r)=1
```

每请求算一次；直查 MySQL，不缓存。

### 5.3 判定顺序

```text
1. 访问类型（未声明 → 403）
2. **审计熔断检查（全局，R68/R99）**：`state=tripped` / `pending>0` / 查询失败 → 503
   ★ 解析类型在熔断之前；熔断在 public 放行之前（与 §2.2.5 一致）
3. public → 放行（此时已通过熔断检查）
4. refresh_cookie → 校验后放行
5. authenticated/permission → Bearer + Session + user.status
6. 强制改密门禁
7. authenticated → 资源归属校验
8. permission：
   a. 路由必须声明 permission_code（否则 403）
   b. 权限码存在且 is_deprecated=0（否则 403）
   c. isSuper → 审计 super_access（fail-closed）→ 放行
   d. code ∈ P(u) → 放行；否则 403 + permission_denied
```

### 5.4 错误码

| 场景 | code | HTTP |
|---|---|---|
| Access 过期 | `AUTH_TOKEN_EXPIRED` | 401 |
| Token 非法 | `AUTH_TOKEN_INVALID` | 401 |
| 会话终止 | `AUTH_SESSION_REVOKED` | 401 |
| 刷新重放 | `AUTH_REFRESH_REPLAY` | 401 |
| 无权限 | `AUTH_FORBIDDEN` | 403 |
| 强制改密 | `AUTH_PASSWORD_CHANGE_REQUIRED` | 403 |
| CSRF | `AUTH_CSRF_FAILED` | 403 |
| Origin | `AUTH_ORIGIN_REJECTED` | 403 |
| 登录锁定 | `AUTH_LOGIN_LOCKED` | 429 |
| 无 signing | `AUTH_SIGNING_UNAVAILABLE` | 503 |

---

## 6. 菜单下发（自包含）

```text
menus = ⋃{ M(r), r 启用 } → 按 id 去重
        → 过滤 status=1 且 visible=1
        → 过滤 permission_code（父与子都过滤）
        → 组树
```

| 规则 | 内容 |
|---|---|
| 父级权限 | 父级也必须通过权限码过滤；不满足则**整棵子树不下发** |
| `visible=0` | 不下发导航（**隐藏≠API 禁止**） |
| 父级不可用 | 整棵子树排除，不返回孤立子节点 |
| **父节点不存在** | 该节点及其子树排除 + 记数据异常日志（R29 补充） |
| **循环父级** | 遍历时记录 visited，发现环则**丢弃环上节点**并告警，不得死循环（R29 补充） |
| `menus` | 仅展示，不参与准入 |

---

## 7. H1 审计（R34/R35 修订）

### 7.1 表结构（T04 自有 Migration）

```sql
CREATE TABLE `auth_audit_log` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `event_type`    VARCHAR(48)  NOT NULL                COMMENT '事件类型',
  `actor_user_id` BIGINT UNSIGNED NULL DEFAULT NULL    COMMENT '操作者，未登录为 NULL',
  `target_type`   VARCHAR(32)  NOT NULL DEFAULT ''     COMMENT 'user|session|role|api_resource|空',
  `target_id`     VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '目标标识',
  `result`        VARCHAR(16)  NOT NULL                COMMENT 'success|failure',
  `request_id`    VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                  COMMENT '请求ID（沿用T01：8-64字符 [A-Za-z0-9_-]，大小写敏感）',
  `operation_id`  VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
                  COMMENT '恢复幂等键（关键安全操作）；普通事件为 NULL',
  `ip`            VARCHAR(45)  NOT NULL DEFAULT ''     COMMENT '来源IP',
  `user_agent`    VARCHAR(255) NOT NULL DEFAULT ''     COMMENT 'UA',
  `meta`          JSON         NULL DEFAULT NULL       COMMENT '白名单字段，<=2KB(UTF-8字节)',
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '发生时间',
  PRIMARY KEY (`id`),
  KEY `idx_event_created` (`event_type`, `created_at`),
  KEY `idx_actor_created` (`actor_user_id`, `created_at`),
  KEY `idx_request` (`request_id`),
  KEY `idx_created_at` (`created_at`),
  UNIQUE KEY `uk_operation` (`operation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='安全审计日志';
```

> `idx_created_at` 是清理任务的专用索引（R35）：否则"按 `created_at` 删 180 天前"会走全表扫描。

### 7.2 事件字典与分类（R45）

**唯一 `event_type` 字典**——数据库字段是 VARCHAR，但**只允许下列取值**；新增必须走变更评审。

| event_type | 类 | 事务 | 失败策略 | 触发点 / 说明 |
|---|---|---|---|---|
| `login_success` | A | 同事务 | 回滚 → 503 | 登录成功 |
| `login_failure` | B | 独立 | 记日志继续 | 密码错误 / 用户不存在（`meta.reason=bad_credentials`） |
| `login_locked` | B | 独立 | 记日志继续 | 失败达阈值被拒（429） |
| `refresh_success` | A | 同事务 | 回滚 → 503 | 刷新成功（S1/S2） |
| `refresh_replay` | A | 同事务 | 回滚 → 503 + **持久 pending** | 重放（S3/S4）；**唯一两类之一** |
| `session_revoked` | A | 同事务 | **按来源分**（见下） | 三种来源：管理员撤销（入台账）、普通 logout/本人撤销（不入）、T04 检测到用户禁用或缺失（不入） |
| `session_timeout` | A | 同事务 | 回滚 → 503（**不建 pending、不留熔断**） | 超时终止（`meta.reason=idle_timeout\|absolute_timeout`）；下次请求会重新判定 |
| `session_evicted` | A | 同事务 | 回滚 → 503（**不建 pending、不留熔断**） | 超 5 会话被淘汰；登录可重试 |
| `user_disabled` | A | 同事务 | 回滚 → 503 | **T06 执行了禁用操作**；T04 的"检测到已禁用"不记此事件（R81，见下） |
| `password_changed` | A | 同事务 | 回滚 → 503 | 用户本人改密（含强制改密） |
| `password_reset_by_admin` | A | 同事务 | 回滚 → 503 | 管理员重置 |
| `role_status_changed` | A | 同事务 | 回滚 → 503 | 角色启停（T06） |
| `role_permission_changed` | A | 同事务 | 回滚 → 503 | 角色权限变更（T06） |
| `role_menu_changed` | A | 同事务 | 回滚 → 503 | 角色菜单变更（T06） |
| `super_access` | B | 独立 | **fail-closed** | 超管放行 |
| `permission_denied` | B | 独立 | 记日志继续 | 权限不足 |
| `audit_read` | B | 独立 | 记日志继续 | 审计查询留痕 |

**失败策略与台账范围必须一致（R67）**

| 事件 | 审计失败 | 持久 pending | 熔断 |
|---|---|---|---|
| `refresh_replay` | 回滚 | **建** | **是** |
| 管理员单会话撤销 | 回滚 | **建** | **是** |
| `session_revoked`（logout / 本人撤销） | 回滚 | 否 | **否** |
| `session_revoked`（T04 检测到用户禁用/缺失） | 回滚 | 否 | **否** |
| `session_timeout` / `session_evicted` | 回滚 | 否 | **否** |
| 登录 / 刷新成功 / 改密 / 重置 / 禁用 / `role_*` | 回滚 | 否 | **否** |

> **非台账事件不得留下无法收敛的持久熔断**：失败只返回 503，由调用方重试；不得写 pending。

**三层语义必须区分（R52）**

| 位置 | 含义 | 示例 |
|---|---|---|
| `event_type=user_disabled` | **T06 执行了"禁用用户"这一业务操作** | 管理员禁用某账号 |
| `auth_session.end_reason=user_disabled` | **该会话因用户被禁用而终止** | 禁用时的会话撤销、刷新时发现禁用 |
| `meta.reason` | 具体操作原因/来源（不承担事件名职责） | `idle_timeout`、`absolute_timeout`、`replay_detected`、`logout` |

> 因此 `user_disabled` **可以**同时作为业务审计事件和会话终止原因，但二者语义不同，不得混用；`idle_timeout` 等**只**出现在 `end_reason` 或 `meta.reason`，**不**是 `event_type`。

**T04 检测到用户被禁用 / 缺失时的归因（R81）**

| 场景 | event_type | meta |
|---|---|---|
| T06 管理员执行禁用 | `user_disabled` | `reason=admin_disabled` |
| T04 刷新时发现用户已禁用并终止会话 | **`session_revoked`** | `reason=user_disabled` |
| T04 刷新时发现用户行缺失并终止会话 | **`session_revoked`** | `reason=user_disabled` + `anomaly=user_missing` |

> 语义区别：前者是"**我执行了禁用**"，后者是"**我发现了禁用并据此撤销会话**"。不能把检测写成执行。

### 7.3 `meta` 白名单与限制

**允许的键（完整清单，共 14 个）**：

`reason`、`from_reason`、`permission_code`、`route`、`method`、`target_username`、`session_id`、`anomaly`、`query_from`、`query_to`、`query_event_type`、`page`、`page_size`、`result_count`

| 限制 | 规定 |
|---|---|
| 结构 | JSON 对象，**扁平**（不嵌套），**单条最多 12 个键**（白名单 14 个，单次不必全用） |
| 大小 | 序列化后 **UTF-8 字节 ≤ 2048** |
| 类型 | 全部为 string / int / bool，不含数组；**按下表逐字段约束** |

**字段级类型（R98）**

| 字段 | 类型 | 说明 |
|---|---|---|
| `reason` / `from_reason` | string | 枚举值，不接受自由文本 |
| `permission_code` / `route` / `method` | string | |
| `session_id` / `target_username` | string | **`session_id` 必须保持字符串**，禁止被转成整数 |
| `anomaly` | string | 如 `user_missing`、`clock_anomaly` |
| `page` / `page_size` / `result_count` | int | 非负整数 |
| `query_from` / `query_to` / `query_event_type` | string | 时间用 ISO8601 字符串 |
| 越界 | 超限、含非白名单键、或字段类型不符 → 拒绝写入（A 类视为失败；B 类降级为最小 `{"reason":"meta_rejected"}`） |
| 降级边界 | 降级**只作用于审计记录**；**不得**把原始非法 `meta` 写进普通日志或异常上下文 |

### 7.4 敏感字段禁记（扩充）

禁止写入任何日志、审计、异常上下文：

- 明文密码、密码哈希
- Refresh 明文及完整摘要（只可记 `session_id`）
- Access Token 全文
- Cookie 值（含 CSRF Cookie）
- `Authorization` 头原文
- **CSRF Header 原文**
- **完整请求体**
- **查询字符串中的凭证类参数**
- **数据库连接串/账号/密码**
- **其他配置密钥**
- 任何私钥材料

> **禁止把 `Request` 对象、异常对象、`$_SERVER` 直接序列化进 `meta` 或日志。**

### 7.5 关键安全操作的持久化协议（R47/R48/R49）

**问题演进**

| 版本 | 缺陷 |
|---|---|
| v0.5 | 30s 定时熔断到期自动放行，失败的撤销从未补做 |
| v0.6 | 先事务、失败后才写台账 → **事务回滚与落盘之间崩溃**，Session 仍 active 且无任何记录 |
| **v0.7** | **先落意图、再动数据库**：任何一步崩溃都留有持久记录 |

#### 7.5.0 适用范围（R55）

**只有"攻击驱动、且必须确保撤销最终完成"的操作进入持久台账**；其余 A 类事件失败时只需回滚并返回 503，由用户/管理员重试。

| 事件 | 失败时状态 | 入台账 | 理由 |
|---|---|---|---|
| `refresh_replay` | 撤销未完成，会话仍 active | **是** | 攻击者驱动的强制撤销，丢失即安全漏洞 |
| 管理员单会话撤销（`admin_revoked`） | 撤销未完成 | **是** | 人工安全处置，必须最终生效 |
| `session_timeout` / `session_evicted` | 会话未被标记 | 否 | 下次请求重新判定，自愈 |
| `login_success` / `refresh_success` | 无残留 | 否 | 回滚即可 |
| `password_*` / `user_disabled` / `role_*` | 状态未变 | 否 | 可重试 |

**操作模型**

| intent_type | 来源 | 恢复时行为 |
|---|---|---|
| `replay_candidate` | Refresh 预判 | **重新判定 B9**，不中则取消 |
| `admin_revoke` | 管理员操作 | **直接完成撤销** |

> 多会话批量撤销（禁用、全端登出、改密）**不入台账**，回滚后状态自洽；将来纳入需新增 `revoke_user_sessions` 类型。

#### 7.5.1 状态存储：数据库表（R99，依据 S1 实测）

**为什么不用文件协议**：实测（S1）显示当前 Windows 环境**无法对目录流 `fsync`**，文件方案承诺的"落盘后可验证"在该平台不成立；改用 InnoDB 事务，跨平台、跨 Worker 一致，且崩溃恢复由 redo log 保证。

**新增两张表（T04 自有 Migration）**

```sql
CREATE TABLE `auth_runtime_state` (
  `id`          TINYINT UNSIGNED NOT NULL COMMENT '固定为1',
  `state`       VARCHAR(16)  NOT NULL DEFAULT 'healthy' COMMENT 'healthy|tripped',
  `generation`  BIGINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '每次恢复+1',
  `tripped_at`  DATETIME     NULL DEFAULT NULL COMMENT '最近触发时间',
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin COMMENT='认证运行时状态（单行）';

CREATE TABLE `auth_pending_op` (
  `operation_id`          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `intent_type`           VARCHAR(32) NOT NULL COMMENT 'replay_candidate|admin_revoke',
  `request_id`            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `session_id`            CHAR(26)    NOT NULL,
  `user_id`               BIGINT UNSIGNED NOT NULL,
  `actor_user_id`         BIGINT UNSIGNED NULL DEFAULT NULL,
  `end_reason`            VARCHAR(32) NOT NULL,
  `event_type`            VARCHAR(48) NOT NULL,
  `presented_token_hash`  CHAR(64)    NULL DEFAULT NULL,
  `observed_hash_slot`    VARCHAR(8)  NULL DEFAULT NULL,
  `observed_rotated_at`   DATETIME    NULL DEFAULT NULL,
  `observed_grace_used`   TINYINT UNSIGNED NULL DEFAULT NULL,
  `created_at`            DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `attempts`              INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`operation_id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_session` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin COMMENT='待完成的认证安全操作';

INSERT INTO `auth_runtime_state` (`id`,`state`) VALUES (1,'healthy');
```

**放行条件（单次查询即可判定）**

```sql
SELECT s.state,
       EXISTS(SELECT 1 FROM auth_pending_op LIMIT 1) AS has_pending
  FROM auth_runtime_state s WHERE s.id = 1;
```

| 条件 | 说明 |
|---|---|
| 查到状态行 | **查不到 → 503**（不得默认 healthy） |
| `state = 'healthy'` | 未被熔断 |
| `has_pending = 0` | 没有未完成的安全操作 |

> 用 `EXISTS ... LIMIT 1` 而非 `COUNT(*)`：pending 积压时不必全量计数，命中索引即可返回。

**`generation` 的用途（明确，不做隐藏语义）**

| 项 | 规定 |
|---|---|
| 递增时机 | **仅在解除熔断成功时 +1** |
| 用途 | 观测与审计（同一次 tripped 周期内不变）；便于排查“什么时候恢复过” |
| **不用于** | 不用它做并发控制——并发正确性由 **行锁 + 事务内复核** 保证；旧恢复任务即使读到旧 generation，也会在行锁内被复核挡下 |

**数据库生命周期的一致性要求**

| 场景 | 要求 |
|---|---|
| MySQL 崩溃重启 | 状态与 pending 都在同一事务体系内，重启后以已提交数据为准；未提交的 trip 视为未发生（本次请求已 503） |
| 备份恢复 | 恢复到较旧备份可能“丢掉 tripped 或 pending” → 恢复后**必须执行一次 `auth:audit-recover` 复核**，并在运维清单中注明 |
| 主从切换 | 认证写路径要求读写一致（同一实例或强一致读）；**禁止把状态查询打到延迟从库** |
| 表被误清空 | 状态行缺失 → **503**；由恢复命令补种子行并复核后才能放行 |

**`presented_token_hash` 的敏感性**

- 它是 Refresh 凭据的摘要，按**敏感认证材料**对待；
- 只允许出现在 `auth_pending_op`，**禁止**写入 `auth_audit_log.meta`、应用日志、异常上下文；
- 恢复命中或取消后随该行删除。

> **数据库不可用 ⇒ 查询失败 ⇒ 503**。原文件方案里"台账与哨兵都写失败"的兜底问题，在 DB 方案中自然消失：状态就存在 DB 里，DB 挂了谁也读不到。

#### 7.5.2 触发熔断（意图先行）

```text
① 判定需要关键安全操作（replay / admin revoke）
② 生成 operation_id
③ 短事务（不含业务写）：
     BEGIN
       INSERT INTO auth_pending_op (...)
       UPDATE auth_runtime_state SET state='tripped',
              tripped_at = COALESCE(tripped_at, NOW()) WHERE id=1
     COMMIT
   ├─ 成功 → 所有 Worker 的下一次状态查询即 503
   └─ 失败 → 返回 503；DB 故障时全部请求同样 503，无需额外哨兵
④ 业务事务：锁 sys_user → 锁 auth_session → 撤销 + 审计（带 operation_id）→ COMMIT
⑤ 提交确认后删除 pending 行
```

| 崩溃点 | 状态 | 恢复 |
|---|---|---|
| ③ 之前 | 无变化 | 无 |
| ③ 提交、④ 之前 | pending 存在、state=tripped | 恢复补做 |
| ④ 提交、⑤ 之前 | 已撤销+审计，pending 残留 | 命中幂等分支 → 删 pending |
| ③ 失败 | 无 pending、state 仍 healthy | 本次请求 503；数据库操作未开始，下次刷新重新判定 |

#### 7.5.3 幂等恢复与并发（R56/R60/R61/R75/R77/R84/R88/R89）

```text
对每个 pending（按 created_at 升序）：
  ① BEGIN
  ② SELECT ... FROM auth_pending_op WHERE operation_id=? FOR UPDATE
     ├─ 不存在（已被并发处理）→ COMMIT 跳过
     └─ 存在 → 继续
  ③ SELECT operation_id,...,meta FROM auth_audit_log
       WHERE operation_id=? FOR UPDATE
     ├─ 已存在 → 按"一致性核对"判定 → 一致则删 pending；不一致保持熔断
     └─ 不存在 → 继续
  ④ 锁 sys_user → 锁 auth_session
  ⑤ 按 intent_type 分派（与在线判定的顺序完全一致）：
     replay_candidate：
       1) Session 存在性/归属/既有终态
       2) 用户存在性/启用
       3) 摘要是否仍可定位
       4) 绝对/空闲超期
       5) 仅当仍可能 B9 且 slot=prev → rotated_at / Δ
       6) 宽限判定
       ├─ Session 不存在/归属不一致 → 数据异常：保留 pending + 熔断 + 告警
       ├─ Session 已终止 → 取消候选（不覆盖归因、不写 replay 审计）
       ├─ 用户不存在 → 保留 pending，人工核实
       ├─ 用户已禁用 → 取消候选（不写 replay）
       ├─ 摘要已换代 → 取消候选
       ├─ 超期 → 取消候选（CLI 不做业务清理）
       ├─ rotated_at 空 / Δ<0 → 保留 pending + 告警
       └─ 仅 prev 有效 ∧ active ∧ 用户正常 ∧ 宽限不成立 → 撤销 + refresh_replay 审计
     admin_revoke：
       ├─ active → 撤销（admin_revoked）+ 审计
       ├─ 已终止 → 不覆盖归因；审计 already_terminated + from_reason
       └─ Session/User 缺失或归属异常 → 保留 pending + 熔断 + 人工
  ⑥ 需要写入的分支：撤销 + 审计同一事务 → COMMIT
  ⑦ **提交确认后**删除 pending 行（DELETE，独立语句）
```

**一致性核对（所有"已存在 operation_id"路径）**：`operation_id / event_type / target_type / target_id / actor_user_id / request_id` 全等，`result=success`，`meta.reason`（及 `already_terminated` 时的 `from_reason`）与终态匹配，Session 终态符合对应允许集。

| 约束 | 内容 |
|---|---|
| 删除时机 | 只在数据库确认提交之后 |
| 不一致 | 不自动修复、不删 pending、保持熔断 |
| 并发 | pending 行 `FOR UPDATE` 串行化同一 operation_id；不同 operation_id 互不阻塞 |
| 重试上限 | 单条连续失败 5 次 → 停止机会式重试，只告警 |

#### 7.5.3.1 管理员撤销的在线路径（R76）

```text
BEGIN → 锁 sys_user → 锁 auth_session
├─ active   → UPDATE status=revoked, end_reason=admin_revoked, ended_at=now
│             + INSERT session_revoked（reason=admin_revoked）
└─ 已终止   → 不改状态与原因
              + INSERT session_revoked（reason=already_terminated, from_reason=实际原因）
COMMIT
```

#### 7.5.4 放行检查与 fail-closed

| 位置 | 检查 |
|---|---|
| AccessGuard 入口（解析 Bearer 之前） | `assertHealthy()`：state=healthy 且 pending=0，否则 503 |
| 登录入口（public） | **同样检查**；熔断期间不创建 Session |
| SessionValidator / 刷新入口 | 防御性复查 |
| CLI `auth:audit-recover` | 唯一不经过 HTTP 检查的通道 |

| 场景 | 处理 |
|---|---|
| 状态查询本身失败（DB 不可用/超时） | **503**，不放行 |
| 查询结果为 tripped 或 pending>0 | 503 |
| 缓存 | **不允许跨请求缓存**；每次请求实时查询（单行主键 + 计数，代价可忽略） |

#### 7.5.5 解除熔断（R91）

只有恢复命令执行，HTTP 请求**从不**写状态：

```text
① BEGIN
② SELECT * FROM auth_runtime_state WHERE id=1 FOR UPDATE
   ├─ 已是 healthy → 直接 COMMIT 返回（幂等）
   └─ tripped → 继续
③ 确认 pending 计数 = 0
④ 确认 NOW() >= tripped_at + AUTH_BREAKER_COOLDOWN_SECONDS（默认 30s）
⑤ UPDATE auth_runtime_state SET state='healthy', generation=generation+1,
        tripped_at=NULL WHERE id=1
⑥ COMMIT
```

| 失败 | 处理 |
|---|---|
| pending 未清空 / 冷却未到 | 不解除，保持 tripped |
| 事务失败 | 回滚，保持 tripped；下次重试 |
| 并发两个恢复命令 | 行锁串行化；后者看到已 healthy，直接返回 |

**必须有定时任务（运维要求）**

`auth:audit-recover` 需要被**周期性调用**（建议每 30s），否则一次熔断后服务会一直 503，直到有人手动执行。

| 命令行为 | 说明 |
|---|---|
| 先排空 pending | 逐条按 §7.5.3 恢复；单条失败不阻塞其他条目 |
| 再尝试解除 | pending 为空且冷却已过 → 执行 §7.5.5 的 release |
| 退出码 | 全部成功 0；有条目失败或未达解除条件 → 非 0，供监控告警 |
| 并发 | 多个实例同时跑是安全的（行锁 + 幂等） |

#### 7.5.6 人工恢复流程（R85 适配）

```text
1. 保持熔断（HTTP 仍 503）
2. 只读导出：auth_pending_op 全部行 + 相关 auth_audit_log 记录（不改原始数据）
3. 逐条核对：operation_id → Session 终态 / 审计记录 / meta
4. 未完成的：修正数据或补写 pending 行，交由 auth:audit-recover 执行
5. 已完成的：按一致性规则核对，确认可删除 pending
6. 全部处置后：执行恢复命令收敛，再由其解除状态
7. 无法核实 → 保持 tripped，不得为恢复服务而删除待处理记录
```

#### 7.5.7 运行环境（R94/R99）

| 要求 | 规定 |
|---|---|
| PHP | **≥ 8.0**（rc6 起不再依赖目录 `fsync`） |
| 架构 | 64 位（`PHP_INT_SIZE === 8`） |
| 数据库 | MySQL 8.0+ 必须可用；状态读写走事务；**禁止把状态查询打到延迟从库** |
| 平台 | **Windows / Linux 同一套实现**：状态在数据库，无文件锁、无目录 fsync、无平台差异 |
| 部署形态 | V1.0 **仅支持单机多 Worker**；多机/多活不在范围内（需另行设计共享一致性方案） |
| Worker 前置 | 每个 Worker 连同一个主库；恢复命令由单实例定时任务运行即可（行锁保证并发安全） |
| 迁移 | `auth_runtime_state` 种子行由 T04 Migration 写入 |

**平台验收门槛（D-T04-16 条件）**

| 项 | 验收方式 |
|---|---|
| 状态一致性 | 两个 Worker 并发触发/解除，最终状态与 pending 一致 |
| 数据库故障 | 停库后认证全部 503；恢复后无需重启即可恢复判定 |
| 备份恢复 | 回滚到旧备份后，执行一次 `auth:audit-recover` 复核并确认状态 |
| Windows / Linux | 同一套用例两端跑通（不再有文件系统差异项） |

### 7.6 保留与清理

| 项 | 规定 |
|---|---|
| 保留期 | **180 天**，配置项 `AUTH_AUDIT_RETENTION_DAYS` 可调（D-T04-12） |
| 周期 | 每日一次（低峰） |
| 批次 | 每批 ≤5000 行，循环至删完或达时间上限 |
| 失败 | 记日志 + 告警，下一周期重试；不阻塞业务 |
| 账号 | 独立维护账号，仅该表 `DELETE` |
| 应用账号 | 仅 `SELECT, INSERT` |

### 7.7 查询接口

`GET /api/v1/system/audit`（`permission` + `sys.audit.read`）

| 参数 | 规则 |
|---|---|
| `from` / `to` | 可选；默认最近 7 天；跨度 ≤90 天 |
| `event_type` | 可选，精确匹配 |
| `actor_user_id` | 可选 |
| `request_id` | 可选，精确匹配 |
| `page` / `page_size` | 默认 1 / 20，`page_size ≤100` |
| 排序 | `created_at DESC, id DESC` |
| 响应 | `{list, total, page, page_size}` |

**读取留痕**：每次查询写 `audit_read`（B 类），`meta` 记录 `query_from/query_to/query_event_type/page/page_size/result_count`。

### 7.8 跨模块审计责任（R38）

| 责任 | 归属 |
|---|---|
| 审计写入能力（`AuditWriter`） | **T04 基座提供** |
| 认证/会话/密码事件 | T04 产生 |
| 用户禁用、角色状态/权限/菜单变更、全端登出 | **T06 产生**，调用 `AuditWriter` |
| 事务归属 | **谁开启业务事务，审计就加入谁的事务** |
| 禁止 | T06 不得通过 T04 的 Controller 旁路写审计；不得自建审计表 |
| 新增模块 | 必须遵守同一契约（A/B 分类、白名单、禁记清单） |

---

## 8. H2 会话上限

已并入 §2.1 第 5–6 步：锁 `sys_user` → 终止逻辑过期 → 统计有效 → ≥5 撤最旧（`concurrency_evicted`）→ 建会话。

---

## 9. Seeder（R38 补充）

**设计源头**：T03 v0.6 §9，**D23–D30 全部遵守**。

| 规则 | 引用 |
|---|---|
| 弃 ODKU / INSERT IGNORE，统一 SELECT→判定→INSERT/UPDATE | T03 D23 |
| 1062 与 1213 共用一次整体重启额度；1205 回滚不重试 | T03 D24 / D26 |
| 重试从第一步重跑 | T03 D24 |
| 候选密码隔离、回滚作废、仅成功创建时输出 | T03 D27 |
| 单一顶层事务；`$transTimes` 归零 | T03 D30 |
| 不自动删表；结构不完整即中止 | T03 D29 |

**T04 额外验收**

| # | 用例 |
|---|---|
| 1 | 新增权限码 `sys.audit.read` 首次插入成功 |
| 2 | 重复执行 Seeder → 不产生第二行（幂等） |
| 3 | 已有运营配置（如角色名称被人工改过）→ Seeder 不覆盖 |
| 4 | 1062 / 1213 / 1205 三类故障注入 |
| 5 | 候选管理员密码在事务回滚后**不输出、不写日志、不被下次尝试复用** |
| 6 | 1062 / 1213 重试**从第一步重跑**，最终无重复权限码、无部分写入 |

---

## 10. 接口契约（自包含）

**与 T01 统一契约的关系（R98）**：本节只描述 `data` 的业务字段；**envelope、Request ID、异常映射一律沿用 T01**，不另造响应结构。

| 项 | 来源 |
|---|---|
| 响应结构 | `{code, message, data, request_id}`（T01） |
| Request ID | 请求头透传、响应头回显、日志一致（T01） |
| 异常映射 | T01 的 8 行映射表 + 本节错误码表 |
| HTTP 状态 | 401 认证 / 403 权限或 CSRF / 415 媒体类型 / 429 限流 / 503 依赖或熔断 |
| Cookie | `Set-Cookie` 仅登录、刷新；清除仅登出、改密 |

### 10.1 通用约定

| 项 | 约定 |
|---|---|
| 传输 | `application/json; charset=utf-8` |
| 响应体 | `{code, message, data, request_id}`；`data` 只能是对象或 `null` |
| 请求 ID | `X-Request-Id`（8–64 `[A-Za-z0-9_-]`），响应头回显 |
| ID | 用户/会话/菜单 ID 在 JSON 中一律为**字符串**（十进制规范化） |
| 时间 | ISO-8601 UTC，如 `2026-12-10T10:00:00Z` |
| 未知字段 | 请求中忽略；响应不会出现未声明字段 |

### 10.2 端点索引

| 方法 | 路径 | 类型 | 请求 | 响应 data |
|---|---|---|---|---|
| POST | `/api/v1/auth/login` | public | JSON | 登录结果 |
| POST | `/api/v1/auth/refresh` | refresh_cookie | Cookie + CSRF | 新 Access |
| POST | `/api/v1/auth/logout` | authenticated | 无 | `null` |
| GET | `/api/v1/auth/me` | authenticated | 无 | 用户+权限+菜单 |
| POST | `/api/v1/auth/change-password` | authenticated | JSON | `null` |
| GET | `/api/v1/auth/sessions` | authenticated | 无 | 会话列表 |
| DELETE | `/api/v1/auth/sessions/{sid}` | authenticated | 无 | `null` |
| DELETE | `/api/v1/auth/users/{uid}/sessions/{sid}` | permission `sys.session.revoke` | 无 | `null` |
| GET | `/api/v1/system/audit` | permission `sys.audit.read` | Query | 审计分页 |

### 10.3 字段级契约

#### POST `/api/v1/auth/login`

| 字段 | 类型 | 必填 | 约束 |
|---|---|---|---|
| `username` | string | 是 | 3–64，`^[a-z0-9._-]+$` |
| `password` | string | 是 | 1–128 字节 |

响应 `data`：`access_token`(string)、`expires_in`(int=900)、`user.id`(string)、`user.username`(string)、`user.nickname`(string)、`user.must_change_password`(bool)。

错误：`AUTH_INVALID_CREDENTIALS`(401)、`AUTH_LOGIN_LOCKED`(429)。

#### POST `/api/v1/auth/refresh`

请求：Cookie `ms_rt`（prod `__Secure-ms_rt`）+ `X-CSRF-Token`（= `ms_csrf`/`__Host-ms_csrf`）。

响应 `data`：`access_token`(string)、`expires_in`(int=900)；同时轮换两枚 Cookie。

错误：`AUTH_TOKEN_INVALID`、`AUTH_REFRESH_REPLAY`、`AUTH_SESSION_REVOKED`、`AUTH_CSRF_FAILED`、`AUTH_ORIGIN_REJECTED`、415。

#### POST `/api/v1/auth/logout`

无 body；`data: null`；清除两枚 Cookie。错误：`AUTH_TOKEN_INVALID`、`AUTH_SESSION_REVOKED`。

#### GET `/api/v1/auth/me`

`data`：`user{id,username,nickname,must_change_password}`、`permissions[]`(string)、`menus[]`(树)。

菜单节点：`id`(string)、`parent_id`(string)、`type`(`directory|menu`)、`name`、`path`、`component`、`icon`、`sort`(int)、`visible`(bool)、`children`(array，叶子为 `[]`)。

#### POST `/api/v1/auth/change-password`

| 字段 | 类型 | 必填 | 约束 |
|---|---|---|---|
| `old_password` | string | 是 | 1–128 |
| `new_password` | string | 是 | 12–128，且 ≠ `old_password` |

`data: null`；成功后清 Cookie 并要求重新登录。错误：401、422。

#### GET `/api/v1/auth/sessions`

`data.list[]`：`id`(ULID)、`login_ip`、`user_agent`、`device_label`、`created_at`、`last_seen_at`、`absolute_expires_at`、`current`(bool)。

#### DELETE `/api/v1/auth/sessions/{sid}`

`sid` 为 26 位 ULID；仅本人。`data: null`。错误：`AUTH_FORBIDDEN`、404。

#### DELETE `/api/v1/auth/users/{uid}/sessions/{sid}`

需 `sys.session.revoke`；`data: null`；目标已终止时幂等返回成功。错误：`AUTH_FORBIDDEN`、404。

#### GET `/api/v1/system/audit`

Query：`from`/`to`（默认最近 7 天，跨度 ≤90 天）、`event_type`、`actor_user_id`、`request_id`、`page`/`page_size`（默认 1/20，≤100）。

`data`：`list[]`、`total`(int)、`page`(int)、`page_size`(int)。

`list[]` 元素：`id`(string)、`event_type`、`actor_user_id`(string|null)、`target_type`、`target_id`、`result`(`success|failure`)、`request_id`、`ip`、`created_at`、`meta`(object|null)。

---

## 11. 配置

| 配置 | 说明 |
|---|---|
| `JWT_ISSUER` / `JWT_AUDIENCE` / `JWT_TTL=900` / `JWT_LEEWAY=30` | |
| `JWT_KEY_DIR` / `JWT_REGISTRY` | 密钥目录与 Registry 路径（统一命名，见 R94） |
| `AUTH_COOKIE_PROFILE` | `dev` / `prod`：决定 Cookie 名称与 Secure，启动自检校验 |
| `AUTH_REFRESH_TTL=28800` / `AUTH_IDLE_TTL=1800` / `AUTH_ABSOLUTE_TTL=28800` | |
| `AUTH_GRACE_SECONDS=10` / `AUTH_MAX_SESSIONS=5` | |
| `AUTH_COOKIE_SECURE` | 生产 true；与环境不一致则启动失败 |
| `AUTH_TRUSTED_ORIGINS` / `AUTH_TRUSTED_PROXIES` | 白名单 / CIDR |
| `AUTH_ARGON2_*` | 参数化 |
| `AUTH_AUDIT_RETENTION_DAYS=180` | 可调 |
| `AUTH_BREAKER_COOLDOWN_SECONDS=30` | 解除熔断的最短冷却 |

---

## 12. 事务与锁清单

| 用例 | 事务 | 锁 | 重试 |
|---|---|---|---|
| 登录 | ✅ | **`sys_user` → `auth_session`**（清理过期、淘汰、建会话） | 1213 一次 |
| 刷新 | ✅ | `sys_user` → `auth_session` | 1213 一次 |
| 自助改密 / 管理员重置 | ✅ | **`sys_user` → `auth_session`**（两者都要更新会话） | 1213 一次 |
| 撤销会话（本人） | ✅ | `auth_session` | 1213 一次 |
| 撤销会话（管理员）/ 用户禁用 | ✅ | `sys_user` → `auth_session` | 1213 一次 |
| Session 超时复核 | ✅（仅疑似超时） | `auth_session`（不取用户锁） | 1213 一次 |
| 登记熔断意图 | ✅ 短事务 | `auth_runtime_state` 单行 + `auth_pending_op` 插入 | 不重试（失败即 503） |
| 解除熔断（CLI） | ✅ | `auth_runtime_state` 行锁 | 下一次重试 |
| `/auth/me`、RBAC 判定、审计查询 | ❌ | — | — |

**统一错误处理**：1213 重试一次；1205 回滚 503；其他回滚；退出后 `$transTimes` 归零。

---

## 13. 失败与降级

| 场景 | 行为 |
|---|---|
| MySQL 不可用 | 503（含熔断状态查询失败） |
| Redis 不可用 | 仅登录 fail-closed；已有 Session 不受影响 |
| Registry 读取失败 | 503（fail-closed），不用旧密钥 |
| 无 signing 密钥 | 签发接口 503 `AUTH_SIGNING_UNAVAILABLE`；验签照常 |
| 密钥位数/权限不符 | 启动失败 |
| A 类审计失败：`refresh_replay` | **意图先行**（pending 行 + state=tripped 同事务）；事务失败 → 保留 pending → 503；恢复补做后由 CLI 解除 |
| A 类审计失败：管理员单会话撤销 | 同上（同样进入 pending，恢复补做） |
| A 类审计失败：其他事件（登录成功、刷新成功、改密、重置、超时、淘汰、禁用、`role_*`） | **业务事务回滚 → 503**；不写 pending；由客户端/管理员重试 |
| B 类审计失败 | 记日志继续；`super_access` 拒绝放行 |
| 时钟异常（负时间差） | 503 + 告警；**不撤销、不记 replay** |

---

## 14. 验收计划

| 组 | 用例 |
|---|---|
| A 认证 | 正确/错误/不存在/禁用/锁定（第 5 次失败后第 6 次请求 429） |
| B 会话 | 5 上限、逻辑过期先清理、空闲、绝对、**B3 不覆盖历史归因** |
| C 并发 | 登录×改密/重置/禁用；刷新×超时；并发刷新（S6）；**在途请求不被追溯中断**（R46） |
| D 刷新 | B1–B11 全分支；S1/S2/S3/S5；CT/Origin/CSRF；`sub` 不一致；**签发失败必须回滚且不消耗 Refresh**（R41） |
| E 密码 | 改密撤会话、强制改密、重置不改时间 |
| F 授权 | 403、超管审计、未声明类型、废弃权限码被拒 |
| G 菜单 | 并集、`visible=0`、父级无权限整树排除、**父缺失/环检测** |
| H 审计 | A/B 分类；**重放审计失败 → 回滚 + 503 + 持久熔断**；**熔断到期不自动放行**；**pending 清空且冷却过后由 CLI 解除**；状态查询失败 → fail-closed；并发登记不丢条目（R40）；只读账号；**禁记字段断言**；`meta` 白名单（14 键/单条≤12）与 2KB；清理走 `idx_created_at`；`audit_read` 留痕 |
| I 密钥 | 轮换 16min；**仅验签态可撤销并可验签**；**全部 revoked 仍可启动且任何 kid 401**（R41）；**mtime 不变也生效**；kid 文件不可原地替换；3072/位数校验；重复键矩阵（嵌套/Unicode/转义/深度/非法 UTF-8）；jku/x5u/HS256；**请求内使用同一密钥快照** |
| J 限流 | 只计失败；阈值后**新请求** 429（在途可完成）；成功清零失败**不改变登录结果**；Redis 故障 503；XFF 全可信回退；非法 XFF 忽略（R44） |
| K Seeder | 权限码幂等、运营配置不被覆盖、1062/1213/1205 注入 |
| L 时间 | **`now >= exp+30` 即过期**；`iat/nbf` 30s 容差；宽限 `0≤Δ≤10s` 且负值告警；**`exp+29` 接受、`exp+30` 拒绝**；库与应用层共用 `JWT_LEEWAY`（R72） |
| M Cookie | 属性齐全；登出/改密清除；**清除与创建属性一致**；CSRF 43 字符与常量时间比较；**CSRF `Path=/` 且 SPA 页面能 `document.cookie` 读到**（R50） |
| **N 持久熔断** | **先登记意图再开事务**：pending 提交后、业务事务前 kill 进程 → 重启后 state=tripped、恢复能补做；**业务提交后崩溃** → 重放命中 `operation_id` 不重复写审计（R47/R48/R99） |
| **O 密钥加载** | **全部 revoked 时不加载任何密钥文件**：删除/移动 PEM 后仍能启动且任何 kid 401（R51） |
| **P 意图两阶段** | 只读预判命中 → **撤销前 pending 已落盘**；终判不再命中 → 意图被安全取消且无写入；**反向竞争**（预判未中、锁内变 B9）→ 回滚后登记意图再重试（R53） |
| **Q 并发登记** | 两个 Worker 并发登记**不同** operation_id → 两条都在，无丢失；同一 operation_id 并发恢复 → 行锁串行化，仅一条生效（R54/R99） |
| **R 台账范围** | `refresh_replay`、管理员单会话撤销 → 入台账；`login_success`/`refresh_success`/`password_*`/`user_disabled`/`role_*`/超时/淘汰 → **不入**（R55） |
| **S 并发恢复** | 两 Worker 同时恢复同一 `operation_id`：后者 1062 → 回滚 → 重查 → 四字段一致 → 删 pending；不一致 → 保持熔断告警（R56） |
| **T Cookie 前缀** | `ms_rt` 用 `__Secure-` 前缀可正常下发（Path 非 `/`）；`__Host-` 用于 `ms_rt` 被拒（R57） |
| **U 运行环境** | PHP < 8.0 / 非 64 位 → 启动失败；数据库不可用 → 所有认证请求 503（R99） |
| **V 候选意图恢复** | 阶段一写入 `replay_candidate` 后进程崩溃，期间并发刷新改变状态 → 恢复**重新判定 B9**：不中则**取消意图、不撤销**（R60）；`admin_revoke` 则直接完成 |
| **W 一致性核对** | 已存在 `operation_id` 但 `actor_user_id`/`request_id`/`target_id` 不一致 → **保持熔断**，不删 pending（R61） |
| **X 跨平台一致** | Windows 与 Linux 行为一致（无文件持久化路径）；同一套测试在两端结果相同（R99） |
| **Y Cookie 生产约束** | 生产 `ms_csrf` 必须 `__Host-`；同名重复 → 拒绝；名称不符环境 → 拒绝；**Domain 属性检测不作为验收项**（不可检测，靠部署前提）（R93） |
| **Z 时钟异常** | `now < rotated_at` → 503 + 告警；**不撤销会话、不写 `refresh_replay`**（R65） |
| **AA 时钟优先** | 阶段一 Δ<0 → **不登记 pending**；恢复时 Δ<0 → **保留 pending 与熔断**，不撤销、不清除（R69） |
| **AB 管理员终态归因** | 恢复时 Session 已终止 → 不覆盖原 `end_reason`；审计 `already_terminated` + `from_reason`；一致性核对按"两种允许结果"判定（R70） |
| **AC 事件策略一致** | 超时/淘汰/登录/刷新/改密失败 → 503 且**不留 pending、不留熔断**；只有重放与管理员撤销留（R67） |
| **AD Cookie 名称** | 生产只认 `__Secure-ms_rt` / `__Host-ms_csrf`；开发只认 `ms_rt` / `ms_csrf`；出现另一套 → 拒绝（R71） |
| **AE 时间适用** | `current` 不判 B9/时钟；`prev`+`rotated_at` 空 → 503 数据异常；**NULL 不得当 0**（R74） |
| **AF 取消不写审计** | 候选意图取消 → 无 `refresh_replay` 审计、`operation_id` 未被占用；在线与恢复一致（R75） |
| **AG 管理员在线终态** | 正常路径遇已终止 Session → 不覆盖归因，审计 `already_terminated` + `from_reason`（R76） |
| **AH 恢复核对含 meta** | 查询必须取 `meta`；`reason`/`from_reason` 与终态一致才删 pending（R77） |
| **AI Cookie 可检测性** | 重复同名可检测（原始 Cookie 头计数）；**Domain 属性不可检测**；子域隔离靠部署约束（R78） |
| **AJ 哈希比较** | 条件更新用 `CAST(... AS BINARY)`；并发改密时影响 0 行且不影响登录（R79） |
| **AK 候选恢复全量复核** | 候选 pending 存在期间 Session 被超时/并发终止、用户被禁用、或事务已提交但 pending 未删 → 恢复时 **B1–B11 复核**：非 B9 一律取消候选，**不写 `refresh_replay`**（R84） |
| **AL 人工恢复** | 只读导出 pending 与审计、禁止先删 pending；未核实条目 → 保持 tripped；全部处置后由 `auth:audit-recover` 解除（R85/R99） |
| **AM Cookie 解析** | 按 Cookie Pair 精确匹配；值中含同名子串不得误判；格式非法 → 拒绝（R86） |
| **AN 并发恢复** | A 先提交、B 取得 pending 行锁后必须发现 A 已写入的审计；`meta` 不一致 → 保持 tripped 并保留 pending（R89/R99） |
| **AO 状态可见性** | trip 事务提交后，其他 Worker 的下一次请求立即 503；release 提交后立即放行；无中间态（R99） |
| **AP trip 后崩溃** | 登记 pending 并置 tripped 后、业务事务前 kill → 重启后仍 503，恢复可补做（R99） |
| **AQ release 失败** | 解除熔断事务失败/未满足前置 → 保持 tripped；不得出现"pending 空但 state 仍 tripped 却被放行"（R99） |
| **AR 登记失败** | `INSERT pending` 失败（DB 故障）→ 所有认证请求 503（状态查询同样失败）；DB 恢复后重试可见（R99） |
| **AS 状态查询失败** | 状态查询报错/超时 → **503**，禁止"查询失败即放行"；不得跨请求缓存（R99） |
| **AT 恢复目标缺失** | `admin_revoke` 恢复时 Session/User 缺失或归属异常 → **保留 pending**、保持熔断（R95） |
| **AU 锁后复核优先** | 初始查询与锁后 `FOR UPDATE` 结果不同 → **以锁后结果为准**；初始命中也要在锁内复核终态（R97） |
| **AV Cookie 环境混用** | 环境与 Cookie 名称不匹配 → 拒绝；prod 配置开发名称 → 启动失败（R98） |
| **AW meta 类型** | 字段类型不符 → A 类失败、B 类降级；降级内容不进入普通日志（R98） |
| **AX Seeder 密码** | 回滚后候选密码不输出、不写日志、不被复用（R98） |

---

## 15. 决策表（D-T04 终态）

| 编号 | 内容 | 状态 |
|---|---|---|
| D-T04-01 | `app/auth/*` 命名空间 | **批准** |
| D-T04-02 | `firebase/php-jwt ^7.3` | **批准**（应用层仍须自做重复键与位数校验） |
| D-T04-03 | 审计表（T04 自有 Migration） | **批准**（按 A/B 分类与熔断策略执行） |
| D-T04-04 | 双表操作统一 `sys_user` → `auth_session` | **批准** |
| D-T04-05 | 超管权限全集 + 路由权限码有效性 | **批准** |
| D-T04-06 | Redis 故障仅登录 fail-closed | **批准** |
| D-T04-07 | 全端登出 T04 不做 | **批准** |
| D-T04-08 | Content-Type 不符 415 | **批准** |
| D-T04-09 | 不引入第三槽 `prev2` | **批准** |
| D-T04-10 | `sys.audit.read` 权限码 | **批准** |
| D-T04-11 | `sys_user.id ≤ PHP_INT_MAX` + **`PHP_INT_SIZE===8` 启动检查** | **批准**（条件已满足） |
| D-T04-12 | 审计保留期 **180 天**（`AUTH_AUDIT_RETENTION_DAYS` 可调） | **批准**（V1.0 默认值） |
| **D-T04-13** | 两阶段意图 + **DB 状态表** + 单事务重放 + **恢复重跑 B1–B11** | **批准**（F02） |
| **D-T04-14** | Cookie：Refresh `__Secure-`；CSRF 生产 `__Host-`；**Cookie Pair 精确解析 + 重复拒绝** | **批准**（F02） |
| **D-T04-15** | `operation_id` + **含 `meta` 的一致性核对** | **批准**（F02） |
| **D-T04-16** | 运行环境：PHP ≥ 8.0、64 位、数据库可用 | **条件批准**：平台实测作为实施门槛（F05） |
| **D-T04-17** | **持久熔断状态协议（DB）**：`auth_runtime_state` + `auth_pending_op`、行锁、trip 先行、release 由 CLI 独占 | **批准**（F02，含验收 AP/AQ/AR/AS） |

---

## 16. 风险

| 编号 | 风险 | 缓解 |
|---|---|---|
| R-T04-01 | 每请求 3 次查库（状态 + 会话 + 用户） | 压测后再议缓存；状态为单行主键查询 |
| R-T04-02 | 熔断导致认证整体不可用 | **pending 清空 + 冷却结束 + CLI 解除**才恢复；未恢复持续 503；监控 pending 数量与最老条目年龄 |
| R-T04-03 | 宽限期实现偏差 | S1–S6 单测 |
| R-T04-04 | 时钟回拨 | 墙上时钟 + 30s leeway；耗时用 `hrtime` |
| R-T04-05 | 并发刷新致单页失效 | 前端 single-flight |
| R-T04-06 | Registry 摘录读取代价 | 文件小、解析结果可缓存 |
| R-T04-07 | 密钥文件权限（POSIX）/ACL（Windows）未收紧 | 启动自检 + 部署清单 |
| R-T04-08 | 重复键扫描与库解析字节不一致 | 先扫原始段、再做摘要比对 |
| R-T04-09 | 审计查询自身成为攻击面 | 分页上限、时间跨度上限、读取留痕 |

---

## 17. 本轮不做什么

不写代码、不装依赖、不建表、不执行 Seeder；不实现 T06 接口。
---

## 18. 设计冻结记录（F01–F08 收口）

| 项 | 内容 |
|---|---|
| 终审结论 | **有条件通过**；T04 收口后冻结为 V1.0 设计基线 |
| 冻结日期 | 2026-12-10 |
| 审查基线 | GitHub `main` @ `5b2cad0`（当时为 rc5），后续以本文件 v1.0 为准 |

**收口对照**

| 编号 | 事项 | 处理 |
|---|---|---|
| F01 | GitHub 仍为 rc5 | ✅ rc6 已合入主线并推送 |
| F02 | D13–D17 状态未批准 | ✅ D13/D14/D15/D17 批准；D16 条件批准 |
| F03 | T02 D-T02-17 未追认 | ✅ 已更新为 Approved |
| F04 | 缺少字段级 API 契约 | ✅ §10.1–§10.3 已补齐 |
| F05 | 平台持久化边界 | ✅ §7.5.7 已明确（DB 状态、单机多 Worker、双平台同实现） |
| F06 | composer.lock 缺失且被忽略 | ✅ 已入库并从 `.gitignore` 移除 |
| F07 | 后端测试不可重现 | ⏳ 实施阶段补充（T01 遗留 L5） |
| F08 | README 过时 | ✅ 已更新 |
| F09 | 前端认证协调机制 | → T05，不阻断 T04 |

**冻结后规则**

1. 不再重新评审已冻结模块（T02/T03/T04）。
2. 发现真实缺陷只改对应代码或条款，不推翻整体设计。
3. 新增需求进入 V1.1 或后续版本。
4. 本冻结**不构成实施授权**：DDL、依赖安装、Seeder、业务代码仍需单独批准。
