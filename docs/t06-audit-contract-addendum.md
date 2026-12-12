# T06 审计契约补充（已批准）

| 项 | 值 |
|---|---|
| 状态 | 已批准（2026-12-12），T04 v1.0 正文不修改 |
| 范围 | T06-1 角色管理、T06-2 用户管理 |
| 依据 | T04 §7.1–§7.3；角色事件中已有 `role_status_changed`、`role_permission_changed`、`role_menu_changed` |

## 1. T06-1 角色事件（新增两个）

| event_type | 分类 | 触发 | meta |
|---|---|---|---|
| `role_created` | A | 创建角色成功 | 无 |
| `role_updated` | A | 名称/备注实际发生变化 | `changed_fields` |

沿用 T04 已有事件，不重复定义：
`role_status_changed`、`role_permission_changed`、`role_menu_changed`。

所有角色事件统一：
- `target_type = role`
- `target_id = 角色数据库 ID`（字符串）
- `result = success`

## 2. 新增 meta 白名单键（T06-1 / T06-2 共六个）

| 键 | 类型 | 约束 |
|---|---|---|
| `changed_fields` | string | **按事件分别约束**：`role_updated` → name/remark；`user_updated` → nickname；逗号分隔、无重复 |
| `from_status` | int | 0 / 1 |
| `to_status` | int | 0 / 1 |
| `permission_count` | int | 非负整数 |
| `menu_count` | int | 非负整数 |
| `role_count` | int | 非负整数（T06-2），允许 0 |

原有 14 键继续保留。不新增 `role_code`。

## 3. 事件与字段严格配对

| 事件 | 允许的 meta 键 |
|---|---|
| `role_created` | 无 |
| `role_updated` | `changed_fields` |
| `role_status_changed` | `from_status`、`to_status` |
| `role_permission_changed` | `permission_count` |
| `role_menu_changed` | `menu_count` |
| `user_created` | 无 |
| `user_updated` | `changed_fields` |
| `user_role_changed` | `role_count` |
| `user_enabled` | 无 |
| `user_disabled` | `reason`（固定 `admin_disabled`） |

其它事件不得使用上述新键；非法事件名、非白名单键、类型不符、自由文本 `changed_fields` 一律拒绝。

## 4. 限制与失败策略

- meta 扁平 JSON 对象，单条 ≤12 键，序列化后 UTF-8 ≤2048 字节。
- 角色事件属普通 A 类：审计写入失败 → 业务事务回滚 → 503。
- **不建立 `auth_pending_op`，不触发持久熔断**（不属于 T04 §7.5 的持久台账事件）。
- 无实际变化的请求不写“成功变更”审计。

## 5. 与 T04 事件字典的最终对齐

- 规范事件集以 T04 §7.2 为准：`login_success`、`login_failure`(B)、`login_locked`(B)、`refresh_success`、`refresh_replay`、`session_revoked`、`session_timeout`、`session_evicted`、`user_disabled`、`password_changed`、`password_reset_by_admin`、`role_status_changed`、`role_permission_changed`、`role_menu_changed`、`super_access`(B)、`permission_denied`(B)、`audit_read`(B)。
- T06 新增：`role_created`、`role_updated`、`user_created`、`user_updated`、`user_role_changed`、`user_enabled`；`user_disabled` 沿用 T04，meta 固定 `admin_disabled`。
- 旧实现中的 `password_change` / `password_reset` / `refresh_grace` / `logout` 已迁移为规范名称（logout 使用 `session_revoked` + `meta.reason=logout`）。
- B 类事件：`login_failure`、`login_locked`、`super_access`、`permission_denied`、`audit_read`；非法 meta 降级为 `{"reason":"meta_rejected"}`。
- 校验入口：`app/auth/Support/AuditEventValidator.php`（经 `AuditWriter` 统一调用，含恢复命令）。

## 6. D2 裁决（T06-2，2026-12-12）

新增事件（全部 A 类）：`user_created`（无 meta）、`user_updated`（changed_fields，仅 nickname）、`user_role_changed`（role_count，允许 0）、`user_enabled`（无 meta）。`user_disabled` 保留，meta 固定 `{"reason":"admin_disabled"}`。

`changed_fields` 按事件分别校验：role_updated → name/remark；user_updated → nickname。

`from_reason` 精确对齐 T04 §3.2 九种 end_reason：logout、password_changed、admin_revoked、user_disabled、replay_detected、concurrency_evicted、idle_timeout、absolute_timeout、logout_all。

禁用/重置密码只写业务事件（user_disabled / password_reset_by_admin），不为每个 Session 写 session_revoked。

新增权限码 `sys.user.reset_password`（唯一声明源 config/permissions.php）。

## T06-3 菜单管理事件（2026-12-13 批准）

| 事件 | 类型 | meta |
|---|---|---|
| `menu_created` | A 类 | 无 |
| `menu_updated` | A 类 | `changed_fields`，仅允许 name/icon/sort/visible/permission_code/parent_id |
| `menu_status_changed` | A 类 | `from_status`、`to_status` |
| `menu_deleted` | A 类 | 无 |

统一 `target_type=menu`、`target_id=菜单 ID`；全部通过 `AuditWriter::write()` 与业务同事务，失败回滚并返回 503；不建 pending、不触发持久熔断。无实际变化（重复启停、无字段变化）不写审计。

实现：`AuditEventValidator` 的 ALLOWED/OPTIONAL/CHANGED_FIELDS_ENUM；测试：`AuditEventValidatorTest::testMenuEventsAccepted`、`MenuManagementTest`。