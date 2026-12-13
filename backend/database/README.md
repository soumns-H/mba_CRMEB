# backend/database · 迁移与种子

批次 1 产物：11 个迁移 + 7 个 Seeder + 只读校验脚本。

> 实施状态：DDL 与 Seeder 已实施并验收（批次 1）；当前 Seeder 仍存在并发重试与 `parent_id` 覆盖问题，见 [project-status.md §5](../docs/project-status.md)。

## 命令

```powershell
cd backend

# 迁移
php think migrate:run
php think migrate:status
php think migrate:rollback -t 0   # 全回滚（默认只退最后一步）

# 种子（必须按依赖顺序逐个执行）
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

> 为什么必须逐个 `-s`：`seed:run` 按文件名顺序执行，`SysAdminUserSeeder` 会早于角色/权限执行而失败；数字前缀会被 Phinx 当作类名来源导致识别失败。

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
- **当前偏差**：`SysMenuSeeder` 仍会覆盖 `parent_id`，与 T03 D21 冲突，待阶段 B 修复。
- `super_admin` 唯一性与启用状态会校验；不匹配直接报错，不自动修复。
- 管理员密码来自 `SEED_ADMIN_PASSWORD`（`.env`，不入库、不打印）；已存在时不动。
- 每个 Seeder 自开事务，失败整体回滚；**1062/1213 重试协调尚未实现**（T03 D24/D26，待阶段 B），当前异常直接失败。

## 证据

`docs/evidence/batch1/`：迁移状态、结构校验、两次种子、回滚测试、审计输出、schema dump。
