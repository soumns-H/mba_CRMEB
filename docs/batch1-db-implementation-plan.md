# 批次 1 · 数据库实施文件清单与验收标准

| 项 | 值 |
|---|---|
| 批次 | **批次 1（数据库实施）** |
| 授权范围 | 安装 `think-migration`、改 `composer.json/lock`、建 8+3 张表、写 Seeder、执行 Migration 与验证 |
| 不授权 | 认证业务 PHP 代码、前端代码、修改 gitee/develop、变更已冻结的 T03/T04 数据库设计 |
| 依据 | T03 v0.6（8 表 / 66 字段）、T04 v1.0（3 表） |
| 目标库 | `management_system`（MySQL 8.0.12，utf8mb4，无表前缀） |
| 状态 | **待确认清单**；确认后执行 |

---

## 1. 兼容性结论（安装前已实测，不是假设）

在隔离副本中对 `topthink/think-migration` 做过实测，结论：

| 项 | 结果 |
|---|---|
| 包版本 | **v3.1.1**（`^3.1`） |
| 与本项目框架 | ThinkPHP `topthink/framework` ^8.0（实际 8.1.4），安装无冲突 |
| 与本机 PHP | 8.4.17，安装与运行正常；`composer audit` 无告警 |
| 命令 | `migrate:create` / `migrate:run` / `migrate:status` / `migrate:rollback` / `seed:create` / `seed:run` 均可用 |
| 落点目录 | **`backend/database/migrations/`**、`backend/database/seeds/`（工具硬编码，不可配置） |
| 实跑验证 | 建表 → `migrate:run` → `migrate:status` → `migrate:rollback` 全链路通过；生成列 + 唯一索引在 8.0.12 上 6/6 通过 |

> 因此安装版本锁定为 **`topthink/think-migration: ^3.1`**，不取 latest 的其他大版本。

---

## 2. 文件清单

### 2.1 修改（2 个）

| 文件 | 改动 | 职责 |
|---|---|---|
| `backend/composer.json` | `require` 增加 `"topthink/think-migration": "^3.1"` | 声明迁移/种子工具依赖 |
| `backend/composer.lock` | 安装后由 Composer 更新 | 锁定可复现版本 |

### 2.2 新增：迁移（11 个）

路径 `backend/database/migrations/`，文件名由工具生成 `{YYYYMMDDHHMMSS}_{snake_name}.php`，类名 CamelCase。

| 序 | 类名 | 表 | 说明 |
|---|---|---|---|
| 1 | `CreateSysUser` | `sys_user` | 11 字段；PK、UK username、idx status |
| 2 | `CreateSysRole` | `sys_role` | 10 字段（含生成列 `super_uniq` 与 `uk_super`） |
| 3 | `CreateSysPermission` | `sys_permission` | 7 字段；UK code |
| 4 | `CreateSysMenu` | `sys_menu` | 13 字段；UK path |
| 5 | `CreateSysUserRole` | `sys_user_role` | 复合主键 + idx_role |
| 6 | `CreateSysRolePermission` | `sys_role_permission` | 复合主键 + idx_permission |
| 7 | `CreateSysRoleMenu` | `sys_role_menu` | 复合主键 + idx_menu |
| 8 | `CreateAuthSession` | `auth_session` | 16 字段；CHAR(26) ascii_bin 主键、双 token hash UK |
| 9 | `CreateAuthAuditLog` | `auth_audit_log` | 12 字段；UK `operation_id`、4 个索引 |
| 10 | `CreateAuthRuntimeState` | `auth_runtime_state` | 5 字段；单行状态表 |
| 11 | `CreateAuthPendingOp` | `auth_pending_op` | 14 字段；PK operation_id |

**顺序理由**：先基础主表（1–4），再绑定表（5–7），最后认证域（8–11）；表间无外键，顺序主要保证可读性与回滚逆序的确定性。

### 2.3 新增：种子（7 个）

路径 `backend/database/seeds/`。

| 序 | 类名 | 内容 | 幂等键 |
|---|---|---|---|
| 1 | `SysRoleSeeder` | `super_admin`（is_super=1）、`ops`（示例） | `code` |
| 2 | `SysPermissionSeeder` | **21 个权限码**（T03 的 20 个 + T04 的 `sys.audit.read`） | `code` |
| 3 | `SysMenuSeeder` | 5 条基础菜单（1 目录 + 4 菜单） | `path` |
| 4 | `SysRolePermissionSeeder` | `super_admin` ↔ 全部 `sys.*` | 复合主键 |
| 5 | `SysRoleMenuSeeder` | `super_admin` ↔ 全部基础菜单 | 复合主键 |
| 6 | `SysAdminUserSeeder` | `admin` 用户 + `admin↔super_admin` 绑定 | `username` |
| 7 | `AuthRuntimeStateSeeder` | `auth_runtime_state` 种子行 `(1,'healthy')` | 主键 `id=1` |

### 2.4 新增：验证与文档（3 个）

| 文件 | 职责 |
|---|---|
| `backend/database/verify/schema_check.php` | **只读**校验脚本：连 `information_schema` 比对 11 张表的表数、字段名/类型/可空/默认值、索引名与唯一性、生成列表达式；不一致时退出码非 0 |
| `backend/database/README.md` | 命令、执行顺序、回滚风险、重跑方式 |
| `docs/evidence/batch1/` | 证据目录：`schema.sql`（`SHOW CREATE TABLE` 汇总）、`migrate-status.txt`、`verify-run1.txt`、`seed-run1/2.txt`、`rollback-test.txt` |

> `schema_check.php` 是**工具脚本**，不属于"认证业务代码"；如你认为它也不该入库，可改为只在本地运行、把输出存入证据目录。

---

## 3. 迁移设计规则（11 个文件共同遵守）

| 规则 | 内容 |
|---|---|
| 只写 `up()` / `down()` | **不使用 `change()`**（Phinx 存在 `change()` 时会忽略 up/down） |
| `down()` | 明确 `drop()` 对应表；不依赖自动反向 |
| 引擎/字符集 | `InnoDB` / `utf8mb4` + `utf8mb4_unicode_ci`（列级 `ascii_bin` 按设计） |
| 列注释 | 每个字段带 `COMMENT`（与 T03/T04 数据字典一致） |
| 生成列 | `sys_role.super_uniq`：若 Table API 无法表达 `GENERATED ALWAYS AS (...) STORED`，则在 `up()` 内执行**一条完整原生 `CREATE TABLE`**；**禁止**"先建表再 ALTER"的两段式 |
| 外键 | 按设计**不建** |
| 软删 | 不建 `deleted_at` |
| 索引命名 | `uk_*` / `idx_*`，与设计逐字一致 |
| 破坏性 | 迁移中不做数据变换；`down()` 即删表（回滚会丢数据，见 §6.4） |

---

## 4. Seeder 设计规则

| 规则 | 内容 |
|---|---|
| 幂等方式 | `INSERT ... ON DUPLICATE KEY UPDATE` **仅列允许更新的系统字段**；**禁用 `INSERT IGNORE`** |
| 不覆盖运营数据 | 角色 `status`/`name`、菜单展示字段、管理员密码与状态、绑定关系一律不覆盖、不删除 |
| 超管校验 | 事务内查全部 `is_super=1`：>1 报错退出；=0 且无 `super_admin` 允许创建；已存在须 `is_super=1` 且 `status=1`；不自动修复 |
| 管理员密码 | 取 `SEED_ADMIN_PASSWORD`；缺省随机生成，**事务提交成功后**才输出一次；已存在则不动、不重置 |
| 失败语义 | 重复键仅允许预期幂等键；其他唯一冲突/完整性错误一律抛出并整体回滚 |
| 执行顺序 | 角色 → 权限 → 菜单 → 超管权限绑定 → 超管菜单绑定 → 管理员 → 运行时状态 |

---

## 5. 执行步骤

```text
S0 备份现状（空库，仍执行 mysqldump 留档）
S1 composer require topthink/think-migration:^3.1
S2 生成 11 个迁移文件（按 §2.2 顺序）
S3 php think migrate:run
S4 php think migrate:status
S5 生成 7 个 Seeder 并 php think seed:run
S6 运行 schema_check.php，导出 SHOW CREATE TABLE
S7 重复执行：migrate:run（应无变更）、seed:run（应无重复数据）
S8 在**独立临时库**执行 migrate:rollback 全回滚 → 再 migrate:run，验证可逆
S9 汇总证据到 docs/evidence/batch1/，git commit
```

> S8 的 rollback 只在临时库 `ms_batch1_rollback` 上做，**不在 `management_system` 上回滚**，避免误删。

---

## 6. 验收标准

### 6.1 结构（逐项，全部通过才算过）

| # | 检查 | 判定 |
|---|---|---|
| V1 | 表数量 = **11** | `information_schema.tables` 计数 |
| V2 | 每表字段名/顺序/类型/可空/默认值与 T03/T04 一致 | `schema_check.php` 比对，零差异 |
| V3 | 主键 = 设计（8 张业务表自增 id；绑定表复合主键；`auth_session` CHAR(26)；`auth_runtime_state` id=1；`auth_pending_op` operation_id） | 逐表 |
| V4 | 唯一键 = 设计（`uk_username`、`uk_code`、`uk_super`、`uk_path`、`uk_current_token`、`uk_prev_token`、`uk_operation`） | 名字与列一致 |
| V5 | 普通索引 = 设计（含 `idx_created_at`、`idx_user_seen` 等） | 逐表 |
| V6 | `sys_role.super_uniq` 为 `STORED` 生成列，表达式 `if((is_super = 1),1,NULL)` | `SHOW CREATE TABLE` |
| V7 | 字符集：表 `utf8mb4/utf8mb4_unicode_ci`；`auth_session.id`、token hash、`request_id`、`operation_id` 为 `ascii/ascii_bin` | 列级核对 |
| V8 | 无外键 | `information_schema.referential_constraints` = 0 |
| V9 | 所有列有 `COMMENT` | 计数核对 |

### 6.2 迁移行为

| # | 检查 | 判定 |
|---|---|---|
| V10 | `migrate:run` 首次成功，11 个迁移全部 `up` | 退出码 0 + status 全 applied |
| V11 | 再次 `migrate:run` 无变更、不报错 | 退出码 0 |
| V12 | 临时库 `rollback` 全部 `down` 成功，表归零 | 11 表消失，`migrations` 表保留 |
| V13 | 回滚后重新 `migrate:run` 成功 | 结构再次与 V2 一致 |

### 6.3 种子行为

| # | 检查 | 判定 |
|---|---|---|
| V14 | 首次 `seed:run`：角色 2、权限 21、菜单 5、绑定完整、管理员 1、状态行 1 | 计数核对 |
| V15 | 第二次 `seed:run`：**行数不变**，无重复 | 计数与首次一致 |
| V16 | 手工把 `ops` 角色 `status=0`、菜单 `sort` 改值 → 再跑 seed → **不被覆盖** | 值保持不变 |
| V17 | 已存在 `admin` 时再跑 seed：密码、状态、`must_change_password` 不变 | 哈希前后一致 |
| V18 | 绑定缺失（删掉 admin↔super_admin）再跑 seed → **报错退出**，不自动补 | 退出码非 0 + 提示 |
| V19 | 管理员密码只输出一次且不入日志；重复执行不输出 | 日志检查 |

### 6.4 失败与恢复

| # | 检查 | 判定 |
|---|---|---|
| V20 | 人为制造 1062：seed 回滚且不留半量数据 | 计数不变 |
| V21 | 迁移中途失败（临时库注入错误）→ 已执行部分可回滚，`migrations` 记录一致 | status 与实际表一致 |
| V22 | **回滚会删表丢数据**：在临时库写入数据后回滚，确认数据消失（仅用于记录风险） | 明确写入验收记录 |

### 6.5 交付物

| # | 检查 |
|---|---|
| V23 | `docs/evidence/batch1/` 含 `schema.sql`、`migrate-status.txt`、`verify-run1.txt`、`seed-run1.txt`、`seed-run2.txt`、`rollback-test.txt` |
| V24 | 单次 Git commit（迁移 + 种子 + 验证脚本 + 证据 + composer 变更），工作区干净 |
| V25 | `backend/database/README.md` 说明命令、顺序、回滚风险 |

---

## 7. 风险与回退

| 风险 | 处理 |
|---|---|
| 误在正式库回滚 | 回滚只允许在 `ms_batch1_rollback` 临时库执行；正式库仅前向修复 |
| 迁移半失败 | 记录 `migrate:status`，按失败文件单独修复后重跑；不手工改表 |
| Seeder 覆盖运营配置 | 用 V16 用例验证；更新列显式白名单 |
| 生成列无法用 Table API 表达 | 改用单条原生 `CREATE TABLE`，`SHOW CREATE TABLE` 验收 |
| 管理员密码丢失 | 提交后才输出；输出失败提示走重置流程，禁止重跑 seed 找回 |

---

## 8. 明确不在本批次

- 不写任何认证业务代码（Controller/Service/Repository/Middleware）
- 不安装 `firebase/php-jwt`
- 不改前端代码
- 不动 `gitee/develop`
- 不修改 T03/T04 已冻结的表结构；如实施中发现设计不可行，**停下报告**，不擅自改设计

---

## 9. 确认项（需你回复）

1. 是否接受上述 **11 个迁移 + 7 个 Seeder + 1 个只读校验脚本 + 证据目录** 的文件清单？
2. `schema_check.php` 是否允许入库？（若不希望入库，我改为本地运行、只提交输出）
3. 管理员初始密码：走 `SEED_ADMIN_PASSWORD` 环境变量，还是本次由我生成随机密码并在提交后打印一次？
4. 证据文件是否提交到仓库（`docs/evidence/batch1/`）？还是仅本地留存并在交付报告中粘贴关键输出？

确认后我按 §5 执行，并在完成后提交批次 1 的验收报告。
