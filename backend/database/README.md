# backend/database · 迁移与种子

批次 1 产物：11 个迁移 + 7 个 Seeder + 只读校验脚本。

> 实施状态：DDL 与 Seeder 已实施并验收；Seeder 整批事务、1062/1213 重试与 `parent_id` 保留均已完成（S1-c / S2-c）。当前状态以 [project-status.md](../../docs/project-status.md) 为准。

## 命令

```powershell
cd backend

# 迁移
php think migrate:run
php think migrate:status
php think migrate:rollback -t 0   # 全回滚（默认只退最后一步）

# 完整初始化（7 个 Seeder 共用一个顶层事务）
php think seed:bootstrap

# 单 Seeder 维护（同样经过统一事务协调器；不等于完整初始化）
php think seed:run -s SysRoleSeeder
php think seed:run -s SysPermissionSeeder
php think seed:run -s SysMenuSeeder
php think seed:run -s SysRolePermissionSeeder
php think seed:run -s SysRoleMenuSeeder
php think seed:run -s SysAdminUserSeeder
php think seed:run -s AuthRuntimeStateSeeder

# 结构校验（只读）
php database/verify/schema_check.php
```

> **标准初始化只使用 `seed:bootstrap`**：7 个 Seeder 在同一个顶层事务中执行，任一失败整批回滚；1062/1213 整批重试一次，1205 与其他错误不重试。
> `seed:run -s` 仅用于单 Seeder 维护，不能把逐条执行七条命令当作完整原子初始化。

## 目录

```text
database/
├── migrations/        11 个迁移（up/down，原生 DDL）
├── seeds/             7 个 Seeder
├── seed_support.php   Seeder 公共函数（不在 seeds 目录，避免被当作 Seeder）
└── verify/
    └── schema_check.php
```

## 迁移约定

- 只写 `up()` / `down()`，不用 `change()`。
- 原生 `CREATE TABLE`，逐字复现冻结设计（生成列、`ascii_bin`、命名索引）。
- `down()` 即 `DROP TABLE`；回滚丢数据，生产不用作发布回退工具。
- 全回滚必须显式 `-t 0`。

## Seeder 约定（实际实现）

- 幂等：按唯一键/路径 **SELECT → 判断 → INSERT / UPDATE / 跳过**；**已弃用 `ON DUPLICATE KEY UPDATE`**，也禁用 `INSERT IGNORE`。
- 系统定义字段（如 `component`、`permission_code`）按规则同步；运营配置（`name/icon/sort/visible/status`、管理员密码/状态）不覆盖。
- `SysMenuSeeder` 只校正系统字段，**保留运营维护的 `parent_id`**（T03 D21，S1-c 已关闭）。
- `super_admin` 唯一性与启用状态会校验；不匹配直接报错，不自动修复。
- 管理员密码来自 `SEED_ADMIN_PASSWORD`（`.env`，不入库、不打印）；已存在时不动。
- `seed:bootstrap` 由 `SeederBatchRunner` 管理：7 个 Seeder 共用一个顶层事务，整批成功才提交；1062/1213 整批重试一次，1205 与其他错误不重试；输出在提交后写，失败不回滚已提交数据（S2-c 已关闭）。

## 证据

`docs/evidence/batch1/`：迁移状态、结构校验、两次种子、回滚测试、审计输出、schema dump。
