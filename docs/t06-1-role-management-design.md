# T06-1 角色管理 · 实施设计（待批准）

| 项 | 值 |
|---|---|
| 基线 | `f1c897e`（批次 4 收尾） |
| 设计依据 | T02 v0.2.4、T03 v0.6、T04 v1.0（冻结，不修改） |
| 范围 | 角色列表/创建/编辑/启停/权限绑定/菜单绑定；权限清单只读查询 |
| 不在范围 | 用户管理、菜单 CRUD、角色继承、ABAC、数据范围、权限码编辑 |

---

## 0. 需要先裁决的事项（阻塞实现）

### D1：T04 审计事件字典不包含任何管理 CRUD 事件

T04 §7.1 的事件表只有认证事件：`login_success`、`refresh_success`、`refresh_replay`、`session_revoked`、`super_access`、`permission_denied`、`audit_read` 等；`meta` 白名单固定 14 键（`reason`、`from_reason`、`permission_code`、`route`、`method`、`target_username`、`session_id`、`anomaly`、`query_*`、`page`、`page_size`、`result_count`），T04 §7.3 明确“非白名单键拒绝写入（A 类视为失败）”。

因此 T06 的角色/用户/菜单 CRUD 若要写审计，必须扩展冻结字典；否则只能不写审计或写应用日志，两者都不满足“关键管理操作使用 AuditWriter、不得旁路”。

**建议的扩展（需你批准后实施，不改 T04 正文，另立 T06 审计补充说明）：**

| 新增 event_type | class | 触发 | meta（仅用新增白名单键） |
|---|---|---|---|
| `role_created` | A | 创建角色 | `role_code`, `changed_fields` |
| `role_updated` | A | 编辑名称/备注 | `role_code`, `changed_fields` |
| `role_status_changed` | A | 启用/禁用 | `role_code`, `from_status`, `to_status` |
| `role_permissions_updated` | A | 全量替换权限绑定 | `role_code`, `permission_count` |
| `role_menus_updated` | A | 全量替换菜单绑定 | `role_code`, `menu_count` |

新增白名单键（扁平、string/int，单条 ≤12 键、≤2KB）：`role_code`、`changed_fields`、`from_status`、`to_status`、`permission_count`、`menu_count`。

`changed_fields` 建议为逗号分隔的字段名白名单值（如 `name,remark`），不写旧值/新值，避免自由文本进入审计。

> 若你不同意扩展字典，则 T06-1 只能交付“无审计”的 CRUD，或改为仅记录应用日志；请明确选择。下文按“批准扩展”设计。

---

## 1. 后端文件清单

| 文件 | 职责 |
|---|---|
| `app/system/Controller/RoleController.php` | 参数绑定、调用 Service、统一响应；无 SQL |
| `app/system/Service/RoleService.php` | 事务唯一开启者；业务规则、绑定校验、审计编排 |
| `app/system/Repository/RoleRepository.php` | `sys_role` CRUD、行锁、分页查询 |
| `app/system/Repository/RoleBindingRepository.php` | `sys_role_permission` / `sys_role_menu` 查询与全量替换 |
| `app/system/Support/RoleRules.php` | code 规范化/正则、字段长度、超管保护判定（纯函数，便于单测） |
| `route/system.php` | 追加 7 条路由（沿用 AccessGuard） |
| `app/auth/Support/RouteAccess.php` | 登记新路由的权限码映射（只读表，不改语义） |
| `app/auth/Service/AuditWriter.php` | 扩展 meta 白名单（仅按 D1 批准后） |
| `tests/Integration/RoleCrudTest.php` / `RoleBindingTest.php` / `RoleSuperProtectionTest.php` | 见 §6 |

不新增表、不新增 Migration。

## 2. API 契约

统一 envelope；错误码沿用现有 `COMMON_*` / `AUTH_*`。

| 方法 | 路径 | 权限 | 说明 |
|---|---|---|---|
| GET | `/api/v1/system/roles` | `sys.role.read` | 列表：`page`、`page_size`(1–100)、`keyword`（code/name）、`status`(0/1) |
| GET | `/api/v1/system/roles/{id}` | `sys.role.read` | 详情，含 `permission_codes`、`menu_ids` |
| POST | `/api/v1/system/roles` | `sys.role.create` | body：`code`、`name`、`remark?` |
| PUT | `/api/v1/system/roles/{id}` | `sys.role.update` | body：`name`、`remark?`（code 不可改） |
| PUT | `/api/v1/system/roles/{id}/status` | `sys.role.update` | body：`status`（0/1） |
| PUT | `/api/v1/system/roles/{id}/permissions` | `sys.role.bind_permission` | body：`permission_codes: string[]`（全量替换） |
| PUT | `/api/v1/system/roles/{id}/menus` | `sys.role.bind_menu` | body：`menu_ids: string[]`（全量替换） |
| GET | `/api/v1/system/permissions` | `sys.permission.read` | 只读权限清单：`code`、`name`、`module`、`is_deprecated` |

列表响应：

```json
{ "list": [ { "id":"1","code":"ops","name":"运维","is_super":false,"status":1,"created_at":"...Z","updated_at":"...Z" } ],
  "total": 1, "page": 1, "page_size": 20 }
```

错误：400/422（参数）、403（权限）、404（角色不存在）、409（code 冲突/超管保护冲突）、503（审计失败回滚）。

## 3. 业务规则

### 3.1 角色字段

- `code`：创建后**不可修改**；正则 `^[a-z][a-z0-9_]{2,31}$`；全库唯一；创建时 trim + 小写规范化（只接受已符合规范的值，不做隐式转换）。
- `name`：1–64 字符，trim 后非空。
- `status`：仅 0/1；禁用后该角色权限**立即**不再生效（每请求实时解析，无缓存）。
- 物理删除：不提供 `DELETE`；角色只启停（与 T03 冻结一致，避免 `sys_user_role` 悬挂）。

### 3.2 超管保护（`is_super=1`，含内置 `super_admin`）

- 不可禁用（`status` 必须保持 1）。
- 不可修改 `code`、`is_super`。
- 不可通过 API 修改其权限绑定与菜单绑定（超管能力不依赖绑定；允许修改会制造“绑定看起来被裁剪”的误导）。
- 创建接口不接受 `is_super` 字段；系统内已存在超管时再次创建超管角色 → 409。

### 3.3 绑定规则

- 权限：按 `code` 全量替换；每个 code 必须存在于 `sys_permission` 且 `is_deprecated=0`；重复 code 去重；空数组表示清空。
- 菜单：按 `id` 全量替换；每个 id 必须存在；父链不强制完整（菜单可见性由 `MenuResolver` 处理），但禁止绑定不存在 id；重复去重。
- 绑定更新后下一次请求生效（无缓存）。

## 4. 事务与审计

所有写操作：

```
BEGIN
  SELECT ... FOR UPDATE（按主键锁角色行）
  业务校验（存在性、超管保护、code 冲突）
  UPDATE/INSERT 业务行
  全量替换绑定：DELETE WHERE role_id=? → 批量 INSERT
  AuditWriter::write(...)   // A 类，同事务
COMMIT
```

- 唯一索引冲突（1062）：回滚后**重查**并返回 409，不自动重试。
- 审计写入失败：整体回滚，返回 503；不留下“业务已改、审计缺失”。
- 详情/列表/只读权限清单不写审计（仅认证类与上述管理事件写入）。
- 角色变更不影响已登录 Session；权限在下一请求实时重算。

## 5. 前端

| 文件 | 内容 |
|---|---|
| `src/shared/api/roles.ts` | `listRoles/getRole/createRole/updateRole/updateStatus/updatePermissions/updateMenus/listPermissions` |
| `src/pages/system/SystemRolesPage.tsx` | 列表（分页/筛选）、创建/编辑抽屉或行内表单、启停、权限与菜单分配 |
| `src/pages/system/SystemPermissionsPage.tsx` | 只读权限清单（模块分组、废弃标记） |
| `src/shared/api/contracts.ts` | `Role`、`PermissionItem` 类型 |
| `src/styles/global.css` | 表格/表单基础样式 |

- 写操作按钮使用 `<Can>`；失败沿用统一通知（`AUTH_FORBIDDEN` 等）。
- 超管角色界面上禁用“启停/绑定”操作并说明原因。
- 不引入 UI 框架；不做乐观更新。

## 6. 测试矩阵

| 类别 | 用例 |
|---|---|
| 创建 | 合法创建；code 重复 409；code 非法 422；空 name 422；创建即审计 |
| 编辑 | 改 name/remark；code 不可改；不存在 404 |
| 启停 | 禁用/启用；超管禁用 409；状态变更审计 |
| 绑定 | 权限全量替换（含清空）；不存在/废弃 code 422；菜单不存在 422；重复去重；绑定后 `PermissionResolver` 立即变化；超管绑定 409 |
| 并发 | 两请求同时创建同 code（1062）；审计失败注入回滚 |
| 列表 | 分页、keyword、status 过滤；排序稳定 |
| 权限清单 | 只读；普通用户 403；不可创建/修改权限码 |
| 前端 | 列表渲染、表单校验、`<Can>` 控制、403 通知、无权限页面 |

所有测试使用 `ms_test` + Redis DB 15，数据 `finally` 清理。

## 7. 交付与顺序

1. 你批准本设计（尤其 D1 审计扩展）；
2. 后端实现 + Integration 测试；
3. 前端页面 + vitest；
4. 独立 Commit 四路推送。

## 8. 风险

| 风险 | 处理 |
|---|---|
| D1 未批准导致审计缺口 | 阻塞，等待裁决 |
| 超管被误禁用/降权 | Service 层强制校验 + 单测 + 409 |
| 绑定全量替换误删 | 事务内替换；测试覆盖清空与部分更新 |
| 角色禁用对在线用户的影响 | 下一请求实时生效；不撤销 Session（T04 语义） |
