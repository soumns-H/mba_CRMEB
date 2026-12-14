# T06-3 菜单管理 · 设计与实施准备

> **历史设计基线**：T06-3-BE 与菜单管理前端（S3-a）均已完成并关闭；本文保留原始设计，不再表示当前实施状态。当前状态见 [project-status.md](project-status.md)。

| 项 | 值 |
|---|---|
| 基线 | `0304f98`（T06-2 关闭） |
| 实施基线 | `0a6383e`（T06-3-BE 关闭） |
| 依据 | T02 §2.2/§3.5/§7；T03 §3.4/§9.2/D21/D23；T04 §7.2/§10.3 |
| 状态 | **历史设计基线**；T06-3-BE、菜单管理前端均已关闭 |
| 范围 | 菜单树查询、详情、创建、编辑、启停、删除、组件/权限选项 |
| 不在范围 | 菜单拖拽排序、插件菜单、插件热启停、部门/多租户、审计日志页面 |

---

## 1. 现状调查（实际代码核对）

### 1.1 `sys_menu`（`backend/database/migrations/20261210200400_create_sys_menu.php`）

13 字段：`id`、`parent_id`、`type`、`name`、`path`、`component`、`icon`、`sort`、`permission_code`、`status`、`visible`、`created_at`、`updated_at`。

约束：

- `UNIQUE KEY uk_path (path)`；`KEY idx_parent`；`KEY idx_status`。
- 无外键；`parent_id=0` 为根；无 `target`/`external link` 字段。
- `type` 为 VARCHAR(16)，语义仅允许 `directory` / `menu`（T02 §7.1）。

### 1.2 `MenuResolver`（`backend/app/auth/Service/MenuResolver.php`）

- 仅从**启用角色**的 `sys_role_menu` 取菜单，去重；
- 过滤 `status=1 && visible=1`；
- 有 `permission_code` 时必须命中用户权限；
- 递归补父链；父缺失/环 → 丢弃并 `Log::warning`；
- 深度 > 3 丢弃；
- 输出 `id/parent_id`（字符串）、`type/name/path/component/icon`、`sort`、`visible=true`、`children[]`。
- **未对 directory 的 permission_code 做特殊处理**（T02 规定目录不绑权限，属现有缺口）。

### 1.3 角色菜单绑定（`RoleService::updateMenus` / `RoleController::menuOptions`）

- 角色绑定是全量替换 `sys_role_menu`；
- `GET /system/role-menu-options` 返回完整 `sys_menu`（含停用），权限 `sys.role.bind_menu`；
- 只校验菜单 ID 存在，不校验菜单是否启用（允许保留停用绑定）；
- 绑定操作写 `role_menu_changed` 审计。

### 1.4 路由与权限（`RouteAccess` / `config/permissions.php`）

- `RouteAccess` **尚无任何 `/system/menus*` 规则**；未声明即 403。
- 权限声明已存在：`sys.menu.read/create/update/delete`（共 22 个权限码）。
- 前端路由注册表将 `system/menus` 静态映射到 `/system/menus`，准入权限 `sys.menu.read`。

### 1.5 前端

- `SystemMenusPage.tsx` 仍是 `PlaceholderPage`；
- `BasicLayout` 依据 `/auth/me` 菜单树渲染导航，路径必须命中 `routeRegistry`；
- 现有 `roleUtils.buildMenuTree` 可复用（排序、父缺失提升根）；
- 已有 `authorizedClient`、`<Can>`、全局 403 通知、统一样式。

### 1.6 冻结规则摘要

| 规则 | 出处 | 含义 |
|---|---|---|
| 菜单不是授权依据 | T02 §2.2/§7.2 | API 权限独立校验；菜单仅决定“看得见” |
| `type` 仅 directory/menu | T02 §7.1 | 无 button 菜单 |
| 目录不授予 API 权限 | T02 §7.1 C6 | 目录不应有 `permission_code` |
| 父级必须存在、最多 3 层 | T02 §7 C6；T03 | 父停用则子不展示 |
| `path` 是系统身份 | T03 D21 | Seeder 不更新 path；变更需迁移 |
| `type` 系统定义 | T03 D21 | 不一致视为结构冲突，不静默转换 |
| `name/icon/sort/visible/status/parent_id` | T03 D21 | 运营配置，可由管理员调整 |
| `component/permission_code` | T03 D21 | 系统定义，Seeder 可同步 |

## 2. 已有能力与缺失能力

| 能力 | 现状 |
|---|---|
| 菜单树解析/下发 | ✅ `MenuResolver` |
| 角色绑定菜单 | ✅ 全量替换 + 完整选项接口 |
| 菜单权限码声明 | ✅ 22 个权限码中 4 个菜单权限 |
| 菜单管理 API | ❌ 无 |
| 菜单管理页面 | ❌ 占位页 |
| 菜单 CRUD 审计事件 | ❌ T04 字典与 T06 补充均未定义 |
| 删除保护规则 | ❌ 冻结设计未定义 |
| 后端组件白名单 | ❌ 前端静态注册表存在，后端无对应约束 |
| 目录 permission_code 强制为空 | ❌ 数据库/服务层未强制 |

## 3. 菜单业务规则（建议）

### 3.1 类型与字段

| 字段 | 规则 |
|---|---|
| `type` | 仅 `directory` / `menu`；创建后不可修改 |
| `name` | 1–64 字符，必填 |
| `path` | `^/[a-z0-9_-]+(/[a-z0-9_-]+)*$`，≤128；全局唯一；**创建后不可修改** |
| `component` | `menu` 必填且必须在后端组件白名单内；`directory` 必须为空 |
| `icon` | 0–64 字符，可空 |
| `sort` | 整数，建议 0–9999；同级按 `sort ASC, id ASC` |
| `permission_code` | `menu` 可选；`directory` 必须为 NULL；非空时必须存在且未废弃 |
| `visible` | 0/1；0 仅影响导航展示，不影响 API |
| `status` | 0/1；0 表示不参与下发（`MenuResolver` 已过滤） |
| `parent_id` | 0 或已存在的 **directory**；深度 ≤3；禁止自引用/环 |

### 3.2 层级

- 根仅允许 `directory`（业务页面必须挂在目录下，避免根级菜单混杂）。
- 只有 `directory` 可以拥有子节点；`menu` 不得有子节点。
- 新建/移动时：父目录深度必须 ≤2（新节点 ≤3）。
- 父节点必须存在；更新时禁止选择自身或自身后代。

### 3.3 删除

冻结设计未定义删除语义，本设计建议：

1. 有子节点 → **409**，提示先移动/删除子节点；
2. 被 `sys_role_menu` 引用 → **409**，提示先解除角色绑定；
3. 无子节点、无绑定 → 允许硬删除；
4. 不提供级联删除，不自动清理角色绑定；
5. 删除写 `menu_deleted` 审计（目标 ID 保留在审计中）。

### 3.4 启停/隐藏与角色绑定

- 停用：立即从所有用户导航消失（下一请求生效）；
- 隐藏：仍参与下发但前端不展示（`visible=0` 时 `MenuResolver` 直接过滤，当前实现等价于不展示）；
- 修改名称/图标/排序：已绑定角色下次请求即可见；
- 删除被绑定菜单 → 409（见 3.3）。

### 3.5 超级管理员

- 超管仍通过 `sys_role_menu` 显式绑定菜单（T03 已规定），**不做“超管自动全菜单”**；
- 菜单管理操作对超管仍逐条校验 `sys.menu.*`，但超管按既有规则 bypass 权限码判定；
- 超管不会自动获得新创建菜单，需通过角色绑定接口授予。

### 3.6 与 API 授权的关系

`permission_code` 只用于菜单可见性；**不得**作为任何 API 的授权依据，也不得因菜单 `status=0` 推断接口禁用（T02 §3.5 反模式）。

## 4. 数据结构映射

直接使用现有 `sys_menu`，不新增字段/表。

| API 字段 | 列 | 类型 |
|---|---|---|
| id | id | string |
| parent_id | parent_id | string |
| type | type | string |
| name | name | string |
| path | path | string |
| component | component | string |
| icon | icon | string |
| sort | sort | int |
| permission_code | permission_code | string/null |
| status | status | int |
| visible | visible | bool |
| children | 计算 | array |

## 5. 后端 API 设计

所有接口走 `AccessGuard`，逐条登记 `RouteAccess`；Controller → Service → Repository；Service 唯一开启事务。

| 方法 | 路径 | 权限 | 说明 |
|---|---|---|---|
| GET | `/api/v1/system/menus` | `sys.menu.read` | 完整管理树（含停用/隐藏），`parent_id/sort` 排序 |
| GET | `/api/v1/system/menus/{id}` | `sys.menu.read` | 详情（含 `children_count`、`role_count`） |
| GET | `/api/v1/system/menu-options` | `sys.menu.read` | 表单选项：`components[]`、`permission_codes[]`（未废弃） |
| POST | `/api/v1/system/menus` | `sys.menu.create` | 创建 |
| PUT | `/api/v1/system/menus/{id}` | `sys.menu.update` | 编辑 |
| PUT | `/api/v1/system/menus/{id}/status` | `sys.menu.update` | 启用/停用 |
| DELETE | `/api/v1/system/menus/{id}` | `sys.menu.delete` | 删除（受 3.3 约束） |

### 请求/校验

**创建** `POST /system/menus`

```json
{
  "type": "menu",
  "name": "订单管理",
  "path": "/business/orders",
  "component": "business/orders",
  "icon": "orders",
  "sort": 10,
  "parent_id": "5",
  "permission_code": "biz.order.read",
  "visible": true,
  "status": 1
}
```

- `type=directory` 时 `component` 必须空、`permission_code` 必须 null、`parent_id` 指向目录；
- `type=menu` 时 `component` 必填且在白名单；
- `path` 重复 → 409（唯一索引兜底，1062 后重查）；
- 父不存在/非目录/深度超限 → 422；
- `permission_code` 不存在或已废弃 → 422。

**编辑** `PUT /system/menus/{id}`：允许 `name/icon/sort/visible/permission_code/parent_id`；**拒绝修改 `type`、`path`、`component`**（系统定义；如需变更走迁移/研发流程）。若产品要求 component 可改，需单独裁决。

**启停** `PUT /status`：`{status:0|1}`；无变化不写审计。

**删除** `DELETE`：成功 200 `data:null`；子节点/角色绑定返回 409 并附 `children_count`、`role_count`。

### 事务与并发

```
BEGIN
  锁目标菜单行（编辑/删除）或锁父目录行（创建/移动）
  校验父链、深度、环、类型、路径唯一
  INSERT/UPDATE/DELETE
  AuditWriter::write（同事务）
COMMIT
```

- 1062 → 回滚 → 重查 → 409；
- 审计失败 → 回滚 → 503；不建 pending、不熔断；
- 删除/移动需锁父链节点，防止并发形成环或超深。

## 6. 权限矩阵

页面入口 `sys.menu.read`；按钮：

| 能力 | 只读 | 可创建 | 可编辑 | 可删除 | 完整 |
|---|---|---|---|---|---|
| 查看树/详情 | ✅ | ✅ | ✅ | ✅ | ✅ |
| 新建 | — | ✅ | — | — | ✅ |
| 编辑/启停 | — | — | ✅ | — | ✅ |
| 删除 | — | — | — | ✅ | ✅ |

超管按既有 bypass 规则；前端隐藏不作为授权依据。

## 7. 审计设计（需裁决）

T04/T06 补充没有菜单 CRUD 事件。建议扩展（A 类，同事务，失败回滚 503，不建 pending/不熔断）：

| 事件 | meta |
|---|---|
| `menu_created` | 无 |
| `menu_updated` | `changed_fields`（枚举：name,icon,sort,visible,permission_code,parent_id） |
| `menu_status_changed` | `from_status`, `to_status` |
| `menu_deleted` | 无 |

统一 `target_type=menu`、`target_id=菜单 ID`。不新增 meta 键（复用 `changed_fields`/`from_status`/`to_status`，但 `changed_fields` 需按事件扩展枚举）。

## 8. UI/UX 设计

视觉：沿用浅色商务、1440×900、侧栏 240/64、表格/抽屉/对话框样式。

### 8.1 菜单树列表

```
┌ 系统管理 / 菜单管理 ──────────────────────────────────────────────┐
│ [🔍 搜索名称 / 路径] [类型: 全部 ▾] [状态: 全部 ▾] [新建根目录] [新建菜单] │
│ ┌───────────────────────────────────────────────────────────────┐ │
│ │ ▾ 系统管理        directory  /system       排序 1  启用 显示  ⋯ │ │
│ │   用户管理        menu       /system/users 排序 1  启用 显示  ⋯ │ │
│ │   角色管理        menu       /system/roles 排序 2  启用 显示  ⋯ │ │
│ │   菜单管理        menu       /system/menus 排序 3  启用 显示  ⋯ │ │
│ │   权限清单        menu       /system/permissions 4 启用 显示  ⋯ │ │
│ └───────────────────────────────────────────────────────────────┘ │
└───────────────────────────────────────────────────────────────────┘
```

- 树表：缩进 + 展开/收起箭头；列：名称、类型、路径、组件、排序、状态、显示、操作。
- 操作：详情/编辑、启用/停用、删除（`<Can>` 控制）。
- 搜索/筛选在前端对已加载完整树过滤；父节点命中时保留子节点路径。
- 空数据：「暂无菜单」+ 新建入口；加载失败可重试。

### 8.2 新建/编辑抽屉（480px）

```
┌ 新建菜单 ───────────────────── × ┐
│ 类型： (•) 菜单  ( ) 目录          │
│ 上级目录：[系统管理 ▾]             │
│ 名称：[订单管理            ]       │
│ 路径：[/business/orders    ] (创建后不可改) │
│ 组件：[business/orders   ▾]（目录隐藏） │
│ 图标：[orders              ]       │
│ 排序：[10                  ]       │
│ 权限码：[biz.order.read ▾]（可空） │
│ 显示： [✓] 导航中展示              │
│ 状态： [✓] 启用                    │
│                    [取消] [保存]    │
└────────────────────────────────────┘
```

- 类型切换时清空/禁用不适用字段；
- 上级目录只能选 directory，编辑时排除自身与后代；
- 创建时 `path` 可填，编辑时只读；
- 保存成功关闭抽屉并刷新树；409/422 字段级或全局提示。

### 8.3 启停/删除确认

- 启停：确认文案说明「停用后所有用户导航立即消失」；
- 删除：若接口返回 409，显示「存在 N 个子菜单 / 被 N 个角色绑定，请先处理」；
- 删除确认按钮红色，默认焦点在取消。

### 8.4 状态与权限

加载/空/失败/提交中/成功/403/409/422/503 与用户管理一致；无 `sys.menu.read` 整页无权限；按钮按矩阵显示。

## 9. 前端组件清单

| 组件 | 职责 |
|---|---|
| `SystemMenusPage` | 页面容器、查询、树状态 |
| `MenuTreeTable` | 树形表格、展开/收起、行操作 |
| `MenuFormDrawer` | 创建/编辑表单、父节点选择、组件/权限选项 |
| `MenuStatusDialog` / `MenuDeleteDialog` | 确认与冲突提示 |
| `shared/api/menus.ts` | 5 个接口封装 |
| `shared/menus/menuUtils.ts` | 树构建/过滤、父节点候选、校验 |

复用：`authorizedClient`、`<Can>`、`Loading`、全局通知、现有 CSS。

## 10. 测试验收标准

### 后端

- 树排序、父子组装、深度/环校验；
- 创建：合法、路径重复 409、父非目录 422、超深 422、目录带权限码 422、组件不在白名单 422；
- 编辑：path/type/component 不可改；移动成环 422；无变化不写审计；
- 启停：状态生效、审计一条、重复状态不写；
- 删除：有子 409、有绑定 409、无引用成功且审计；
- 权限隔离：四种权限组合；无 Token 401；
- 审计失败回滚；1062 并发路径；
- `MenuResolver` 回归（停用/隐藏/父停用/环）。

### 前端

- 树展开/收起、搜索、筛选；
- 新建目录/菜单、编辑、启停、删除（含 409 提示）；
- 四种权限组合按钮矩阵；
- 加载/空/失败/提交中状态；
- 真实 Chromium E2E（含 409/422/403）。

## 11. 未决问题与建议裁决

| # | 问题 | 建议 |
|---|---|---|
| D1 | 菜单 CRUD 审计事件不在冻结字典 | 批准新增 `menu_created/updated/status_changed/deleted`（A 类）；扩展 `changed_fields` 枚举到菜单字段 |
| D2 | 组件标识如何约束 | 后端 `config/menu_components.php` 白名单（与前端 routeRegistry 同步维护）；`GET /system/menu-options` 返回给前端 |
| D3 | 删除语义未冻结 | 采用 3.3：有子/有绑定 409，无引用硬删除，不级联 |
| D4 | `path`/`type`/`component` 是否可改 | 建议 `type`、`path` 创建后不可改；`component` 仅可由系统同步（Seeder/研发），菜单管理 API 不改；若要求可改需单独裁决 |
| D5 | 根节点是否允许 menu | 建议仅 directory 可作根，menu 必须挂目录 |
| D6 | 组件/权限选项接口权限 | 复用 `sys.menu.read` 的 `GET /system/menu-options`，不新增权限码 |

## 12. 已发现的现有偏差（不在本轮修改）

1. `MenuResolver` 对 directory 上的 `permission_code` 同样参与过滤，而 T02 规定目录不绑定权限；建议 T06-3 在写入侧强制目录为空，读取侧可保持兼容。
2. `sys_role_menu` 对菜单存在性仅有应用层校验，无外键；删除菜单前必须显式检查绑定（3.3）。
3. `sys_menu` 无 `component` 白名单约束，前端只能忽略未知组件；T06-3 应在后端补约束。

---

## 13. 最终裁决与实现（2026-12-13）

D1–D6 全部按建议批准并实施：

| 决策 | 落地 |
|---|---|
| D1 审计 | `menu_created/updated/status_changed/deleted`（A 类），已补入审计补充文档 |
| D2 组件白名单 | `backend/config/menu_components.php`，与 routeRegistry / SysMenuSeeder 一致；仅注册组件可创建 |
| D3 删除 | 有子节点、有角色绑定、受保护系统菜单 → 409；无引用才硬删除 |
| D4 字段 | `type/path/component` 创建后不可改；component 仅来自白名单且 path 必须匹配 |
| D5 层级 | 根仅 directory；menu 必须在目录下；最大三层；禁止自引用/环 |
| D6 选项 | `GET /system/menu-options` 使用 `sys.menu.read`，不新增权限码 |

补充约束：

- 目录 `permission_code` 必须为 null（创建/更新均返回 422）。
- 角色菜单绑定事务内按菜单 ID 升序 `FOR UPDATE` 锁定并复核存在性。
- 菜单删除先锁菜单行，再检查子节点/角色绑定/受保护路径；与绑定共用行锁串行化。
- 双 Worker 测试验证删除与绑定竞争后不会出现孤儿绑定。

实现文件：`MenuRepository`、`MenuService`、`MenuController`、`route/system.php`、`RouteAccess`、`AuditEventValidator`、`config/menu_components.php`；测试 `MenuManagementTest`、`http_menu_smoke.php`、`menu_role_worker.php`。
---

## 14. 父子层级并发修复（T06-3-BE-FIX）

根因：原 `lockChain()` 用普通 `findById()` 读取祖先，随后 `lockByIds()` 忽略缺行，`loadById()` 仍为普通快照读；父目录被并发删除后可能继续插入子节点形成孤儿。

修复：

- `lockChain()` 改为逐级 `SELECT ... FOR UPDATE`，返回最新行映射；缺行/环立即 422。
- 创建：父链锁定后按 `count(chain)+1` 判深度。
- 更新：锁节点 → 锁新父链 → 递归锁定子树（`parent_id` 行锁）→ 深度/环校验。
- 删除：锁节点 → 锁定子节点行 → 锁定角色绑定行，再判断 409。
- 全部校验数据来自锁定读，锁持有到提交；不关闭事务、不降低隔离级别。
- `parent_id` / `menu_ids` 先与 `PHP_INT_MAX` 比较再转 int。

测试：`tests/Support/menu_hierarchy_worker.php`；`MenuManagementTest` 新增创建 vs 删除父、移动 vs 删除目标父、移动超深、ID 边界用例。
### 14.1 并发测试屏障强化（补充验收）

- 移除 Worker 启动前预创建 go 文件的做法；改为 ready → 测试创建 go。
- 主连接持锁后轮询 `information_schema.processlist`，确认 Worker 的 `sys_menu ... FOR UPDATE` 连续存在 ≥200ms，才释放/提交；5s 超时即失败。
- 新增真实并发场景：两个 Worker 共享 go 屏障，同时执行「移动 X 到 R2」与「在 X 下创建子节点」；仅一方成功，最终最大深度 ≤3。
- 连续 3 次执行覆盖到两种成功顺序（断言数 7/8/7）。