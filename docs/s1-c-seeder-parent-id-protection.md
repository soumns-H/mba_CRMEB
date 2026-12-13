# S1-c Seeder 保护运营配置 parent_id

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `6d8e832` |
| 范围 | 仅 `SysMenuSeeder` 已有记录的 `parent_id` 覆盖行为 |
| 状态 | 实施完成，待验收 |

## 1. 根因

`SysMenuSeeder::ensure()` 在已有记录分支中包含：

```php
if ((int) $row['parent_id'] !== $parentId) {
    $update['parent_id'] = $parentId;
}
```

这与 T03 v0.6 §9.2 / D21 冲突：`parent_id` 属**运营配置**，Seeder 不得覆盖、不得校正。此前测试还把该行为当成预期（`testExistingWrongRootIsCorrectedWithoutTouchingOperations`）。

## 2. 修改

`ensure()` 已存在分支删除 `parent_id` 更新，仅保留：

- `component`（系统定义）同步；
- `permission_code`（系统定义）同步；
- `type` 不一致抛结构冲突；
- 其他运营字段（`name/icon/sort/visible/status/parent_id`）不覆盖。

新记录 INSERT 分支保持不变：根 `parent_id=0`，四个页面挂根目录。事务结构、其他 Seeder、`seed_support.php`、Migration 均未改。

## 3. 行为差异

| 场景 | 修改前 | 修改后 |
|---|---|---|
| 已有 `/system` parent_id 被改为运营目录 | Seeder 改回 0 | 保持运营值 |
| 已有页面 parent_id 被调整 | Seeder 改回默认父级 | 保持运营值 |
| 已有 component/permission_code 与系统定义不符 | 同步 | 同步（不变） |
| 已有 type 与系统定义不符 | 抛错 | 抛错（不变） |
| 首次初始化 | 正常创建 | 正常创建（不变） |

坏数据（自引用/孤儿/环）不再由 Seeder 修复，统一由 S1-a `menu:integrity` 检查与受控修复处理。

## 4. 测试

`MenuSeederTest`：**5 tests / 31 assertions**

- 首次初始化：5 条，根 parent_id=0，四个子页面挂根；
- 重复执行幂等：无重复、ID 不变、层级不变；
- **新增**：已有 `/system` 与 `/system/users` 的 parent_id 改为运营目录后，重复 seed 仍保持运营值；`name/icon/sort/visible/status` 保持运营修改；`component`/`permission_code` 恢复系统值；ID 与数量不变；
- **新增**：type 冲突仍抛错（保护不被放宽）；
- 超管菜单树回归。

全量后端：`OK (171 tests, 739 assertions)`（ms_test，本地执行）。

## 5. 边界

- 未运行 Seeder 修改开发库数据；
- 未执行 `menu:integrity --fix`；
- 未修改其他 Seeder / D24/D26 并发重试；
- 未修改前端、RBAC、MenuResolver、Migration、T03 设计。
