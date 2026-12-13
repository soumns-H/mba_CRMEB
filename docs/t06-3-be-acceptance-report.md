# T06-3-BE 后端验收报告

| 项 | 值 |
|---|---|
| 基线 | `d277eec` |
| 修复提交 | 见文末 |
| 结论 | P1 父子层级并发窗口已闭合；后端可进入最终验收 |

## 1. P1 竞态根因

原 `MenuService::lockChain()`：

```php
$row = $this->repo->findById($cur);   // 普通一致性读，建立 RR 快照
...
$this->repo->lockByIds($ids);         // 忽略返回行数
```

随后 `loadById()` 仍用普通查询。在 RR 隔离级别下：

1. 创建/移动事务先用普通查询读到父目录 P；
2. 删除事务锁定并删除 P 后提交；
3. 创建/移动事务执行 `FOR UPDATE` 等待结束，但未检查锁定结果为空；
4. 后续普通查询继续使用等待前建立的旧快照，仍认为 P 存在；
5. 插入子节点，形成 `parent_id` 指向已删除父节点的孤儿记录。

## 2. 修复策略与锁顺序

### 2.1 父链/子树全部改为锁定读

| 方法 | 行为 |
|---|---|
| `lockChain($id)` | 从目标父节点开始，逐级 `SELECT ... FOR UPDATE`（`lockById`）直到根；返回 `id => 最新行`；缺行/环/超过 50 层立即 422 |
| `lockSubtreeHeight($id)` | `SELECT id FROM sys_menu WHERE parent_id=? FOR UPDATE` 锁定直接子节点并递归；返回子树高度 |
| `delete` | 锁目标菜单行 → `lockChildren()` → `lockRoleBindings()`（均为锁定读） |
| `update` | 先锁节点行，再 `lockChain(新父)`，再 `lockSubtreeHeight(节点)` |

关键点：**校验数据全部来自锁定读**，不再使用 `loadById()` 的普通查询；锁定结果缺行即拒绝，不存在“旧快照仍认为父节点存在”的路径。

### 2.2 锁顺序

```
创建：父链（自下而上）→ 插入 → 审计 → 提交
更新：节点 → 新父链 → 子树 → 审计 → 提交
删除：节点 → 子节点 → 角色绑定 → 删除 → 审计 → 提交
角色绑定：角色 → 菜单行（id 升序）→ 替换绑定 → 提交
```

- 创建/移动必须持有父目录行锁，删除必须先锁父目录行 → 两条路径在父节点行上串行化；
- 删除持有目标行锁后，子节点创建无法插入（创建需父行锁）；
- 角色绑定与删除通过菜单行锁串行化（沿用 T06-3 既有实现）；
- 锁持有到事务提交；未降低隔离级别，未关闭事务。

### 2.3 深度与环

- 创建：`新增深度 = count(lockChain(父)) + 1`，>3 → 422；
- 移动：`新深度 = count(lockChain(新父)) + lockSubtreeHeight(节点)`，>3 → 422；
- 新父链中出现节点自身 → 自引用/成环 → 422；
- 父链缺行 → 422。

### 2.4 ID 边界

- `parent_id`：字符串先与 `PHP_INT_MAX` 做长度/字典序比较，再转 int；超范围 422；前导零、负数、小数、数组、非数字均 422。
- `RoleService::updateMenus()` 的 `menu_ids` 同样先比较再转换，超范围 422。

## 3. 真实并发测试证据

Worker：`tests/Support/menu_hierarchy_worker.php`（独立进程 + ready/go Barrier），测试 A/B/C 使用主测试连接持锁、Worker 等待，再提交/删除，确保命中“等待后拿锁”的窗口。

| 测试 | 场景 | 结果 |
|---|---|---|
| A | 主连接锁 P；Worker 创建 P 的子节点并阻塞；主连接删除 P 并提交 | Worker 返回 **422**，子节点记录数 **0** |
| A 反向 | 先创建子节点，再删除父目录 | **409** |
| B | 主连接锁 P；Worker 将 M 移动到 P 并阻塞；删除 P 提交 | Worker **422**，M 的 `parent_id` 保持 **0** |
| B 反向 | 移动成功后删除目标父目录 | **409** |
| C | 构造 R1→R2 与 X→Y；Worker 将 X 移到 R2（新深度 4） | **422**，X 仍为根 |
| C 补充 | 既有 10 tests 覆盖创建/移动/删除的层级与环规则 | 全部通过 |

ID 边界测试：`PHP_INT_MAX+1`、20 位超大数、前导零、负数、小数、非数字、数组 → 创建与角色绑定均 **422**。

## 4. 回归结果

```
MenuManagementTest: OK (14 tests, 55 assertions)
后端全量:           OK (152 tests, 681 assertions)
HTTP Smoke:         17 通过 / 0 失败
```

回归范围包含 `RoleManagementTest`、`RouteAccessTest`、`AuditEventValidatorTest`、`MenuSeederTest`、`MenuResolver` 相关测试。

## 5. 审计

`menu_created`、`menu_updated`、`menu_status_changed`、`menu_deleted` 均为 A 类同事务事件；无变化不写；失败回滚 503。Smoke 实际写入 6 条菜单审计。

## 6. 未完成/说明

| 项 | 说明 |
|---|---|
| 并发移动互锁死锁 | 两个事务相向移动目录可能触发 InnoDB 死锁（一方 503），不产生脏数据；如需完全避免需全局排序锁，当前按业务规模未实现 |
| T06-3-FE | 未开始 |
| README 更新 | 未处理 |
| 菜单拖拽排序 | 未实现 |
