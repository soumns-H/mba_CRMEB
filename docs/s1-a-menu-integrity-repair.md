# S1-a 菜单完整性检查与受控修复

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 提交基线 | `931444f` |
| 范围 | 检查工具 + 受控修复 + 开发库 `id=1` 自引用修复 |
| 不改 | 前端、Seeder、RBAC、MenuResolver 规则、Migration |

## 1. 命令

```powershell
cd backend

# 只读检查 + 修复预览（默认不写库）
php think menu:integrity

# JSON 输出
php think menu:integrity --json

# 执行受控修复（仅允许将根节点 id=1 的自引用改回 parent_id=0）
php think menu:integrity --fix
```

## 2. 检查范围

- `/system` 根节点是否存在；
- 自引用；
- 父节点不存在（孤儿）；
- 两节点/多节点循环；
- 父节点类型不是 directory；
- 层级超过 3 层；
- `type` 非法。

输出：检查时间、总数、正常数、异常记录数、异常类型/ID/当前 parent_id/建议值/是否可修复。

## 3. 修复安全

- 默认只读，`--fix` 才写；
- 只处理预览中 `fixable=yes` 的根节点自引用，命令固定目标 `id=1` 且事务内复核 `path=/system`；
- 事务 + `SELECT ... FOR UPDATE`；
- `UPDATE ... WHERE id=? AND parent_id=?` 原值条件，并发变化则影响行数 0 并回滚；
- 只改 `sys_menu.parent_id`，不删记录、不重建表、不动角色绑定、不调用 Seeder；
- 修复后再次检查并调用 `MenuResolver::treeFor(1)` 验证。

## 4. 开发库执行结果

修复前（`docs/evidence/s1-a/menu-before.json`）：

```
root: id=1 parent_id=1 path=/system
total=5 valid=0 abnormal=5
self_reference menu_id=1
```

执行：

```powershell
php think menu:integrity --fix
```

输出：

```
[BEFORE] total=5 valid=0 abnormal=5
  self_reference menu_id=1 parent_id=1 path=/system fixable=yes
  fix: menu_id=1 parent_id 1 -> 0
[AFTER] total=5 valid=5 abnormal=0 anomalies=0
repair: id=1 parent_id 1 -> 0
MenuResolver::treeFor(1) 返回 1 个根节点
```

修复后（`docs/evidence/s1-a/menu-after.json`）：

```
root: id=1 parent_id=0 path=/system
菜单数量：5（不变）
角色菜单绑定：5 条（不变，逐条比较相同）
字段差异：仅 id=1 的 parent_id 1→0（updated_at 随之更新）
MenuResolver: 根节点 系统管理，子节点 用户管理/角色管理/菜单管理/权限清单
```

## 5. 测试

`backend/tests/Integration/MenuIntegrityTest.php`（17 tests / 32 assertions）：

- 自引用、孤儿、二节点循环、多节点循环、超三层检测；
- 正常树不误报；
- 预览不写库；
- 系统根自引用受控修复；
- 已修复不重复；
- 并发变化拒绝；
- 触发器注入失败回滚；
- 其他菜单 parent_id 与角色绑定不变；
- 修复后 Resolver 可执行。

全量：`OK (170 tests, 726 assertions)`（ms_test，本地执行）。

## 5.1 边界加固（S1-a-FIX）

- **根节点缺失**：`root_missing` 计入 `abnormal`（异常问题数），并新增 `abnormal_records`（异常菜单记录数）；根缺失时 `abnormal>0`，`php think menu:integrity` 与 `--fix` 无修复项时均非零退出。测试删除 `/system` 后断言检查异常，并通过子进程验证命令退出码非零。
- **修复目标严格限定**：`repairSelfReference()` 事务内锁定后必须同时满足 `id=1`、`path=/system`、`type=directory`、`parent_id=1`；非 1 号或 path 不符的自引用目录只报告、不自动修复。
- **统计区分**：`valid` 按无异常菜单记录计；`abnormal` 为异常问题数（含 root_missing）；`abnormal_records` 为异常菜单记录数。

## 6. 未做

- 未修改 `SysMenuSeeder`（S1-c 未授权）；
- 未改前端导航（S1-b 未授权）；
- 未修复截图对应环境（若与开发库不同，需在该环境执行同一命令并核对）。
