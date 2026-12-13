# S2-c Seeder 整批事务与并发重试 — 实施记录

| 项 | 值 |
|---|---|
| 设计基线 | `e89a5fb` |
| 状态 | 实施完成，待独立审查 |
| 范围 | Seeder 协调器、7 个 Seeder、`seed:bootstrap`、测试、DB README |

## 1. 实现

| 文件 | 内容 |
|---|---|
| `database/SeederBatchRunner.php` | `runBatch`/`runSingle`；单顶层事务；1062/1213 共享一次重试；1205/其他不重试；事务恢复；输出缓冲；密码上下文；TTY detector seam |
| `database/seed_support.php` | 引入协调器；CSPRNG 管理员密码生成 |
| `database/seeds/*.php`（7） | 提取 `executeSteps(SeedContext): array`；移除内部事务与 `echo`；`run()` 委托 `runSingle` |
| `app/system/Command/SeedBootstrapCommand.php` | `php think seed:bootstrap`，固定 7 步顺序 |
| `config/console.php` | 注册命令 |
| `database/README.md` | 标准初始化改为 `seed:bootstrap`；`-s` 仅维护 |
| `tests/Support/SeederProbe.php`、`deadlock_worker.php`、`admin_worker.php` | 测试探针、真实死锁 Worker、并发创建管理员 Worker |
| `tests/Integration/SeederRetryTest.php` | 协调器/密码/错误码测试 |

说明：`execute` 与 ThinkPHP/Phinx `AbstractSeed::execute(string $sql, ...)` 签名冲突，实际方法名为 **`executeSteps()`**；设计中的“execute()”按此实现。

## 2. 关键行为

- 7 个 Seeder 一个顶层事务；失败全部回滚；
- 1062/1213 识别自 ThinkORM `getData()['PDO Error Info']['Driver Error Code']`（方法存在性检查），其次原生 `errorInfo[1]`，最后 PDO 精确 code；
- 第一次 1062/1213 → 完整回滚 → 状态归一 → 从第 1 个 Seeder 重跑；第二次任何错误抛出；
- 1205/其他错误只执行一次；
- 输出阶段在事务 `try/catch` 外；Writer 返回 `false`/部分写入 → 抛错但不回滚、不重跑；
- 管理员密码：env 分支不输出；随机分支先 `stream_isatty(STDOUT)` 检查，≥16 位 CSPRNG，提交后输出一次；失败尝试候选丢弃；
- 运行时状态为第 7 步（T04 补充）。

## 3. 测试结果（本机，ms_test）

```
SeederRetryTest: OK (16 tests, 44 assertions)
后端全量:        OK (205 tests, 868 assertions)
HTTP Smoke:      ALL PASS（失败 0）
```

覆盖：

| 测试 | 证据 |
|---|---|
| A 批次 1062 | Step1 写入回滚；Step2 冲突；Step3 首次未执行；第二次从 Step1 重跑；最终唯一 |
| B 1213 | 真实 ThinkORM 双 Worker 死锁，至少一方 `seederMysqlErrorCode=1213`（协调器整批重试 1213 未单独集成） |
| C 共享额度 | 1062→1213 与 1213→1062（构造 ThinkORM 包装异常）均 2 次，无第三次 |
| D 1205 | 构造包装异常只执行一次；真实 ThinkORM 1205 识别 |
| E 密码竞争 | 第二次尝试前由独立 Worker 进程创建 admin+绑定；第一次候选不输出 |
| F 回归 | `MenuSeederTest` 5/31；全量包含其余 Seeder/RBAC 回归 |
| G 真实错误码 | 真实 ThinkORM 1062、1205；双 Worker 真实 1213；原生异常不调用 `getData()` |
| H 密码/输出 | env 不输出；非交互中止；随机 ≥16 位并验证哈希；输出 false/部分写入不回滚；env 提示区分 |

### 命令验证（临时空库 `ms_s2c_boot`）

```
php think migrate:run
SEED_ADMIN_PASSWORD=... php think seed:bootstrap
exit=0
sys_role=2 sys_permission=22 sys_menu=5 sys_role_permission=20
sys_role_menu=5 sys_user=1 sys_user_role=1 auth_runtime_state=1 admin=1
```

临时库已删除；未触碰开发库。

## 4. 已知未闭环

1. **1213 整批重试未做协调器级真实集成**：当前验证真实 1213 识别（双 Worker）与单次重试逻辑（构造包装异常）；真实死锁下让协调器成为受害者并自动重跑第二整批的测试尚未实现。
2. **C 的 1213 使用构造包装异常**，不是真实死锁。
3. E 已使用独立 Worker 创建 admin，但仍由测试探针在第二次尝试第 1 步同步启动，不是与批次完全并行的真实竞争。
4. 全量测试未重跑前端 E2E（本切片无前端变更）。

## 5. 边界

未修改 Migration、表结构、T03/T04、认证/RBAC/业务模块、前端；未启动 S2-d。
