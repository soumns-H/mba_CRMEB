# T06-2-BE 验收报告（含 BE-5 HTTP）

| 项 | 值 |
|---|---|
| 日期 | 2026-12-13 |
| 基线 | `96db28b` + 本轮 BE-5 修复 |
| 结论 | 后端 BE 阶段通过；前端尚未开始 |

## 1. 交付

| 层 | 内容 |
|---|---|
| Repository | 用户/角色/超管角色行锁、Session 批量锁与撤销、密码更新 |
| Service | 列表、创建（无角色）、编辑、禁用/启用、重置密码、角色全量替换、角色选项 |
| Controller | 8 个接口；Controller 无 SQL、不编排事务 |
| RouteAccess | 逐条权限声明（含 `sys.user.reset_password`） |
| 路由 | 具体子路由（`/users/:id/reset-password`）先于 `POST /users` 注册 |

## 2. 本轮修复

- 角色绑定：事务内按 id 升序锁定候选角色后复核状态；已绑定停用角色可移除，未绑定停用角色拒绝新增。
- 有效超管统计：先对超管角色绑定行做锁定读，再统计启用用户；串行化并发。
- ID 边界：十进制字符串与 `PHP_INT_MAX` 比较，超范围用户 ID 404、角色 ID 422。
- 输入类型：username/password/new_password 必须为字符串；nickname 仅 string/null。
- 密码策略：统一 6–12（产品决策，见 `password-policy-change.md`）。
- Worker 连接：`user_role_worker.php` 改用初始化后的 ThinkPHP 连接，不再硬编码 PDO。

## 3. 测试

### Integration（ms_test）

```
UserManagementTest: OK (16 tests, 67 assertions)
并发：两个有效超管同时移除各自超管角色 → 1 成功、1 409，最终至少 1 个有效超管
并发：角色行锁停用与绑定 → 绑定方 422，不产生绑定记录
全量后端: OK (134 tests, 595 assertions)
```

### HTTP 冒烟（`http_user_smoke.php`，真实 JWT）

```
22 通过 / 0 失败
```

覆盖：

- 无 Token 401、无权限 403、超管列表 200；
- 仅 create 权限：创建成功、请求携带 `role_ids` 被忽略、无法调用角色分配（403）；
- 重复 username 409、短密码 422、非法 username 422；
- ops 编辑昵称 200；
- 超管角色分配 200；
- 禁用：Session 变 `revoked/user_disabled`，仅 1 条 `user_disabled` 审计，无逐 Session `session_revoked`；
- 禁用后登录 401；
- 启用：Session 保持 revoked，不恢复；
- 重置密码（独立 `sys.user.reset_password`）：`must_change_password=1`、Session `password_changed`、仅 1 条 `password_reset_by_admin`；
- reset-only 无法分配角色（403）；
- 普通 ops 无法启用绑定超管角色的账号（403），超管可启用（200）。

## 4. 未验证 / 遗留

| 项 | 说明 |
|---|---|
| 真实浏览器用户管理 E2E | 前端尚未实现（T06-2-FE） |
| 并发场景的持续压测 | 仅双 Worker 确定性用例 |
| 开发库 `perm:sync` | 已执行 total=22，新增权限未废弃（本地记录） |
| 角色选项停用角色的页面交互 | 后端支持，前端未实现 |

## 5. 结论

T06-2-BE 功能与 HTTP 验收通过，可进入 T06-2-FE。
