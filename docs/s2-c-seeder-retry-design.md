# S2-c Seeder 并发重试设计核对

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `ce3ea6d` |
| 性质 | 仅设计核对；未修改 Seeder、测试、数据库 |
| 依据 | T03 v0.6 §9.4、D24、D26、D30、D27 |

## 1. 冻结设计原文

### 1.1 D24（T03 §0 差异表）

> **D24** | **P0** | 1062 并发处理：**回滚整个 Seeder 事务 → 新事务 → 从第一步重跑**；第二次仍冲突则报错退出；超管冲突并入同一流程。

### 1.2 D26（T03 §0 差异表）

> **D26** | **P0** | 并发失败边界：**1062 不再判断冲突索引**；纳入 **1213 死锁**（同样重试）；**1205 锁等待超时**显式回滚且不重试；**1062 与 1213 共用一次重试额度**。

### 1.3 T03 §9.4

> 整批种子在**一个事务**中执行。任何一步失败，**已写入的部分必须一起回滚**——所以重试不能"只重查失败那一行"，否则前面已回滚的写入不会恢复。
>
> | 驱动错误码 | 处理 |
> |---|---|
> | 1062 Duplicate Entry | 回滚整个事务 → 新事务 → 从第一步重跑 |
> | 1213 Deadlock | InnoDB 已自动回滚受害事务；显式确认回滚 → 新事务 → 从第一步重跑 |
> | 1205 Lock Wait Timeout | 显式回滚整个事务 → 报错退出，不自动重试 |
> | 其他 | 回滚 → 报错退出，不重试 |
>
> 重试额度：**1062 与 1213 共用，总共最多重启一次**。尝试 #2 再次 1062/1213/任何错误 → 回滚 → 报错退出。
>
> 1205 必须显式回滚：MySQL 默认只回滚当前语句，不会自动回滚整个事务。

D30 补充：

> Seeder **只在整个流程最外层**开一次事务；内部业务方法**不得**再嵌套 `startTrans()`；1213 后必须确认事务层级计数归零；第二次尝试应能在同一连接上重新 `startTrans()`。

D27：候选管理员密码仅在最终成功提交且本次确实创建管理员时输出；回滚即作废。

**与审计概括的差异**：T03 未要求"所有 7 个 Seeder 同时在一个事务中"的可执行命令；§9.4 的"整批种子"指一次 Seeder 执行的全部步骤。当前 CLI 按 `-s` 逐个执行，每个 Seeder 是独立批次。该边界需在实施前确认（见 §7）。

## 2. 现有 Seeder 盘点

| Seeder | 写入表 | 幂等方式 | 事务 | 并发风险 | 运营字段保护 |
|---|---|---|---|---|---|
| `SysRoleSeeder` | `sys_role` | `code` 查找；不存在 INSERT；`ops` 用 `b1_insert_if_missing` | 自开/提交/回滚 | `super_admin` 唯一索引、`ops` 并发插入 1062 | 已有角色只校验，不覆盖 name/status/sort/remark |
| `SysPermissionSeeder` | `sys_permission` | 逐条 `code` 查找；缺失 INSERT；存在仅更新 `name/module` | 自开/提交/回滚 | 并发缺失同一 code → 1062 | 不覆盖 `is_deprecated`；`name/module` 为系统定义 |
| `SysMenuSeeder` | `sys_menu` | `path` 查找；缺失 INSERT；存在同步 `component/permission_code` | 自开/提交/回滚 | 并发缺失同一 path → 1062 | `parent_id/name/icon/sort/visible/status` 不覆盖；type 冲突抛错 |
| `SysRolePermissionSeeder` | `sys_role_permission` | 逐对 `b1_exists` 后 INSERT | 自开/提交/回滚 | 并发缺失同一对 → 主键 1062 | 不删除人工绑定 |
| `SysRoleMenuSeeder` | `sys_role_menu` | 逐对 `b1_exists` 后 INSERT | 自开/提交/回滚 | 并发缺失同一对 → 主键 1062 | 不删除人工绑定 |
| `SysAdminUserSeeder` | `sys_user`、`sys_user_role` | `username=admin` 查找；存在校验绑定，缺失报错；不存在按 env 密码创建 | 自开/提交/回滚（存在分支提前 commit 后 return） | 并发创建 admin → `uk_username` 1062；角色绑定主键 1062 | 已存在不重置密码/状态 |
| `AuthRuntimeStateSeeder` | `auth_runtime_state` | 主键 `id=1` 查找后 INSERT | 自开/提交/回滚 | 并发插入 id=1 → 1062 | 已存在不重置 state |

共同现状：

1. 每个 Seeder 自己 `Db::startTrans()`，CLI `seed:run -s` 未再包外层事务；
2. `catch` 后 `rollback` 再抛出，没有 1062/1213/1205 分类与重试；
3. `echo` 在事务内执行——失败尝试会打印"created"等误导信息（虽不含密码）；
4. 并发冲突时第二个进程直接失败，需人工重跑；
5. `SysAdminUserSeeder` 在"已存在"分支先 `commit` 再 `return`，重试协调器改造时必须保持单次事务。

**关键结论**：当前实现不满足 D24/D26；且没有可复用的完整重试协调器。

## 3. 推荐架构

### 3.1 事务所有权

- 由统一协调器 `run_seeder_batch(string $name, callable $body)` 负责：`startTrans → body → commit`；
- 每个 Seeder 的 `run()` 只保留业务步骤，**不再自行 start/commit/rollback**；
- 一次重试 = 从 body 第一步重新执行，绝不对单条 INSERT 重试；
- 协调器内部不嵌套事务；遇到已有的嵌套事务直接报错（D30）。

### 3.2 异常识别

```php
function seeder_mysql_error_code(Throwable $e): ?int
```

- 遍历 `getPrevious()` 链；
- 优先 PDOException `errorInfo[1]`；
- 兼容驱动异常 `getCode()` 为 1062/1213/1205 的情况；
- 只认这三个数字；SQLSTATE（如 23000）不足以判定。

### 3.3 流程

```text
attempt=1
startTrans
  body()
commit         → flush 缓冲输出 → 成功
catch:
  safeRollback（显式；1205 必须）
  code = mysql_code(e)
  if code in (1062,1213) and attempt==1:
      discard 输出缓冲与候选密码
      normalizeTransactionState()（确认 transTimes=0，必要时重连）
      attempt=2 → 从 startTrans 重新执行
  else:
      throw 原始异常（1205 不重试；第二次任何错误不再重试）
```

- 1062 与 1213 共享唯一一次额度；
- 第二次失败保留原始异常链；
- 不重试 1205/其他。

### 3.4 输出与密码

- 每次尝试使用独立输出缓冲；仅在最终 commit 成功后 flush；
- 失败尝试的 `[created]` 等消息丢弃；
- `SysAdminUserSeeder` 的候选密码仅存在于当前尝试作用域，回滚即丢弃；只有本次确实创建且提交成功才允许后续输出（当前实现本就不打印密码，保持不变）。

### 3.5 日志

协调器记录：Seeder 名、错误码、attempt、最终结果；**不记录 SQL 绑定参数、密码、哈希、Token**。可用 `Log::warning` 输出。

## 4. 并发测试设计

### A. 1062 并发插入

- 两个独立 Worker 执行 `RetryProbeSeeder`（测试专用闭包/类，使用 `sys_permission` 唯一 code）；
- Barrier：双方完成 SELECT 后同时 INSERT；
- 一方成功，另一方 1062 → 回滚 → 重试；
- 重试 SELECT 命中已存在记录，跳过 INSERT；
- 断言：仅 1 行、code 唯一、无部分写入、尝试次数=2。

### B. 1213 死锁

- 两连接按相反顺序 `SELECT ... FOR UPDATE` 锁定两行（可用 `auth_runtime_state` 测试行或专用测试数据）；
- Barrier 后交叉加锁触发 1213；
- 断言：受害方识别 1213、完整回滚、仅重试一次；
- 第二次构造成功/再次失败两种用例，验证最多两次尝试、无第三次、无部分写入。

### C. 1205

- 主连接持有目标行锁，Worker 设置 `innodb_lock_wait_timeout=1` 后执行 Seeder body；
- 断言：识别 1205、只执行一次、显式回滚、原始异常保留、不进入重试。

### D. 回归

- 7 个 Seeder 首次初始化、重复执行幂等；
- `MenuSeederTest` 运营字段保护；
- `SysRoleSeeder` 超管唯一校验；
- 密码不输出/不泄漏（如后续增加输出）。

## 5. 预计修改文件（实施阶段，本轮不做）

| 文件 | 变更 |
|---|---|
| `backend/database/seed_support.php` | 新增协调器、错误码识别、事务状态归一、输出缓冲 |
| `backend/database/seeds/*.php`（7 个） | 移除各自事务；业务体交由协调器；缓冲输出；Admin 提前 commit 分支调整 |
| `backend/tests/Support/seeder_worker.php` | 并发 Worker |
| `backend/tests/Integration/SeederRetryTest.php` | 1062/1213/1205/回归 |
| `docs/s2-c-seeder-retry-design.md` | 本文件 |
| `docs/project-status.md` | 状态同步 |

## 6. 不修改范围

- Migration、表结构、索引；
- T03 冻结设计；
- 认证/RBAC/用户/角色/菜单业务；
- 前端；
- `SeedCommand`/ThinkPHP 框架；
- S2-d。

## 7. 未决问题（需确认）

1. **事务批次边界**：T03 §9.4 写"整批种子在一个事务"，但 CLI 实际按 `-s` 逐个 Seeder 执行。建议维持"每个 Seeder 一个整批事务"，不新增全 7 个 Seeder 的单事务命令；如要求全量单事务，需要改 CLI 语义与失败恢复，建议单独立项。
2. **输出缓冲**：为满足"提交成功后才输出"，需把 Seeder 内 `echo` 改为收集后 flush；是否接受这种输出时序变化（失败时不再出现 created 行）。
3. **测试探针**：1062/1213 测试需要测试专用 Seeder/闭包；是否允许新增测试类（不改生产数据模型）。

## 8. 风险与回滚

| 风险 | 缓解 |
|---|---|
| 1213 后框架事务计数不一致 | 显式 rollback + 事务层级检查；必要时重连；测试模拟 |
| 重试重复输出/密码泄漏 | 每次尝试独立缓冲；提交后 flush；不记录敏感值 |
| 重试覆盖运营字段 | 保持现有 SELECT→判定→更新白名单；回归 MenuSeederTest |
| 并发测试不稳定 | Barrier + 进程级锁等待检测；超时失败 |
| 回滚方案 | 单提交可 revert；未改表结构，无需数据回滚 |
