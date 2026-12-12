# T06-2 用户管理 · 实施设计（D2 已批准）

| 项 | 值 |
|---|---|
| 基线 | `ff471f2`（T06-1 关闭） |
| 设计依据 | T02 v0.2.4、T03 v0.6、T04 v1.0、T06 审计补充 |
| 状态 | D2 已批准（2026-12-12），可进入 BE |
| 范围 | 用户列表/创建/编辑/禁用启用/管理员重置密码/角色分配 |
| 不在范围 | 用户物理删除、组织/部门、数据范围、多租户、用户直接绑定权限 |

---

## 0. 已批准决策（D2，2026-12-12）

T04 §7.2 已有 `user_disabled`、`password_reset_by_admin`。经 D2 批准，新增：

| 事件 | 类 | 触发 | meta |
|---|---|---|---|
| `user_created` | A | 创建用户成功 | 无 |
| `user_updated` | A | 昵称实际变化 | `changed_fields`（仅 `nickname`） |
| `user_role_changed` | A | 角色集合实际变化 | `role_count`（允许 0） |
| `user_enabled` | A | 用户由禁用变为启用 | 无 |

`user_disabled` 保留，meta 固定 `{"reason":"admin_disabled"}`。用户事件统一 `target_type=user`、`target_id=用户 ID` 字符串。

**权限边界（P1 修正）**：`POST /system/users` 只创建用户，**不接受 `role_ids`**；角色绑定唯一入口为 `PUT /system/users/{id}/roles`（`sys.user.assign_role`）。仅持有 `sys.user.create` 的管理员不能通过创建接口间接分配角色。

---

## 1. 字段与边界

`sys_user` 现有列：`username`、`password_hash`、`nickname`、`status`、`must_change_password`（不新增列）。

- `username`：创建时必填，`^[a-z0-9._-]{3,64}$`，入库前统一转小写，全库唯一，创建后**不可修改**。
- `nickname`：可空；非空时 1–64 字符，可编辑。
- `status`：0/1；**只允许禁用，不允许物理删除**。
- 密码：创建时设置初始密码，`must_change_password=1`，首次登录强制改密。
- 角色：通过 `sys_user_role` 全量替换；不直接绑定权限。

## 2. API 契约

| 方法 | 路径 | 权限 | 说明 |
|---|---|---|---|
| GET | `/system/users` | `sys.user.read` | 列表：page/page_size(1–100)、keyword(username/nickname)、status |
| GET | `/system/users/{id}` | `sys.user.read` | 详情 + `role_ids` |
| POST | `/system/users` | `sys.user.create` | username、nickname、password；**不接受 role_ids** |
| PUT | `/system/users/{id}` | `sys.user.update` | 仅 nickname |
| PUT | `/system/users/{id}/status` | `sys.user.disable` | status 0/1 |
| PUT | `/system/users/{id}/roles` | `sys.user.assign_role` | `role_ids` 全量替换 |
| POST | `/system/users/{id}/reset-password` | `sys.user.reset_password` | `new_password`，强制改密 + 撤销全部会话 |
| GET | `/system/user-role-options` | `sys.user.assign_role` | 可分配角色列表（id/code/name/is_super/status） |

**权限**：已批准新增 `sys.user.reset_password`（进入 `config/permissions.php`，`perm:sync` 同步）；不与 `sys.user.update` 复用。

错误：400/422 参数、403 权限、404 用户/角色不存在、409 username 冲突或超管保护冲突、503 审计/依赖失败。

## 3. 关键业务规则

### 3.1 创建
- 事务：校验 → INSERT user → 审计 `user_created` → 提交；**不写 `sys_user_role`**，角色由独立接口分配。
- 初始密码 6–12（产品决策，见 `docs/password-policy-change.md`）；`password_hash` 使用现有 hasher；`must_change_password=1`。

### 3.2 编辑
- 只允许 nickname；无实际变化不写审计。

### 3.3 禁用 / 启用（P0）
- 禁用必须遵守 T04 会话处理：
  - `BEGIN → 锁 sys_user → 锁该用户全部 active auth_session（按 id 排序）→ UPDATE status=0 → 会话 end_reason=user_disabled → 审计一条 user_disabled(reason=admin_disabled) → COMMIT`
  - **不为每个 Session 写 session_revoked**（T04 中该事件用于“检测到已禁用”的归因，不是管理员禁用业务事件）。
  - 任一审计/写入失败：整体回滚 + 503，**不建 pending、不触发熔断**（非台账事件）。
- 目标用户是当前唯一有效超管时禁止禁用（409）。
- 启用规则（P0，防止权限提升）：
  - 普通账号（当前**未**绑定启用中的 `is_super=1` 角色）：按 `sys.user.disable` 执行，`锁 sys_user → status=1 → 审计一条 user_enabled → COMMIT`，不恢复历史 Session。
  - 目标用户仍绑定启用中的超管角色：启用会立即恢复其超管能力，因此**只有有效超管操作者**可执行，否则 403；锁顺序 `sys_user → 超管角色记录`，锁后复核用户状态、超管角色状态与 `sys_user_role` 关联；超管角色记录缺失或数据不一致时 **fail-closed**；成功只写一条 `user_enabled`，不恢复历史 Session。
  - 启用/禁用/角色全量替换三条路径统一以超管角色记录作为事务协调锁。

### 3.4 管理员重置密码（P0）
- 事务前计算 Argon2id 哈希；事务：锁用户 → 更新 password_hash、`must_change_password=1`（不更新 `password_changed_at`）→ 全部 active 会话 revoked/end_reason=password_changed → 审计一条 `password_reset_by_admin` → 提交；**不写逐 Session session_revoked**。
- 管理员不能重置自己的密码（走改密流程，422）。
- 重置后前端使用 B4 的强制改密闭环，不绕过。

### 3.5 角色分配
- 全量替换 `sys_user_role`；`role_ids` 全量、去重、必须存在且启用。
- 超管角色保护：仅当前操作者为超管时可授予/移除 `is_super=1` 角色；禁止移除最后一个有效超管的超管角色（409）。
- 集合未变化不写审计。

## 4. 审计

- 全部写操作使用 `AuditWriter::write()`，与业务同事务；失败回滚 + 503。
- 事件：`user_created`、`user_updated`、`user_enabled`、`user_disabled`、`password_reset_by_admin`、`user_role_changed`；禁用/重置不写逐 Session `session_revoked`。
- meta 严格白名单：`changed_fields`（nickname）、`reason=admin_disabled`、`role_count`、`from_reason` 等，均经 `AuditEventValidator` 枚举校验。
- 不记录密码、哈希、Token。

## 5. 前端

| 文件 | 内容 |
|---|---|
| `shared/api/users.ts` | 8 个接口封装，统一 `authorizedClient` |
| `pages/system/SystemUsersPage.tsx` | 列表/搜索/状态筛选/分页；创建（初始密码，不含角色）；编辑昵称；禁用/启用二次确认；重置密码表单；角色分配多选（仅 `assign_role` 可见） |
| `shared/roles` 复用 | 角色选项数据来自 `/system/user-role-options` |
| `<Can>` | create、update、disable、assign_role、reset_password 分别控制入口；创建后角色分配需 assign_role |

交互要求：禁用与重置密码必须二次确认；成功后刷新详情；失败显示后端错误；超管用户禁用入口禁用。

## 6. 测试矩阵

| 类别 | 用例 |
|---|---|
| 列表 | 分页、keyword、status 过滤、排序稳定 |
| 创建 | 合法；username 重复 409；密码策略 422；审计 user_created；**仅 create 权限不能绑定角色（请求不允许 role_ids）** |
| 编辑 | nickname 变化审计；无变化不写；username 不可改 |
| 禁用 | 状态变更 + 全部 active Session 变为 user_disabled；**仅写一条 user_disabled 审计**（不逐个写 session_revoked）；审计失败回滚 |
| 启用 | 只改 status；旧会话不恢复 |
| 重置密码 | must_change_password=1；全部会话终止；旧密码失效；审计 password_reset_by_admin；管理员重置自己 422 |
| 角色分配 | 全量替换/清空；不存在/禁用角色 422；超管角色保护；无变化不审计 |
| 启用 | 普通账号启用成功并写 user_enabled；普通管理员启用绑定超管角色的用户 → 403；超管启用成功；审计失败回滚；不恢复历史 Session |
| 超管并发 | 启用、禁用、角色替换共用超管角色行锁串行化；两个请求同时移除最后超管只允许一个成功；超管角色缺失 fail-closed |
| 并发 | username 唯一索引 1062；审计失败回滚 |
| HTTP | 列表/创建/编辑/禁用/重置/角色分配的 200、401、403、409、422；浏览器 E2E 关键路径 |

## 7. 交付顺序

1. T06-2-BE：Repository/Service/Controller/路由 + Integration/HTTP 测试；
2. T06-2-FE：页面 + Vitest；
3. T06-2-HTTP：真实浏览器联调 + 审计验证。

## 8. 风险

| 风险 | 处理 |
|---|---|
| 禁用时大批量 Session 锁 | 按 id 排序锁，单事务；测试覆盖多会话 |
| 重置密码绕过强制改密 | `must_change_password=1` + 撤销会话；HTTP/E2E 验证 |
| 最后一个超管被禁用/降权 | Service 层 409 + 锁定超管角色行后复核 + 并发测试 |

## 9. D2 裁决修订（2026-12-12，以此为准）

### 9.1 审计事件
新增 `user_created`、`user_updated`（changed_fields 仅 nickname）、`user_role_changed`（role_count）、`user_enabled`；`user_disabled` 保留且 meta 固定 `{"reason":"admin_disabled"}`。全部 A 类，`AuditWriter::write()` 同事务，失败回滚 503，不建 pending、不熔断。target_type=user，target_id 为用户 ID 字符串。

### 9.2 禁用与重置密码的审计语义
- 禁用：同一事务锁用户 → 锁全部 active Session（按 id 排序）→ status=0 → 会话 end_reason=user_disabled → **仅写一条 user_disabled**，不逐个写 session_revoked。
- 重置密码：锁用户 → password_hash 更新 → must_change_password=1 → 不更新 password_changed_at → 全部 active Session revoked/end_reason=password_changed → **仅写一条 password_reset_by_admin**，不逐个写 session_revoked。

### 9.3 from_reason
精确对齐 T04 §3.2 九种 end_reason：logout、password_changed、admin_revoked、user_disabled、replay_detected、concurrency_evicted、idle_timeout、absolute_timeout、logout_all。

### 9.4 超管并发与启用保护
“有效超管用户”= 用户 status=1 且绑定 `is_super=1` 且该角色 status=1。

所有可能改变有效超管成员集合的操作——**禁用用户、启用用户、角色全量替换**——统一：

1. 先锁 `sys_user`（按 T04 顺序）；
2. 需要判定/变更超管成员时，锁定唯一超管角色记录（`SELECT ... FOR UPDATE`）；
3. 锁后复核用户、超管角色状态与 `sys_user_role` 关联，再统计有效超管人数并修改；
4. 超管角色记录缺失或数据不一致时 fail-closed（503/409），不得跳过锁继续；
5. 锁顺序固定 `sys_user → 超管角色 → auth_session`，不允许反向持锁；
6. 补并发测试：两个请求同时移除最后超管、普通管理员启用绑定超管角色的用户等。

### 9.5 角色选项
`GET /system/user-role-options` 返回全部角色（含停用）；页面可展示并移除用户已绑定的停用角色；禁止新增绑定停用角色。

### 9.6 敏感边界
ID 使用 JSON 字符串；响应绝不返回 password_hash；初始密码/重置密码不进入审计 meta、日志或异常；Argon2id 哈希在事务开启前计算；启用用户只置 status=1，不恢复历史 Session。
