# S2-c Seeder 整批事务与并发重试设计（修订版）

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `29ad3b3` |
| 性质 | 仅设计修订；未修改 Seeder、CLI、测试、数据库 |
| 依据 | T03 v0.6 §6.2、§9.4、§9.5、D24、D26、D30、D27 |

## 0. 本轮裁决

1. **完整初始化 = 一个顶层事务覆盖 7 个 Seeder**，全部完成后统一提交；
2. 新增项目自有聚合入口 `php think seed:bootstrap`；
3. 任意步骤 1062/1213 → 回滚整个批次 → 从第一个 Seeder 重跑，最多一次；
4. 1205 与其他错误 → 回滚整批 → 立即失败，不重试；
5. 每个 Seeder 不再自持事务；单 Seeder 维护入口也走统一协调器；
6. 输出按“整批尝试”缓冲，仅最终提交后 flush；密码严格遵守 D27。

## 1. 冻结设计原文

### 1.1 §6.2（管理员初始化）

> 开启 Seeder 总事务，完成其他种子步骤后提交整个事务。
>
> 提交成功后才输出；输出失败不得建议重跑 Seeder。

### 1.2 §9.4 / D24 / D26

> 整批种子在**一个事务**中执行。任何一步失败，已写入的部分必须一起回滚——所以重试不能“只重查失败那一行”。
>
> | 驱动错误码 | 处理 |
> |---|---|
> | 1062 | 回滚整个事务 → 新事务 → 从第一步重跑 |
> | 1213 | InnoDB 已自动回滚；显式确认回滚 → 新事务 → 从第一步重跑 |
> | 1205 | 显式回滚整个事务 → 报错退出，不自动重试 |
> | 其他 | 回滚 → 报错退出，不重试 |
>
> 重试额度：1062 与 1213 共用，总共最多重启一次。尝试 #2 再次 1062/1213/任何错误 → 回滚 → 报错退出。

### 1.3 执行顺序（T03 §9.5 + T04 补充步骤）

T03 §9.5 的六个业务步骤：角色 → 权限码 → 菜单 → 菜单权限绑定 → 角色菜单绑定 → 管理员，随后整批提交。

运行时状态行不属于 T03 §9.5：T04 §7.5.7 表述为“由 Migration 写入”，但当前 `create_auth_runtime_state` Migration 仅建表，实际插入 `id=1` 的是 `AuthRuntimeStateSeeder`。本设计**保留该 Seeder 作为 T04 的补充初始化步骤，放在 T03 六步之后**，不把第七步归因于 T03，也不删除现有初始化。

完整批次固定顺序：

```text
1 SysRoleSeeder
2 SysPermissionSeeder
3 SysMenuSeeder
4 SysRolePermissionSeeder
5 SysRoleMenuSeeder
6 SysAdminUserSeeder
7 AuthRuntimeStateSeeder   ← T04 补充步骤
```

### 1.4 D30

> Seeder 只在最外层开一次事务；内部业务方法不得嵌套 `startTrans()`；1213 后确认事务计数归零；第二次尝试可在同一连接重新开启事务。

## 2. 现有 Seeder 盘点

| 顺序 | Seeder | 写入表 | 幂等方式 | 并发风险 |
|---|---|---|---|---|
| 1 | SysRoleSeeder | sys_role | code 查找/插入；ops 缺失插入 | super_admin / ops 1062 |
| 2 | SysPermissionSeeder | sys_permission | code 查找；缺失插入；存在更新 name/module | 并发 code 1062 |
| 3 | SysMenuSeeder | sys_menu | path 查找；缺失插入；存在同步 component/permission_code | 并发 path 1062 |
| 4 | SysRolePermissionSeeder | sys_role_permission | 逐对存在性检查后插入 | 主键 1062 |
| 5 | SysRoleMenuSeeder | sys_role_menu | 逐对存在性检查后插入 | 主键 1062 |
| 6 | SysAdminUserSeeder | sys_user / sys_user_role | admin 查找；存在校验绑定；缺失创建 | admin/绑定 1062 |
| 7 | AuthRuntimeStateSeeder | auth_runtime_state | id=1 查找后插入 | 主键 1062 |

> 第 7 步为 T04 补充初始化（见 §1.3），不属于 T03 §9.5 的六步；不得因此删除该步骤。

现状问题：

- 每个 Seeder 自开事务并提交，无法实现跨 Seeder 原子性；
- `SysAdminUserSeeder` 已存在分支提前 commit 后 return；
- 所有 Seeder 在事务内 `echo`，失败尝试会输出 created；
- 无 1062/1213/1205 分类与重试；
- `seed:run -s` 逐个执行只是维护入口，不能承担完整初始化的批次语义。

**结论**：必须重构为“聚合命令 + 统一协调器 + 业务步骤方法”。

## 3. 架构

### 3.1 分层

```text
CLI
├── php think seed:bootstrap        （完整初始化，7 个 Seeder 一个事务）
└── php think seed:run -s X         （单 Seeder 维护，X 一个事务）

SeederBatchRunner（唯一事务所有者）
├── startTrans
├── 按固定顺序调用每个 Seeder::execute(): string[]
├── commit / rollback / retry
└── 输出缓冲 flush（仅提交成功后）
```

### 3.2 Seeder 改造

每个 Seeder：

- 新增 `execute(): array`（返回本步输出消息；不打印、不开启事务）；
- `run()` 仅委托 `SeederBatchRunner::runSingle($this)`，保留 `seed:run -s` 入口；
- 删除 `Db::startTrans/commit/rollback`；
- 删除业务方法内部的事务调用；
- `SysAdminUserSeeder` 去掉提前 commit，改为返回消息后由最外层提交。

### 3.3 聚合命令

`app/system/Command/SeedBootstrapCommand.php`：

- 固定顺序实例化 7 个 Seeder；
- `SeederBatchRunner::runBatch([$role, $permission, $menu, $rolePermission, $roleMenu, $admin, $runtimeState])`；
- 不调用 ThinkPHP/第三方 SeedCommand；
- 注册到 `config/console.php`。

`seed:run -s` 的单 Seeder 入口仍可用，但文档标注“维护用途，不等于完整初始化”。

## 4. 重试与事务状态

### 4.1 流程：事务阶段与输出阶段分离

```text
【阶段 1：数据库事务（唯一被 catch 覆盖的范围）】
attempt = 1
committed = false
try {
    startTrans
    for each seeder in fixed order: messages[] = seeder.execute()
    commit
    committed = true
} catch Throwable e {
    safeRollbackAndNormalize()
    code = mysqlErrorCode(e)
    if code in (1062,1213) && attempt == 1:
        attempt = 2
        discard messages / candidate secrets
        restart from first seeder（再次进入本阶段）
    else:
        throw e
}

【阶段 2：提交成功后的输出（不在事务异常处理内）】
if committed:
    flush messages / 候选密码提示
    若 flush 或 stdout 写入失败：
        仅报告“初始化已提交，但输出失败；请走密码重置流程”
        禁止回滚、禁止重跑 Seeder
```

- `flush` 不属于上面的 `try/catch`，因此不会被 1062/1213 分类逻辑捕获；
- `committed` 只在 `Db::commit()` 成功后置真；
- 提交阶段抛出的异常仍进入事务异常处理；提交完成后的输出异常不进入；
- 1062/1213 共享唯一一次额度；
- 第二次任何错误都不再重试；
- 1205 与其他错误不重试；
- 原始异常保留在最终抛出的异常链中。

### 4.2 错误码识别（含 ThinkORM 3.0.34 包装路径）

ThinkORM 3.0.34 会把原生 `PDOException` 包装为 `think\db\exception\PDOException`，驱动错误码位于
`$e->getData()['PDO Error Info']['Driver Error Code']`，包装异常自身的 `getCode()` 可能是 10501，且原异常**不一定**进入 `getPrevious()`。

识别优先级：

1. ThinkORM 包装异常：读取 `getData()['PDO Error Info']['Driver Error Code']`（先做数组/键存在性检查）；
2. 异常链中的原生 `PDOException::errorInfo[1]`；
3. 驱动异常 `getCode()` 精确等于 1062/1213/1205 的兜底。

```php
function seederMysqlErrorCode(Throwable $e): ?int
```

- 遍历异常链；每层先尝试 `getData()` 结构，再尝试原生 `errorInfo`；
- 不依据 SQLSTATE 23000 推断 1062，不做文本匹配；
- 无法识别时返回 null（按“其他错误”回滚退出，不重试）。

**验证要求**：1062/1213/1205 必须使用真实 ThinkORM `Db` 操作触发的包装异常验证，不能只构造原生 `PDOException`；测试同时断言识别结果和最终重试行为。

### 4.3 ThinkORM 3.0.34 事务状态恢复

`$transTimes` 为受保护属性；**禁止反射写入**。协调器只通过 ORM 的 `rollback()` 正常流程恢复：

```text
catch:
  try { Db::rollback(); } catch (Throwable) { markUnrecoverable(); }
  pdo = Db::connect()->getPdo()
  if pdo->inTransaction():
      // 1213 后 PDO 可能已结束；若仍在事务中，说明回滚未完成
      try { Db::rollback(); } catch ...
  // 生产：以 ORM 回滚流程为准；测试：只读反射确认 transTimes == 0
  if pdo->inTransaction(): abort（不重试）
```

- 1062/1205：PDO 通常仍处于事务中，ORM rollback 递减计数并回滚；
- 1213：InnoDB 可能已自动结束事务；仍需调用一次 ORM rollback 使计数归零；若 PDO 已不在事务，只递减计数；
- 状态确认干净后才允许 `startTrans()` 第二次；
- 若 rollback 抛错或 PDO 仍 inTransaction → **禁止重试**，按依赖异常退出；
- 连接不可用时按 D30 重建连接；连接复用优先。

## 5. 输出与密码

### 5.1 输出阶段

- **输出阶段完全位于事务 try/catch 之外**；stdout/flush 失败不触发回滚、不重试；
- 每次完整批次尝试维护独立 `messages[]`；失败尝试整体丢弃；
- 只有最终 commit 成功才 flush；
- 提交成功后 stdout 写入失败：**不得回滚、不得重跑**；提示“管理员已创建，初始密码无法再次获取，请走密码重置流程”；
- 明文/哈希不得进入日志、异常上下文、SQL 调试输出。

### 5.2 管理员密码来源（严格按 T03 §6.1–6.3、D19、D25、D27）

当前实现只读 `SEED_ADMIN_PASSWORD`、缺少随机分支与 TTY 检查，属于实施阶段必须补齐的偏差。

**分支 A：`admin` 已存在**

- 检查 `admin ↔ super_admin` 绑定；
- 完整 → 不创建、不生成密码、不输出；
- 缺失 → 报错并回滚整批；
- 本分支任何情况不产生、不输出密码。

**分支 B：`admin` 不存在，配置了 `SEED_ADMIN_PASSWORD`**

- 使用环境变量密码，按现有策略校验；
- 不检查 TTY（因为不需要展示随机密码）；
- 创建用户 + 同事务绑定 `super_admin`；
- **永不输出明文**，只提示“密码由外部配置提供，请从配置来源获取”。

**分支 C：`admin` 不存在，未配置 `SEED_ADMIN_PASSWORD`**

1. **创建管理员前**调用 `stream_isatty(STDOUT)`；禁止 `posix_isatty()`；
2. 非交互终端 → 中止，提示“无法安全展示随机密码，请通过 SEED_ADMIN_PASSWORD 提供初始密码后重试”；不得先创建账号；
3. 交互终端 → 用 CSPRNG 生成 ≥16 位、覆盖大小写/数字/符号的候选密码（拒绝采样或消除取模偏差）；
4. 计算 Argon2id 哈希，创建用户并在同事务绑定角色；
5. 候选密码只存在于本次尝试作用域；回滚立即作废并解除引用；
6. 只有**最终事务提交成功且本次确实创建 admin**，才允许向当前终端 stdout 输出一次该候选密码；
7. 输出失败不回滚、不重跑，提示走密码重置流程。

**重试与竞争（D27）**

- 每次尝试独立维护“是否创建 admin / 候选密码”；
- 第一次尝试创建后遇 1062/1213 回滚 → 候选作废；
- 若两次尝试之间另一 Worker 已提交 admin，第二次走分支 A，不生成、不复用、不输出第一次候选；
- 环境变量密码与随机候选都不得进入日志、异常、SQL 调试输出。

**测试 seam**：TTY 检测通过可注入的 detector（生产默认 `stream_isatty(STDOUT)`）实现确定性测试；不得为测试修改生产判断逻辑。

## 6. 测试设计

### A. 完整批次 1062（中后段冲突）

- 测试批次：Step1 写入唯一权限；Step2 冲突；Step3 标记；
- 双 Worker + Barrier，在 Step2 同时通过 **ThinkORM `Db`** 插入同一 code；
- 一方成功 → 另一方收到 ThinkORM 包装异常；
- 断言：
  - 识别器从 `getData()['PDO Error Info']['Driver Error Code']` 得到 **1062**；
  - 失败方 **Step1 已写入的数据随整批回滚**；
  - Step2 失败后 **Step3 不会执行**（不能断言“Step3 被回滚”）；
  - 第二次从 Step1 重新执行，Step1 幂等、Step2 通过、Step3 最终写入；
  - 最终数据唯一；输出只含最终成功尝试的信息。

### B. 完整批次 1213

- 两连接通过 **ThinkORM `Db`** 反向锁定两行；Barrier 触发死锁；
- 断言：识别器从包装异常得到 **1213**；`pdo->inTransaction()==false`；只读反射 `transTimes==0`；同一连接重新 startTrans；第二次完整批次提交；无第三次。

### C. 共享额度

- 首次 1062，第二次 1213；
- 首次 1213，第二次 1062；
- 两种都断言 `attempts==2`，无第三次；测试探针用文件计数记录尝试次数。

### D. 1205

- 主连接持锁，Worker 设置 `innodb_lock_wait_timeout=1` 后通过 ThinkORM `Db` 执行冲突操作；
- 断言：识别器得到 **1205**；只执行一次；显式回滚整批；`transTimes==0`、PDO 无事务；原始异常保留；不重试。

### G. 真实 ThinkORM 错误码路径

不构造原生 `PDOException`，直接由 ThinkORM 3.0.34 触发并断言：

| 场景 | 触发方式 | 断言 |
|---|---|---|
| 1062 | `Db::name(...)->insert()` 重复唯一键 | 识别 1062 |
| 1213 | 两连接反向 `LOCK IN SHARE MODE`/`FOR UPDATE` 死锁 | 识别 1213 |
| 1205 | `innodb_lock_wait_timeout=1` + 持锁 | 识别 1205 |
| 其他 | 非唯一约束错误 | 返回 null，不重试 |

同时验证：包装异常 `getCode()=10501` 时仍能从 `getData()` 取到驱动码，证明不依赖异常码默认值。

### E. D27 密码隔离

- 测试专用 Seeder（tests/Support，不允许放入 database/seeds）首次尝试注册候选密码后触发 1062；
- 回滚作废候选；
- **在两次尝试之间由另一个并发 Worker 成功创建并提交 `admin`**（模拟真实竞争，而不是假设回滚后记录仍存在）；
- 第二次完整批次发现 `admin` 已存在，不再创建；
- 断言第一次候选密码作废、不复用；输出/日志/异常链均不含该密码或哈希；最终输出与实际提交创建结果严格对应。

### H. 管理员密码分支（T03 §6.1–6.3）

| 用例 | 断言 |
|---|---|
| 配置 `SEED_ADMIN_PASSWORD` | 创建 admin；不检查 TTY、不输出明文；提示从配置获取 |
| 未配置 + 非交互（注入 detector=false） | **创建前中止**；admin 不存在；无密码生成 |
| 未配置 + 交互（detector=true） | 生成 ≥16 位 CSPRNG 密码；创建并绑定；提交后输出一次；密码可登录且 must_change=1 |
| 已存在 admin | 不生成、不输出、不重置 |
| 重试候选作废 | 首次创建候选后 1062；并发 Worker 提交 admin；第二次不生成/不复用/不输出第一次候选 |
| 输出失败 | 提交后 writer 抛错：仅提示重置流程；不回滚、不重跑 |

### F. 正常回归

- 7 个 Seeder 首次初始化、重复幂等；
- `MenuSeederTest` 运营字段保护；
- 超管唯一校验、admin 绑定一致性；
- `AuthRuntimeState` 单行幂等；
- `seed:run -s` 单 Seeder 维护入口。

## 7. 预计修改文件（实施阶段）

| 文件 | 变更 |
|---|---|
| `backend/database/seed_support.php` | 协调器、ThinkORM 错误码（getData/原生链）、事务恢复、输出缓冲、TTY detector seam、CSPRNG |
| `backend/app/system/Command/SeedBootstrapCommand.php` | 新增聚合命令 |
| `backend/config/console.php` | 注册命令 |
| `backend/database/seeds/*.php`（7） | 提取 `execute()`，移除事务与直接输出；`SysAdminUserSeeder` 增加 env/随机分支、TTY 检查、候选密码输出标记 |
| `backend/database/README.md` | 标准初始化改为 `seed:bootstrap`；`-s` 仅维护 |
| `backend/tests/Support/seeder_worker.php`、测试 Seeder | 并发/共享额度/密码隔离探针 |
| `backend/tests/Integration/SeederRetryTest.php` | A–H |

## 8. 风险与回滚

| 风险 | 缓解 |
|---|---|
| 批次更大，锁持有时间更长 | 初始化窗口执行；不并发业务；失败回滚 |
| 1213 后 ORM 计数异常 | ORM rollback + PDO 检查 + 只读反射测试；异常则禁止重试 |
| 输出/密码泄漏 | 尝试级缓冲；日志脱敏；D27 测试 |
| 重试覆盖运营数据 | 幂等逻辑与字段白名单不变；回归测试 |
| 回滚方案 | 单次提交可 revert；无表结构变更 |

## 9. 文档行数说明

文档实际行数以文件总行为准：上一版为 **239 行**（GitHub 显示 240 行含末尾换行），交付报告中的 `175` 是 commit 的增行统计，不是文件行数。本修订版实际 **346 行**；后续报告统一使用文件总行数，不再混用增删统计。
