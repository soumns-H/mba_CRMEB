# 全仓审计整改方案（仅方案，本轮不改代码）

> **历史文档**：审计基线为 `0a6383e`，其中多项 P1/P2 已在 S1–S4 关闭。本文只保留历史分析，**不再作为当前任务清单**；当前状态见 [project-status.md](project-status.md)。

| 项 | 值 |
|---|---|
| 审计基线 | `0a6383e` |
| 范围 | 只分析、只给方案；不修改业务代码、配置、Seeder、API |
| 原则 | 不重开已关闭阶段；不改变 T02/T03/T04 冻结决策；不新增表/Migration |
| 执行顺序 | 阶段 B 统一修复 P1/P2 → 再进入 T06-3-FE |

---

## P1-01 前端导航不支持三级目录

**位置**：`frontend/src/app/routeRegistry.tsx` `buildMenuNav()`；`BasicLayout` 导航渲染。

**根因**：`buildMenuNav` 只对 `node.children` 逐个 `resolveLeaf()`；当 children 中仍是 directory 时 `component` 为空，`resolveLeaf` 返回 null，整组被丢弃。后端 `MenuResolver` 允许 `directory → directory → menu`（≤3 层）。

**方案**：

1. 数据结构改为递归节点：
   ```ts
   type NavItem =
     | { kind: 'leaf'; id: string; title: string; path: string }
     | { kind: 'group'; id: string; title: string; children: NavItem[] }
   ```
2. `buildMenuNav(menus)`：对每个节点判断
   - `node.type === 'menu'`：`resolveLeaf` 成功则返回 leaf；
   - `node.type === 'directory'`：递归解析 children，非空则返回 group；
   - 叶子路径必须在 `routeRegistry` 中存在且 path 完全一致，否则告警跳过。
3. `BasicLayout`：抽取 `NavTree` 递归组件，目录渲染为可展开分组（第二、三层缩进），叶子渲染 `NavLink`；折叠侧栏只显示一级图标/标题。
4. 兼容：无子节点的目录不渲染；未知组件忽略并 `console.warn`。

**测试**：

- Vitest：构造 `menu → directory → menu` 树，断言三级叶子出现在结果中；未知组件被过滤；空目录被过滤。
- Playwright：后端造三级菜单并绑定角色，登录后侧栏可见三层路径；点击进入页面；侧栏折叠仍可用。

**风险**：导航交互变化；只影响展示，不涉及授权。

**阶段**：B。

---

## P1-02 SysMenuSeeder 覆盖 parent_id

**位置**：`backend/database/seeds/SysMenuSeeder.php` `ensure()`。

**根因**：`if ((int) $row['parent_id'] !== $parentId) { $update['parent_id'] = $parentId; }`，与 T03 D21「parent_id 属运营配置，Seeder 不覆盖」冲突。

**方案**：

1. 删除 `parent_id` 更新分支；`parent_id` 仅在首次 INSERT 时写入。
2. 保留 `component`/`permission_code` 的系统定义同步；`name/icon/sort/visible/status` 不覆盖（现状已满足）。
3. 保持幂等：按 `path` 查找 → 存在则只同步系统字段 → 否则插入。

**测试**：

- Seeder 幂等测试：seed → 改 `parent_id`（模拟运营）→ 再次 seed → 断言 `parent_id` 不变、其他系统字段按规则同步。
- 结构冲突：同 path 不同 type 仍报错退出（保持 D21）。

**风险**：历史错误数据不再被 Seeder 自动校正；需在文档中说明由管理员/迁移显式修复。

**阶段**：B。

---

## P1-03 Session 空闲语义与冻结规则不一致

**位置**：`backend/app/auth/Service/SessionService.php` `validate()`。

**根因**：

```php
if ($now - $lastSeen > $idle) { ... }   // 应为 >=
...
$this->sessions->touch($sid, $utc);     // 每个认证请求都更新
```

T02/T04：`last_seen_at` 仅在 Refresh 成功时更新；空闲过期边界为 `now - last_seen_at >= idle_ttl`。

**方案**：

1. 判断改为 `>=`。
2. 删除 `validate()` 中的 `touch()`；仅 `RefreshService` 在刷新成功时更新 `last_seen_at`（现有刷新路径已更新，需复核唯一性）。
3. 超时撤销原因拆分：绝对超时写 `absolute_timeout`，空闲超时写 `idle_timeout`；同步修改 `RefreshService` 中过期撤销的 `'timeout'`。
4. 不改变 JWT 15min、绝对 8h、空闲 30min 的冻结值。

**测试**：

- 最后 Refresh 后第 29:59 → 通过；第 30:00 → 401 且 `end_reason=idle_timeout`。
- 普通 authenticated API 连续调用不改变 `last_seen_at`。
- 绝对超时写 `absolute_timeout`。
- Session 审计 `session_timeout.reason` 与 DB 一致。

**风险**：会改变现有行为；需前端确认 401 分类仍只对 `AUTH_TOKEN_EXPIRED` 触发刷新（`idle_timeout` 应走登出）。

**阶段**：B。

---

## P1-03b Session end_reason 非法值（审计补充发现）

**位置**：`SessionService` 绝对/空闲撤销、`RefreshService` 过期撤销。

**问题**：均写 `'timeout'`，不在 T04 §3.2 九种合法 `end_reason` 内（应为 `idle_timeout` / `absolute_timeout`）。DB 为 VARCHAR，不会报错，但语义与审计统计失真。

**方案**：与 P1-03 一并修复；按触发路径映射；补 `Session` 与审计测试。若历史数据已存在 `timeout`，提供一次性只读统计与人工修正建议，不做自动迁移。

**阶段**：B。

---

## P2-01 登录成功审计失败错误码

**位置**：`backend/app/auth/Service/LoginService.php` catch 块。

**问题**：`catch (\Throwable)` 统一抛 `INVALID_CREDENTIALS/401`；数据库或 A 类审计失败应为 503，且不得签发 Session。

**方案**：

1. `catch (ApiException $e)` 原样抛出（保留 401/429 等业务错误）。
2. `catch (\Throwable $e)` → rollback → 抛 `COMMON_DEPENDENCY_UNAVAILABLE` 503（记录内部异常，不泄露）。
3. 确认事务顺序：用户锁定、Session 创建、`login_success` 审计同事务；异常全部回滚。

**测试**：审计触发器注入失败 → 登录返回 503；`auth_session` 无新增；用户 `last_login_at` 未更新；不写 `login_failure`。

**阶段**：B。

---

## P2-02 Seeder 并发重试（T03 D24/D26）

**位置**：`backend/database/seeds/*.php`（7 个 Seeder 各自 `Db::startTrans`）。

**现状**：仅 `catch → rollback → 抛出`；无 1062/1213 重试、无共享重试额度、无 1205 终止语义。

**方案**：

1. 新增 Seeder 执行协调器（如 `database/seed_support.php` 中的 `runSeeder(callable)`），由各 Seeder 的 `run()` 包裹。
2. 规则：
   - 1062：回滚 → 重新 SELECT/判定 → 完整重启一次；
   - 1213：回滚 → 确认事务状态 → 完整重启一次；
   - 1062 与 1213 共享 1 次重试额度；
   - 1205：回滚后直接失败，不重试；
   - 其他异常：回滚后失败。
3. 保持每个 Seeder 内部事务边界；协调器不改变事务隔离级别。

**测试**：错误注入模拟 1062/1213/1205（可用临时触发器或测试替身）；断言重试次数与最终状态；两次冲突只重试一次。

**阶段**：B（可与菜单前端并行评估，但需在 F 前完成）。

---

## P2-03 分页与 ID 边界统一

**位置**：`RoleService::positiveInt()`、`RoleService::roleId()`、`AuditQueryService::positiveInt()`、`actor_user_id` 解析。

**现状**：正则 + `(int)`，超 `PHP_INT_MAX` 会饱和；`UserService`/`MenuService` 已有十进制比较。

**方案**：

1. 提取公共 `fitsInt(string): bool`（长度 + 字典序比较 `PHP_INT_MAX`），放入既有 support 工具（不新增表/Migration）。
2. `roleId`：超范围按 404（与 User/Menu 一致）。
3. `positiveInt`：超范围 422；`page`、`page_size` 同样处理。
4. `actor_user_id`：超范围 422。

**测试**：`PHP_INT_MAX`、`PHP_INT_MAX+1`、20 位数字、前导零、负数、小数、非数字；分页与审计筛选。

**阶段**：B。

---

## 其他待决事项

| 事项 | 建议阶段 | 说明 |
|---|---|---|
| 管理员 Session 列表 API | E | 先设计 `GET /system/users/{id}/sessions`，声明 `sys.session.read`；当前只有单 Session 撤销 |
| 生产配置/部署/备份 | G | prod profile、Secure Cookie、关闭 debug、最小权限 DB、Redis 密码、密钥轮换、备份恢复演练 |
| CI | G | 至少后端 PHPUnit、前端 Vitest/Lint/Build、E2E（可选） |
| 文档状态同步 | A | 本文件 + `project-status.md`；历史报告不篡改数字 |

## 建议执行顺序

1. P1-01 / P1-02 / P1-03（含 03b）——跨层与认证一致性；
2. P2-01 / P2-03——错误语义与边界，影响面小；
3. P2-02——Seeder 协调器；
4. 回归：后端全量 + 前端 Vitest + 既有 E2E；
5. 进入 T06-3-FE 设计。
