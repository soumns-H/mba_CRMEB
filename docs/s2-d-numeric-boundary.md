# S2-d 数字参数边界整改

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `fa012a4` |
| 范围 | RoleService / AuditQueryService 的 ID、分页、actor 参数 |
| 状态 | 实施完成，待验收 |

## 1. 问题

`RoleService::roleId()`、`RoleService::positiveInt()`、`AuditQueryService::positiveInt()`、`actor_user_id` 仅做正则后直接 `(int)`；超过 `PHP_INT_MAX` 的十进制字符串会饱和为边界整数，可能映射到错误 ID 或分页。

## 2. 修改

新增 `app/support/IntInput.php`：

- `fits(string): bool`：先比较十进制长度，再按字典序与 `PHP_INT_MAX` 比较；拒绝前导零；不写数据库、无新增表。

| 位置 | 规则 |
|---|---|
| `RoleService::roleId()` | 格式 + `fits`；超范围/前导零/负数/小数 → 404 |
| `RoleService::positiveInt()` | 严格 `^[1-9][0-9]*$` + `fits`；超范围/0/前导零 → 422 |
| `AuditQueryService::positiveInt()` | 同上；超范围 → 422 |
| `AuditQueryService::actor_user_id` | `^[1-9][0-9]*$` + `fits`；超范围 → 422 |

## 3. 测试

`NumericBoundaryTest`：**4 tests / 36 assertions**

- `PHP_INT_MAX` 可表示；`PHP_INT_MAX+1`、20 位、前导零、负数、小数不可表示；
- Role 分页与角色 ID：超范围 422/404；
- Audit 分页与 actor：超范围/前导零/0 → 422。

全量后端：`OK (212 tests, 918 assertions)`（ms_test，本地执行）。

## 4. 边界

- 未修改 Migration、表结构、T03/T04；
- 未修改认证、RBAC、用户、角色业务语义；
- 未启动阶段 3。
