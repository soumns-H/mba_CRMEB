# T02 · 身份认证与授权体系语义契约设计（v0.2.1 基线）

| 项 | 值 |
|---|---|
| 版本 | **v0.2.4 · 评审通过（设计基线）** |
| 上一版 | v0.2.3（评审通过） |
| 状态 | **只设计**。不构成 DDL 执行授权；T03 需另出详细设计并再次评审 |
| 前置 | T01 运输层已验证；ADR-009 V2.0 + 变更单 C01 已批准，不得重新选型 |
| 本轮变更 | 补全 D-T02-18 的字段级清单；明确 `password_changed_at` 语义（仅用户本人改密时更新）；核对迁移目录一致性 |

### v0.2 变更摘要

| # | 类型 | 内容 |
|---|---|---|
| C1 | **修正** | MySQL 唯一性**不能**全部交给应用层：主键/唯一索引必须由数据库兜底；CHECK 才归应用层 |
| C2 | **修正** | Session 终止字段统一为 `end_reason` + `ended_at`（不再用 `revoked_reason`），`status` 与原因分离 |
| C3 | **修正** | 权限判定顺序：认证 → **路由是否声明权限（R1）** → 超管 → 普通权限 |
| C4 | **修正** | `sys_role.is_super` 的生效条件与并发唯一性方案 |
| C5 | 补充 | 用户名不区分大小写（规范化 + 唯一索引） |
| C6 | 补充 | 目录节点不授予 API 权限；父级停用则子级不单独展示 |
| C7 | 补充 | 审计日志与访问日志职责分离，给出最低事件清单 |
| C8 | 补充 | 迁移目录**曾假设**为 `backend/phinx/Migration/`（该假设已被 C10 实测推翻，最终目录见 §15.2） |
| **C9** | **新增** | **路由访问类型**（public / refresh_cookie / authenticated / permission），解决 R1 与登录、自助接口的冲突（D-T02-16） |
| **C10** | **更正** | **迁移目录实测为 `backend/database/migrations/`**（工具硬编码，不可配置），D-T02-11 据此修订 |

> 与 v0.1 的差异均在上表标注；未被点名的章节语义未变。

---

## 1. 定位与术语

**基座**提供身份、会话、授权与资源注册的通用契约；**业务模块**只声明自己需要的权限与菜单。

| 术语 | 定义 | 不是什么 |
|---|---|---|
| 用户（User） | 系统中的操作主体，拥有唯一账号 | 不是登录会话 |
| 会话（Session） | 一次登录产生的、可被独立终止的长期凭据容器 | 不是 Access Token |
| 角色（Role） | 权限与菜单的集合，授予用户 | 不是组织架构 |
| 权限（Permission） | 一个可被判定的**操作**，三段式编码 | 不是菜单、不是按钮、不是数据范围 |
| 菜单（Menu） | 导航资源，决定"看得见什么" | **不是**访问控制依据 |
| API 资源（API Resource） | 受保护端点及其所需权限码的映射 | 不是独立数据表 |

模型定位：**RBAC0**——用户 ↔ 角色 ↔ 权限。不做角色继承、ABAC、数据范围。

---

## 2. 三条架构边界

### 2.1 认证引擎 ⟂ 用户管理

| 维度 | 认证引擎 | 用户管理 |
|---|---|---|
| 回答的问题 | 你是谁、这次会话还算不算数 | 有哪些用户、什么状态、什么角色 |
| 写操作 | 签发/轮换/终止会话、更新 `last_seen_at` | 用户创建、读取、更新、禁用及角色分配 |
| 对 `sys_user` | **只读**：`id / username / status / password_hash` | 读写全部字段 |
| 失败语义 | 401 | 403 / 422 |
| 是否感知菜单 | **完全不知道** | 可为角色挂菜单 |
| 数据归属 | `auth_session` | `sys_user`、`sys_user_role` |

**硬约束**：认证引擎不得调用用户管理的业务方法；用户管理不得签发或解析令牌。

### 2.2 权限 ⟂ 菜单

| | 权限 | 菜单 |
|---|---|---|
| 用途 | 判定「能不能做」 | 决定「看不看得见」 |
| 作用点 | **API 路由**（服务端强制） | 前端渲染（客户端体验） |
| 存储 | `sys_permission` | `sys_menu` |
| 角色绑定 | `sys_role_permission` | `sys_role_menu`（独立表） |

**三条铁律**：

- **R1 默认拒绝**：路由未声明权限 → 拒绝（超管也不例外，见 §5）
- **R2 权限声明在路由上**，不在 Controller 方法体
- **R3 API 授权不依赖菜单**

**反模式（禁止）**：用 `sys_menu.permission_code` 鉴权；给每个菜单硬塞权限码；把按钮当菜单；把 `status=0` 当成"接口已禁用"。

### 2.3 基座 ⟂ 业务模块

```text
基座                     业务模块
────                     ────────
定义契约接口              声明自己的权限与菜单
定义表结构与 CLI          不建用户/角色/会话表
不感知业务                不绕开 perm:sync 直插 sys_permission
```

插件市场与模块注册机制**仍不做**。

---

## 3. 六个核心实体

### 3.1 User（`sys_user`）

| 字段 | 类型 | 语义 | 约束 |
|---|---|---|---|
| `id` | bigint unsigned | 主键 | PK |
| `username` | varchar(64) | 登录名 | **UNIQUE（数据库）**；入库前规范化为小写 |
| `password_hash` | varchar(255) | Argon2id 哈希 | 永不出现在任何响应中 |
| `nickname` | varchar(64) | 展示名 | 可空 |
| `email` | varchar(128) | 联系邮箱 | 可空、**不唯一**（Q3） |
| ` status ` | tinyint | ` 1=启用 / 0=禁用 ` | **每请求必须检查**（ADR D9） |
| `must_change_password` | tinyint | `1=下次登录必须改密` | 强制改密门禁，见 §5.2 与 D-T02-18 |
| `last_login_at` | datetime | 最近登录成功 | 可空 |
| `password_changed_at` | datetime | 改密时间 | 用于会话失效判定 |
| `created_at` / `updated_at` | datetime | 公共字段 | 见 §11 时间字段规则 |

**语义要点**

- **账号唯一性由 `username` 承担**；`email` 仅作联系信息，不参与登录。
- **用户名限定 ASCII 字符集**（D-T02-12 附加要求）：只允许 `[a-z0-9._-]`，长度 3–64，入库前统一 `strtolower`。**不允许**中文、空格、重音字符与其它 Unicode 字符——展示名由 `nickname` 承担。
  - 为什么限定 ASCII：`strtolower()` 只折叠 ASCII，而 `utf8mb4_unicode_ci` 还会做重音不敏感比较（如 `é` 与 `e`），两者规则不一致会造成"看起来不同、却判重"的吊轨。限定字符集后，应用层规范化与数据库唯一索引语义完全对齐。
  - 数据库 `utf8mb4_unicode_ci` 唯一索引作为二次兜底。
- **用户只禁用，不删除**（Q4）：**不设** `deleted_at`、不做软删除、不提供物理删除接口。
- 禁用即撤销该用户全部有效会话，原因是 `user_disabled`（与 `admin_revoked` 区别见 §8.4）。
- 用户**不直接持有权限**，权限一律经角色获得。
- 超管标记**不在用户表**，在 `sys_role.is_super`（见 3.3）。
- 密码哈希：`password_hash()` / `password_verify()` / `password_needs_rehash()`；**禁止**自造 Salt；部署预检要求 Argon2id 可用（Q2），**不允许静默降级 bcrypt**。

### 3.2 Session（`auth_session`）

| 字段 | 语义 |
|---|---|
| `id` | 会话标识（sid），ULID/UUID，写进 Access Token 的 `sid` |
| `user_id` | 归属用户 |
| `current_token_hash` | 当前 Refresh 的 SHA-256 摘要，**UNIQUE** |
| `prev_token_hash` | 上一代摘要，**UNIQUE**，仅用于宽限期重放识别（C01） |
| `rotated_at` | 上次轮换时间 |
| `grace_used` | 本代宽限是否已用（每代 ≤1 次） |
| `last_seen_at` | **仅 Refresh 成功时更新**（空闲基准，D4） |
| `absolute_expires_at` | 登录 + 8h，服务端强制（D5） |
| `status` | `active` / `revoked` / `expired` |
| `end_reason` | 终止原因枚举（C2，9 种，见 §8.3）；`active` 时为 NULL |
| `ended_at` | 终止时刻；`active` 时为 NULL |
| `login_ip` / `user_agent` / `device_label` | 审计与会话列表 |

**绝不存储**：Refresh 明文、Access 明文、日志中的完整摘要。

**会话上限**：每用户 5 个活跃会话，超限**踢最旧**（`last_seen_at` 最小），登录事务内对 `sys_user` 行加锁（ADR D6）。

### 3.3 Role（`sys_role`）

| 字段 | 语义 |
|---|---|
| `id` | PK |
| `code` | 稳定标识（`super_admin`、`ops`），**UNIQUE**，代码引用它 |
| `name` | 展示名 |
| `is_super` | 超管标记（0/1） |
| `status` | 启用 / 禁用 |
| `sort` / `remark` | 排序、说明 |

**`is_super` 的四条硬规则**（C4）

1. **全局至多一个 `is_super=1`**，由数据库唯一约束保证（方案见 §11.3），不靠应用层自觉。
2. **只有"启用状态的超管角色"才赋予超管放行能力**；角色 `status=0` 时立即失效。
3. **禁用的超管角色不得绕过普通权限校验**：此时按普通用户处理（查其非超管角色的权限并集）。
4. 内置角色 `super_admin` **不可删除、不可改 `is_super`**；超管每次放行**必须写审计**。

### 3.4 Permission（`sys_permission`）

| 字段 | 语义 |
|---|---|
| `id` | PK |
| `code` | 三段式，**UNIQUE** |
| `name` | 中文名 |
| `module` | 归属模块（冗余，便于筛选） |
| `is_deprecated` | 已废弃标记，**不物理删除** |
| `created_at` / `updated_at` | 公共字段 |

权限来源是**代码声明**，由 `perm:sync` upsert；只描述操作，不描述数据范围与可见性。

### 3.5 Menu（`sys_menu`）

| 字段 | 语义 |
|---|---|
| `id` | PK |
| `parent_id` | 父菜单，`0` 为根 |
| `type` | **仅 `directory` / `menu`**（无 `button`，Q8） |
| `name` | 标题 |
| `path` | 前端路由路径，**UNIQUE** |
| `component` | 前端组件标识（静态路由表的 key） |
| `icon` / `sort` | 图标、排序 |
| `permission_code` | **可空**，仅用于可见性过滤，**不参与 API 授权** |
| `status` | 菜单记录是否启用、是否参与下发 |
| `visible` | 启用的菜单是否在导航中展示 |

**`status` 与 `visible` 的精确语义**（C7/修正 4）

| 字段 | 含义 | **不能**做什么 |
|---|---|---|
| `status=0` | 该菜单记录不参与资源下发（前端拿不到） | 不能宣称"该页面对应的 API 已自动禁止" |
| `visible=0` | 已启用但不在导航中展示（可直达） | 不能当作"无权访问"的依据 |

**两者都不构成授权**：前端直接访问页面时按**静态路由声明的权限码**判准入，后端 API 独立校验。

### 3.6 API Resource（Q1：不建表）

三元组契约：

```text
(method, path_pattern, permission_code)
GET    /api/v1/users        → sys.user.read
POST   /api/v1/users        → sys.user.create
DELETE /api/v1/users/{id}   → sys.user.delete
```

授权依据始终是：**路由声明的权限码 → 用户的角色 → 角色的权限**。

`perm:sync` 只维护权限字典，不替代路由声明。若审计需要清单，由 T04 从路由导出**只读文档**，不作为授权依据。

---

## 4. 关系模型

```text
sys_user ─< sys_user_role >─ sys_role ─< sys_role_permission >─ sys_permission
                                 │
                                 └─< sys_role_menu >────────── sys_menu (自引用)

sys_user ─< auth_session
```

| 约束 | 说明 |
|---|---|
| 三张绑定表 | 复合主键 `(a_id, b_id)` + 反向索引 |
| 外键 | **禁止跨模块外键**，只存 ID |
| 删除角色 | 应用层先清绑定，不靠级联 |
| 菜单层级 | ≤ 3 层，`parent_id` 自引用 |

---

## 5. 授权判定（C3 修正后）

### 5.1 路由访问类型（D-T02-16）

R1「未声明权限 → 拒绝」对**受保护业务路由**成立，但登录、刷新、自助接口天然没有 RBAC 权限码。因此**每条路由必须声明访问类型**：

| 类型 | 认证要求 | 权限要求 | 适用 |
|---|---|---|---|
| `public` | 无 | 无 | `/auth/login`、`/ping`、`/health` |
| `refresh_cookie` | Refresh Cookie + CSRF | 无 | `/auth/refresh` |
| `authenticated` | 有效 Session | **无 RBAC 码**，但必须做**资源归属校验** | `/auth/me`、`/auth/logout`、`/auth/change-password`、本人会话操作 |
| `permission` | 有效 Session | **必须声明 permission_code** | 用户管理、角色管理等业务接口 |

**五条规则**

1. 每条 API 路由必须显式声明访问类型；
2. **未声明访问类型的路由一律拒绝**（默认拒绝原则不放松）；
3. `permission` 类型必须声明权限码，否则视为配置错误；
4. 超管只能绕过「普通权限集合判定」，**不能**绕过身份认证与路由声明检查；
5. `authenticated` 类型必须做资源归属校验（如"只能操作自己的会话"），**不得**借该类型访问他人资源。

### 5.2 请求级执行顺序

```text
1. 身份认证
   public / refresh_cookie 以外的路由：Session 有效？JWT 验签？sys_user.status=1？ → 否则 401

2. 访问类型解析
   未声明类型 → 403（配置缺失即拒绝）

3. 强制改密门禁（D-T02-18）
   sys_user.must_change_password = 1 时，只放行三个接口：
     POST /api/v1/auth/change-password
     POST /api/v1/auth/logout
     GET  /api/v1/auth/me
   其余一律 403 AUTH_PASSWORD_CHANGE_REQUIRED
   ★ 该门禁在权限判定之前，超管同样受限

4. 分支
   public          → 放行
   refresh_cookie  → 校验 Cookie + CSRF（+ 限流）→ 放行
   authenticated   → 资源归属校验 → 放行
   permission      → 进入 5、6

5. 超管判定
   拥有「启用状态的超管角色」→ 写审计 → 放行

6. 普通权限判定
   所需 code ∈ 用户权限集合 → 放行；否则 403 AUTH_FORBIDDEN

> **关于「只有三个接口」的准确含义（v0.2.3 澄清）**
>
> - **业务接口白名单**：`/auth/change-password`、`/auth/logout`、`/auth/me`——只有这三个业务接口放行；
> - `refresh_cookie` **不算**在白名单内，它是**独立的认证控制流程**，单独允许执行（否则 15 分钟的 Access 过期会把用户卡死在改密页）；
> - Refresh 只轮换 Token，**不解除** `must_change_password`，也不放行业务接口。
>
> 这样写是为了避免后续实现把「只允许三个接口」理解为「Refresh 也必须禁止」。
```

> v0.1 把「权限判定」放在「超管短路」之前，会让超管在未显式拥有该权限码时被提前拒绝；v0.2 已修正，本版补充访问类型后顺序保持不变。

### 5.3 权限集合

```text
P(u) = ⋃ { P(r) | r ∈ R(u), status(r)=1 }        // 仅启用角色参与
isSuper(u) = ∃ r ∈ R(u): r.is_super=1 ∧ status(r)=1
```

- 角色禁用 → 其权限立即失效（无需重登，每请求查库）
- 拥有`已禁用`超管角色 → **不**获得超管放行，回落到普通权限判定（C4 规则 3）
- T04 直查 MySQL、不做缓存（ADR D13）

### 5.4 审计

超管放行、权限拒绝（403）、会话终止，必须落审计（见 §14）。审计事件与访问日志是**两类数据**（C7）。

---

## 6. 权限码规范

```text
{module}.{resource}.{action}
```

正则：`/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2}$/`

- 全小写；无通配符；无继承；无中文/空格
- **保留前缀**：`sys`（系统管理）、`auth`（认证自身）
- 建议动作词：`read` / `create` / `update` / `delete` / `export` / `import` / `approve`

---

## 7. 菜单契约

### 7.1 类型

| type | 用途 | component |
|---|---|---|
| `directory` | 分组，只做导航组织 | 无 |
| `menu` | 可点击页面 | 有 |

**目录节点不授予 API 权限**（C6）：它没有 `permission_code` 绑定能力，只有子菜单才可能关联权限。

**不含 `button`**（Q8）：按钮显隐由前端按 `permissions[]` 判定；后端接口独立校验。

### 7.2 前后端职责

```text
后端：下发 menus[]（树）+ permissions[]（扁平码）
前端：静态注册路由表（path → component）
      路由准入与按钮显隐 → 按权限码，不按菜单存在性
```

`path` 是唯一对齐键；前端路由表里不存在的 `path` 视为无效菜单（忽略 + 告警）。

### 7.3 菜单树组装（多角色并集，Q5）

```text
S(u) = ⋃ { M(r) | r ∈ R(u), status(r)=1 }    // 去重：同一菜单只出现一次
可见 = S(u) 中 status=1 的节点
       ∩（有 permission_code 时）用户拥有该权限
       ∪ 其有效父目录链
```

**父级规则**（C6）

- 子菜单被授权 → 其**有效父目录**一并纳入导航树
- 父级 `status=0` → 子级**不单独展示**（不补链、不悬挂）
- 不允许出现无父级的孤立菜单（`parent_id` 必须指向存在的记录或 0）

多角色合并的边界情况（如父目录只被角色 A 绑定、子菜单只被角色 B 绑定）由 T03 出细则。

---

## 8. 会话生命周期

### 8.1 ADR-009 映射

| 决策 | 落点 |
|---|---|
| RS256 3072 / `typ=brandos-access+jwt` | Access 声明与验签；密钥在 webroot 外、权限 600 |
| Access 15min / 空闲 30min / 绝对 8h | 15min 是 JWT `exp`；30min 与 8h 为 Session 级服务端约束 |
| Refresh ≥256-bit、仅存 SHA-256 | `current_token_hash` / `prev_token_hash` |
| 每次成功必须轮换 | `current → prev`，新值写 `current` |
| 宽限 10s / 每代 1 次 | `rotated_at` + `grace_used`；**不是**幂等返回同一对令牌 |
| 每用户 5 会话，踢最旧 | 登录事务内 `sys_user` 行锁 |
| 角色权限不入 JWT | 每请求查库 |
| 401 分类 | 仅 `AUTH_TOKEN_EXPIRED` 触发刷新 |
| CSRF 双提交 Cookie | Refresh Cookie `Path=/api/v1/auth` |
| 限流 | 登录 username+IP；刷新 session+IP |

### 8.2 状态机

```text
        login
          │
          ▼
       active ──── refresh 成功（轮换 + 更新 last_seen_at）───► active
          │
          ├─ 空闲 30min ───────────► expired  (idle_timeout)
          ├─ 登录满 8h ─────────────► expired  (absolute_timeout)
          ├─ 主动登出 ──────────────► revoked  (logout)
          ├─ 全端登出 ──────────────► revoked  (logout_all)
          ├─ 改密 ──────────────────► revoked  (password_changed)   ← 撤销全部含当前
          ├─ 管理员踢会话 ──────────► revoked  (admin_revoked)
          ├─ 用户被禁用 ────────────► revoked  (user_disabled)
          ├─ Refresh 重放（超宽限）─► revoked  (replay_detected)
          └─ 超 5 会话被淘汰 ───────► revoked  (concurrency_evicted)
```

`revoked` 与 `expired` 都是终态，离开 `active` 不可复活。

### 8.3 九种终止原因（Q6，C2）

| end_reason | 终态 | 含义 |
|---|---|---|
| `logout` | revoked | 用户主动登出当前会话 |
| `logout_all` | revoked | 用户主动登出全部设备 |
| `password_changed` | revoked | 改密导致全部会话失效（含当前） |
| `admin_revoked` | revoked | **管理员撤销某个具体会话** |
| `user_disabled` | revoked | **管理员禁用用户，导致其全部会话失效** |
| `replay_detected` | revoked | Refresh 重放且超出宽限期 |
| `concurrency_evicted` | revoked | 超过 5 会话，淘汰最旧 |
| `idle_timeout` | expired | 空闲 30min |
| `absolute_timeout` | expired | 登录满 8h |

**`admin_revoked` 与 `user_disabled` 不得混用**：前者是会话级动作，后者是用户级动作，前端提示与审计口径不同。

### 8.4 与用户状态的联动

- `status=0` → 立即终止该用户全部会话，`end_reason='user_disabled'`
- **每请求必须校验 `sys_user.status`**（ADR D9），不能只验 JWT 签名

### 8.5 密码变更与会话撤销的原子性（v0.2.4 补全）

**两条触发路径，行为必须一致：**

| 路径 | 触发者 | 必须做的事 |
|---|---|---|
| 用户自助改密 | 用户本人（`POST /auth/change-password`） | 改密 + 撤销该用户**全部**会话（含当前）+ 清 Refresh Cookie |
| 管理员重置他人密码 | 管理员（T04 业务接口） | 改密 + 置 `must_change_password=1` + 撤销该用户**全部**会话 |

**管理员重置也必须撤销会话**——只置 `must_change_password=1` 是不够的：旧 Refresh Cookie 仍可能继续轮换，持有者还能继续走改密流程，等于"密码已被接管但旧持票人还没被踢下线"。

**字段级清单（管理员重置路径）**

| 对象 | 处理 | 说明 |
|---|---|---|
| `sys_user.password_hash` | 更新为新密码的 Argon2id 哈希 | 绝不明文 |
| `sys_user.must_change_password` | 置 **1** | 强制用户下次登录必须改密 |
| `sys_user.password_changed_at` | **不改** | 语义见下 |
| `auth_session`（`status='active'`） | 全部置 `status='revoked'`、`end_reason='password_changed'`、`ended_at=now()` | 使用既有枚举，不新增原因 |
| `auth_session`（已 `revoked`/`expired`） | **原样保留** | **不得覆盖历史终止原因与时间**，否则审计断链 |
| 事务 | 上述用户行更新 + 会话撤销 **同一事务** 提交 | 失败整体回滚 |

**`password_changed_at` 的语义（v0.2.4 明确）**

> `password_changed_at` = **用户本人完成密码修改的时间**。

| 场景 | 是否更新 `password_changed_at` |
|---|---|
| 用户自助改密 | ✅ 更新为当前时间 |
| 用户按强制改密流程改密 | ✅ 更新 |
| 管理员重置他人密码 | ❌ **不更新**——此时只是"管理员设置了临时凭据"，用户尚未完成改密 |
| 用户下次登录后完成改密 | ✅ 此时更新 |

这与"时间语义与强制状态分离"的既有原则一致：强制状态由 `must_change_password` 表达，`password_changed_at` 只记录用户自己的凭据变更时刻。**T04/T05 不得对同一字段另作解释。**

**事务要求**

```text
同一数据库事务内完成：
  1. UPDATE sys_user SET password_hash = ?, must_change_password = ?
     [自助改密时 additional: password_changed_at = now()]
  2. UPDATE auth_session SET status='revoked', end_reason='password_changed', ended_at=now()
     WHERE user_id = ? AND status='active'          -- 只动 active，不碰历史记录
  3. 提交
失败 → 整体回滚；不允许出现「密码已改、旧会话仍有效」的中间态。
```

**Cookie 清理**：提交成功后清除当前请求的 Refresh Cookie（仅自助改密路径有）并返回统一 envelope；管理员重置路径不需要清管理员自己的 Cookie。

---

## 9. 接口契约

### 9.1 两个契约接口（T01 已预留，绑定 0 个）

```text
SessionValidatorInterface
  validate(sid) → SessionContext { session_id, user_id, username, status,
                                   absolute_expires_at, last_seen_at }

PermissionResolverInterface
  permissionsFor(userId) → string[]
  isSuper(userId) → bool          // 仅当拥有「启用状态的超管角色」
```

定义在基座，实现由认证模块提供，`app/provider.php` 绑定；业务模块只依赖接口。

### 9.2 `php think perm:sync`

```text
输入：各模块声明的权限数组
行为：upsert sys_permission（按 code）
      新 → 插入；已存在 → 更新 name/module；代码消失 → is_deprecated=1
输出：新增 / 更新 / 废弃 计数
```

菜单**不**由 `perm:sync` 管理（菜单有运营编辑需求，T03 定）。

---

## 10. 数据模型约定

| 约定 | 内容 |
|---|---|
| 表名 | `{module}_{entity}`，无全局前缀 |
| 公共字段 | `id` / `created_at` / `updated_at` |
| 外键 | 禁止跨模块外键，只存 ID |
| 字符集 | `utf8mb4` / `utf8mb4_unicode_ci` |
| 命名 | 蛇形；布尔 `is_*`；状态 `status` |
| 删除 | **用户只禁用**；权限只弃用；角色暂不删（T03 定） |

---

## 11. MySQL 8.0.12 能力与写法约束（C1 修正）

### 11.1 哪些交给数据库、哪些交给应用

| 类别 | 归属 | 说明 |
|---|---|---|
| **主键 / 唯一索引** | **数据库** | 并发下唯一应用层挡不住，必须 DB 兜底 |
| **外键** | 按约定禁用（跨模块） | 同库绑定表可用复合主键约束 |
| **CHECK 约束** | **应用层** | 8.0.12 解析但**忽略**（8.0.16 才强制） |
| **状态取值校验** | **应用层** | 同上 |
| **时间默认值** | 数据库 **允许** | `DEFAULT CURRENT_TIMESTAMP` / `ON UPDATE CURRENT_TIMESTAMP` 是 5.6+ 能力，8.0.12 可用 |
| **表达式默认值** | **禁止** | 如 `DEFAULT (UUID())`，需 8.0.13+ |
| **函数索引** | **禁止** | 需 8.0.13+；用**生成列 + 普通索引**替代 |

> v0.1 笼统写"唯一性交给应用层"是**错误**的，本版已修正。

### 11.2 必须由数据库保证的唯一性

| 表 | 约束 |
|---|---|
| `sys_user` | `UNIQUE(username)` |
| `sys_role` | `UNIQUE(code)` |
| `sys_permission` | `UNIQUE(code)` |
| `sys_menu` | `UNIQUE(path)` |
| `auth_session` | `UNIQUE(current_token_hash)`、`UNIQUE(prev_token_hash)` |
| `sys_user_role` | `PRIMARY KEY(user_id, role_id)` |
| `sys_role_permission` | `PRIMARY KEY(role_id, permission_id)` |
| `sys_role_menu` | `PRIMARY KEY(role_id, menu_id)` |

### 11.3 `is_super` 的全局唯一（单个超管）

布尔字段**不能**直接加 UNIQUE（会限制 `is_super=0` 的重复）。8.0.12 可用方案：

**方案 A（推荐）：生成列 + 唯一索引**

```sql
is_super TINYINT NOT NULL DEFAULT 0,
super_uniq TINYINT GENERATED ALWAYS AS (IF(is_super = 1, 1, NULL)) STORED,
UNIQUE KEY uk_super (super_uniq)
-- 唯一索引允许多个 NULL ⇒ 至多一行 is_super=1
```

生成列是 5.7+ 能力，8.0.12 支持；`IF()` 为确定性表达式，可用于 STORED 生成列。

**方案 B（备选）：单行锁 + 应用层校验**

`SELECT ... FOR UPDATE` 锁住超管配置行后再判断，事务内保证不出现第二个。复杂度更高，只在方案 A 被 T03 实测否决时启用。

### 11.4 时间字段

- `created_at`：`DEFAULT CURRENT_TIMESTAMP`
- `updated_at`：`DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- 业务时间（`last_seen_at` / `ended_at` / `absolute_expires_at`）：**由应用写入**，不用默认值

---

## 12. API 面（T04 实现）

| 方法 | 路径 | 说明 | 认证 |
|---|---|---|---|
| POST | `/api/v1/auth/login` | 登录，返回 Access + 设置 Refresh Cookie | 否 |
| POST | `/api/v1/auth/refresh` | 轮换 Refresh | Cookie |
| POST | `/api/v1/auth/logout` | 撤销当前会话 | 是 |
| POST | `/api/v1/auth/change-password` | 修改密码（含强制改密）；成功后撤销全部会话 | 是 |
| GET | `/api/v1/auth/me` | `{user, permissions[], menus[]}` | 是 |
| GET | `/api/v1/auth/sessions` | 会话列表 | 是 |
| DELETE | `/api/v1/auth/sessions/{sid}` | 踢指定会话 | 是 |

响应一律走 T01 envelope。

---

## 13. 错误码（`AUTH_*` 规划，T04 前均未实现）

| code | HTTP | 触发 | 前端行为 |
|---|---|---|---|
| `AUTH_INVALID_CREDENTIALS` | 401 | 账号/密码错误 | 提示，不刷新 |
| `AUTH_TOKEN_EXPIRED` | 401 | Access 过期 | **唯一触发 refresh** |
| `AUTH_TOKEN_INVALID` | 401 | 签名/结构不符 | 直接登出 |
| `AUTH_SESSION_REVOKED` | 401 | 会话已终止 | 直接登出 |
| `AUTH_REFRESH_REPLAY` | 401 | Refresh 重放 | 登出 + 提示 |
| `AUTH_FORBIDDEN` | 403 | 无权限 | 提示，**不刷新** |
| `AUTH_PASSWORD_CHANGE_REQUIRED` | 403 | 强制改密期间访问非白名单接口 | 跳转改密页，**不刷新** |

> 强制改密期间的 403 仍走统一 envelope，不另造响应格式。

---

## 14. 审计事件最低清单（Q10，C7）

**审计日志 ≠ 访问日志**：

| | 访问日志 | 审计日志 |
|---|---|---|
| 记录什么 | 请求过程（method/path/status/duration） | 安全与管理行为 |
| 生产者 | `RequestTrace` | 各业务点显式调用 |
| 存储 | 文件（T01 已实现） | **数据库表**（T04 设计） |
| 关联 | 两者都用 `request_id`，但不能互相替代 |

**最低事件清单**（T02 定分类，T04 定表）：

| 类别 | 事件 |
|---|---|
| 登录安全 | 登录成功、登录失败 |
| Token 安全 | Refresh 重放 |
| Session 管理 | 会话撤销、会话超时、并发淘汰 |
| 权限安全 | **超管特殊放行**、权限拒绝（403） |
| 用户管理 | 用户禁用、密码修改、角色分配变更 |
| 角色管理 | 角色启停、权限绑定变更、菜单绑定变更 |

**禁止落库**：密码明文、Access Token、Refresh Token 及其**完整**摘要。

---

## 15. 迁移目录与工具（Q11，已按实测更正）

### 15.1 实测结论（推翻原假设）

在隔离副本中对 `topthink/think-migration` v3.1.1 + ThinkPHP 8.1.4 做了实测：

| 项 | 结果 |
|---|---|
| 安装 | 成功，`No security vulnerability advisories found` |
| 命令 | `migrate:create` / `migrate:run` / `migrate:status` / `migrate:rollback` / `seed:create` / `seed:run` 均存在 |
| 实际生成目录 | **`backend/database/migrations/`** |
| 是否可配置 | **否**。路径硬编码在 `Creator.php:60`：`getRootPath() . 'database/migrations'` |
| 在 MySQL 8.0.12 上运行 | 成功（建表、`migrations` 记录表、回滚删除表） |

**因此原计划的 `phinx/Migration/` 目录不可用**——除非改 vendor，那是禁止的。D-T02-11 据此修订。

### 15.2 修订后的目录

```text
backend/
├── app/
├── config/
├── database/                 ← 由迁移工具自动创建（非空）
│   ├── migrations/           ← migrate:create 的落点
│   │   ├── 20261209xxxx_create_sys_user.php
│   │   ├── 20261209xxxx_create_sys_role.php
│   │   └── ...
│   └── seeds/                ← seed:create 的落点
└── public/
```

- 领域命名：`CreateSys*` / `CreateAuth*`，业务模块用自己的前缀
- 文件名由工具生成（`{timestamp}_{snake_name}.php`），类名为 CamelCase

### 15.3 与 T01「禁止空 `database/` 目录」的关系

T01 的规则针对的是**无用途的空目录**（当时 Migration 尚未引入）。现在 `database/migrations` 由工具创建且**必然非空**，不属于该禁令的射程。

**结论**：规则不解除、也不需要解除；`database/` 因为承载迁移而合法存在。若评审认为仍需字面遵守"不得出现 `database/`"，那 T03 就无法使用该迁移工具——二者只能取其一，建议取"目录有实际用途"的解释。

### 15.4 待 T03 确认的细节

- `migrate:status` 在本项目输出为空（无迁移时），需确认是否影响可观测性
- 回滚粒度（`--target`）与多批次迁移的执行顺序
- `seed:run` 的幂等性（重复执行是否报错）

---

## 16. 决策表（Q1–Q11 全部裁决）

| 编号 | 决策 | 状态 |
|---|---|---|
| D-T02-01 | RBAC0，不做继承 / ABAC / 数据范围 | **Approved** |
| D-T02-02 | `username` 创建后不可修改 | **Approved** |
| D-T02-03 | 权限与菜单使用独立绑定表 | **Approved** |
| D-T02-04 | 权限码三段式、无通配符、无继承 | **Approved** |
| D-T02-05 | `perm:sync` upsert + 弃用标记，不物理删除 | **Approved** |
| D-T02-06 | API Resource 不建表（契约概念） | **Approved** |
| D-T02-07 | 超管标记在角色上，放行必须审计 | **Approved** |
| D-T02-08 | 菜单只有 `directory` / `menu` | **Approved** |
| D-T02-09 | 9 种 Session 终止原因 | **Approved** |
| D-T02-10 | 认证引擎只读 `sys_user` 必要字段 | **Approved** |
| **D-T02-11** | 迁移文件集中在 `backend/database/migrations/`（工具硬编码，实测更正） | **Approved（修订）** |
| D-T02-12 | 用户名不区分大小写（规范化 + 唯一索引） | **Approved** |
| D-T02-13 | 唯一性由数据库强制，CHECK 由应用层 | **Approved** |
| D-T02-14 | 超管唯一性用「生成列 + 唯一索引」 | **Verified（8.0.12 实测 6/6 通过）** |
| D-T02-15 | 审计与访问日志分离，六类最低事件 | **Approved** |
| D-T02-16 | 路由访问类型：public / refresh_cookie / authenticated / permission | **Approved（v0.2.1 新增）** |
| D-T02-17 | 用户名限定 ASCII `[a-z0-9._-]`，长度 3–64 | **Approved（F03 追认，2026-12-10）** |
| **D-T02-18** | **强制改密语义**：`must_change_password` 门禁、三接口白名单、Refresh 可轮换但不解锁、改密后撤销全部会话、403 走统一 envelope；**管理员重置密码同样撤销全部会话且与改密同事务** | **Approved（v0.2.3 补充后追认）** |

---

## 17. 风险

| 编号 | 风险 | 缓解 |
|---|---|---|
| R-T02-01 | 权限码在代码与库间漂移 | `perm:sync` 唯一入口 + T04 一致性检查 |
| R-T02-02 | 超管绕过审计 | 放行必审计（D-T02-07） |
| R-T02-03 | 会话摘要泄露 | 只存 SHA-256；日志不记完整摘要 |
| R-T02-04 | 菜单被当权限 | R3 + 契约明示 + 评审清单 |
| R-T02-05 | 多角色菜单合并边界（父/子分属不同角色） | T03 出细则 |
| R-T02-06 | 8.0.12 无 CHECK 强制 | 应用层校验 + 数据自检脚本 |
| R-T02-07 | 每请求查库性能 | T04 直查，压测后再议缓存 |
| R-T02-08 | 前端拿菜单当准入依据 | 前端准入按 `permissions[]` |
| **R-T02-09** | **迁移工具与 TP 8.1.4 兼容性未实测** | T03 先做 spick/冒烟再设计 DDL |
| **R-T02-10** | **生成列方案在 8.0.12 上的行为未实测** | T03 建表前用临时库验证 |

---

## 18. 与 T01 / T03 的衔接

**T01 提供、T02 复用**：envelope、`ApiException`/`ErrorCode`（`AUTH_*` 待加）、请求追踪、`provider.php` 绑定位置。

**T03 要接着做**：

1. 8 张表的 DDL 级设计（字段、索引、唯一、默认值、字符集）
2. 首批 `sys.*` / `auth.*` 权限码清单
3. 初始角色与 `super_admin` 初始化规则（含生成列唯一性实测）
4. 初始菜单树与超管菜单显式绑定方案
5. 迁移工具实测（版本、命令、目录扫描、回滚）
6. 种子数据与重复执行安全性（幂等）
7. MySQL 8.0.12 兼容性核对
8. 表级/字段级数据字典

---

## 19. 本轮不做什么

- 不写 PHP 类、不写 DDL、不执行 Migration
- 不选定 JWT 库
- 不做数据权限、组织架构、多租户
- 不做找回密码 / 注册流程
- 不恢复插件市场
- 不改 T01 已冻结的 `client.ts` / `ExceptionHandle.php`

---

## 变更记录

| 版本 | 说明 |
|---|---|
| v0.1 | 初稿：六实体、三边界、会话生命周期、11 项待裁决问题 |
| v0.2 | 落实 Q1–Q11；修正 C1–C4（唯一性归属、Session 终止字段、判定顺序、超管生效条件）；补充 C5–C8（用户名大小写、目录节点权限、审计与访问日志分离、迁移目录） |
| v0.2.1 | 新增 D-T02-16（路由访问类型）；按实测更正 D-T02-11（迁移目录） |
| v0.2.2 | 同步 T03 强制改密语义：`must_change_password`、门禁顺序、`/auth/change-password`、`AUTH_PASSWORD_CHANGE_REQUIRED`（D-T02-18） |
| v0.2.3 | 补全 D-T02-18：管理员重置密码也撤销全部会话（§8.5）；密码变更与会话撤销同一事务；澄清业务白名单与 `refresh_cookie` 的关系 |
| v0.2.4 | 补字段级清单（不覆盖历史终止记录）；明确 `password_changed_at` 仅记录用户本人改密时间；核对迁移目录三处一致 |
