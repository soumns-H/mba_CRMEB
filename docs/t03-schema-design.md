# T03 · 身份认证与授权数据库详细设计（v0.6 · 定稿）

| 项 | 值 |
|---|---|
| 版本 | **v0.6 · 定稿（复审通过）** |
| 上一版 | v0.5（复审：修改后通过，4 项待补） |
| 状态 | **设计定稿（内容冻结）**。实施状态：DDL / 依赖 / Seeder 已于批次 1 实施并验收，见 [batch1-acceptance-report.md](batch1-acceptance-report.md)；本文档设计内容不因实施而改写 |
| 上游 | T02 **v0.2.4** |
| 本轮范围 | 补齐并发失败边界（1213/1205）、重试期密码作废、ULID 首字符校验、生成列迁移约束 |

## v0.5 → v0.6 差异清单

| # | 级别 | 修改项 | v0.5 | v0.6 |
|---|---|---|---|---|
| **D26** | **P0** | 并发失败边界 | 只处理 1062，且要求"确认属于并发窗口" | **1062 不再判断冲突索引**；纳入 **1213 死锁**（同样重试）；**1205 锁等待超时**显式回滚且不重试；**1062 与 1213 共用一次重试额度** |
| **D27** | **P0** | 重试期密码 | 未定义 | 每次尝试独立维护候选密码；回滚即作废；**只有最终提交且确实创建了 admin 的那次**才允许输出 |
| **D28** | P1 | ULID 校验 | 只要求 26 位大写 Base32 | 增加**首字符 `0`–`7`**（128 bit 上界），并给出完整校验清单 |
| **D29** | P1 | 生成列迁移 | 只有普通建表模板 | 明确 `STORED` 生成列的迁移写法、`SHOW CREATE TABLE` 三项验证、失败即上报 |
| **D30** | P1 | ThinkORM 事务 | 未约束 | 单层顶层事务；死锁后计数归零再重试；T04 五项验收 |

## v0.4 → v0.5 差异清单

| # | 级别 | 修改项 | v0.4 | v0.5 |
|---|---|---|---|---|
| **D23** | **P0** | Seeder 写库方式 | `sys_permission`/`sys_menu` 用 `ON DUPLICATE KEY UPDATE` | **全面弃用 ODKU**；统一 `SELECT → 校验 → INSERT / UPDATE / 跳过`；结构冲突（如菜单 type 不符）直接抛错 |
| **D24** | **P0** | 1062 并发处理 | "回滚并重查一次"（只重查冲突行） | **回滚整个 Seeder 事务 → 新事务 → 从第一步重跑**；第二次仍冲突则报错退出；超管冲突并入同一流程 |
| **D25** | P1 | 终端检测 | 只提 `stream_isatty` | 明确 Windows 兼容、禁止 `posix_isatty()`、检测时机与失败处置 |

## v0.3 → v0.4 差异清单

| # | 级别 | 修改项 | v0.3 | v0.4 |
|---|---|---|---|---|
| **D16** | P1 | `CHAR(26)` 行为描述 | "数据库不做任何自动补齐"（错误） | 明确：写入短值会**右侧补空格**、读取默认**去尾空格**、超长严格模式报错；宽度是存储约束不是格式校验 |
| **D17** | P0 | 超管校验 | 只查 `is_super` | 增加 **`status=1`**；禁用即报错、不自动启用；并发撞唯一索引时**回滚后新事务重查** |
| **D18** | P0 | admin 已存在时的角色绑定 | §6.1"不改角色"与 §9.2"补齐绑定"冲突 | 统一为：**仅新建时绑定**；已存在但缺绑定 → **报错**，不自动补 |
| **D19** | P1 | 密码输出规则 | 未区分来源 | 随机密码输出一次；**环境变量密码不回显**；非交互终端则**创建前中止** |
| **D20** | P0 | Phinx 迁移写法 | "`change()` + 显式 `down()`"（后者会被忽略） | 统一用 **`up()` / `down()`**，禁用 `change()`；说明 Phinx 会忽略并存的 up/down |
| **D21** | P1 | 菜单字段归属 | 缺 `id`/`path`/`parent_id`；`type` 更新规则自相矛盾 | 补齐 13 字段归属；**`type` 不一致 → 报错**，不静默转换 |
| **D22** | P1 | 重复键识别 | "1062/23000 + 冲突键"过宽 | 只认 **driver code 1062**；先 SELECT 后 INSERT；并发冲突回滚重查；ODKU 的边界写明 |

## v0.2 → v0.3 差异清单

| # | 优先级 | 修改项 | v0.2 | v0.3 |
|---|---|---|---|---|
| **D9** | **P0** | Seeder 冲突处理 | 统一用 `INSERT IGNORE` | **禁用 `INSERT IGNORE`**；普通 `INSERT` + 仅识别 1062/23000 的预期幂等键，其他错误一律抛出并回滚 |
| **D10** | **P0** | 管理员密码与事务顺序 | 未规定输出与提交的先后 | 七步顺序：**提交成功后才输出**；输出失败不得建议重跑 Seeder；CSPRNG 需消除取模偏差；CLI 输出为一次性敏感凭据 |
| **D11** | **P0** | 强制改密期间的 Refresh | 只列三接口白名单 | 明确 **Refresh 可轮换但不解锁业务**；改密后撤销全部会话并清 Cookie |
| **D12** | **P1** | T02 语义同步 | 仅新增错误码 | T02 v0.2.2 已补：User 字段、门禁顺序、`/auth/change-password`、`AUTH_PASSWORD_CHANGE_REQUIRED`、D-T02-18 |
| **D13** | **P1** | 菜单字段归属 | `permission_code` 禁止覆盖 | 明确 `permission_code` 属**系统定义**（允许同步覆盖），`name/icon/sort/visible/status` 属运营配置（禁止覆盖） |
| **D14** | **P1** | 超管校验顺序 | 五条规则、无执行顺序 | 七步：事务 → 查全部超管 → 多于 1 个即退 → 首次创建 → 校验 → 确认是 super_admin → 不修复 |
| **D15** | **P1** | ULID 长度措辞 | "固定 26 位，不足不补空格" | 改为"应用层保证恰好 26 位且字符合法；DB 不做补齐或修正"，并说明 `CHAR` 定长语义 |

## v0.1 → v0.2 差异清单

| # | 优先级 | 修改项 | v0.1 | v0.2 |
|---|---|---|---|---|
| D1 | **P0** | Seeder 更新边界 | 统一 `ON DUPLICATE KEY UPDATE`，会覆盖运营配置 | 逐表定义「插入 / 可更新字段 / 禁止覆盖」，区分系统定义数据与运营数据 |
| D2 | **P0** | 超管初始化校验 | 仅"存在则更新 name/status" | 五项校验，不匹配即**报错退出**，禁止静默修复 |
| D3 | **P0** | 管理员密码初始化 | 读取或随机 + 打印一次 | 补齐「重复执行不重置」「只走 CLI 输出」「首次强制改密」三组规则；新增 `must_change_password` 字段 |
| D4 | **P0** | ULID 规范 | `CHAR(26)` + 默认 utf8mb4 排序规则 | `CHAR(26) ascii / ascii_bin`，大写 Crockford Base32，26 位固定；删除"按时间分片"的错误说法 |
| D5 | **P1** | Session 空闲过期 | 只列字段 | 补齐初始化、仅 Refresh 更新、`NULL` 视为无效会话三条规则 |
| D6 | **P1** | Token Hash 字符集 | `CHAR(64)` 未指定 | `ascii / ascii_bin` + 小写十六进制；注明跨列唯一性的边界 |
| D7 | **P1** | 数据字典统计 | user 10 / role 9 / perm 6 / menu 12 / session 17 | **user 11 / role 10 / perm 7 / menu 13 / session 16**，逐表核对到列 |
| D8 | **P1** | 迁移可逆性表述 | "回滚逆序执行（change() 自动反向）" | 明确 `change()` 只对可逆操作自动反向；本批 8 个 `createTable` 可逆，但**回滚会丢数据**，且种子不在回滚范围 |

---

## 1. 表清单

| # | 表 | 领域 | 说明 | 字段数 |
|---|---|---|---|---|
| 1 | `sys_user` | 系统管理 | 用户 | **11** |
| 2 | `sys_role` | 系统管理 | 角色（含超管标记） | **10** |
| 3 | `sys_permission` | 系统管理 | 权限字典 | **7** |
| 4 | `sys_menu` | 系统管理 | 菜单树 | **13** |
| 5 | `sys_user_role` | 系统管理 | 用户↔角色 | 3 |
| 6 | `sys_role_permission` | 系统管理 | 角色↔权限 | 3 |
| 7 | `sys_role_menu` | 系统管理 | 角色↔菜单 | 3 |
| 8 | `auth_session` | 认证 | 登录会话 | **16** |

---

## 2. 通用约定

| 项 | 约定 |
|---|---|
| 引擎 | `InnoDB` |
| 字符集 | 表级 `utf8mb4` / `utf8mb4_unicode_ci` |
| **标识类列** | ULID / Token Hash 等**机器标识**用 `ascii` / `ascii_bin`，见 §3.8 |
| 主键 | `BIGINT UNSIGNED AUTO_INCREMENT`（会话表用 `CHAR(26)` ULID） |
| 时间 | `created_at` / `updated_at` 用 DB 默认值；业务时间由应用写入 |
| 布尔 | `TINYINT UNSIGNED` 0/1 |
| 状态 | 取值校验在应用层（8.0.12 不强制 CHECK） |
| 外键 | **不建**，一致性由应用层负责 |
| 软删 | **不设** `deleted_at`（Q4） |
| 索引命名 | `uk_*` / `idx_*` |
| 注释 | 每表每列必须有 `COMMENT` |

---

## 3. 表设计

### 3.1 `sys_user`（11 字段）

| 字段 | 类型 | 空 | 默认 | 说明 |
|---|---|---|---|---|
| `id` | bigint unsigned | 否 | auto | 主键 |
| `username` | varchar(64) | 否 | — | ASCII 小写 3–64 |
| `password_hash` | varchar(255) | 否 | — | Argon2id |
| `nickname` | varchar(64) | 否 | `''` | 展示名 |
| `email` | varchar(128) | 否 | `''` | 不唯一 |
| `status` | tinyint unsigned | 否 | 1 | 1 启用 / 0 禁用 |
| **`must_change_password`** | tinyint unsigned | 否 | 0 | **1=必须改密（首次登录/管理员重置后）** |
| `last_login_at` | datetime | 是 | NULL | |
| `password_changed_at` | datetime | 是 | NULL | 用户本人最近成功完成密码修改的时间；**管理员重置不更新** |
| `created_at` | datetime | 否 | CURRENT_TIMESTAMP | |
| `updated_at` | datetime | 否 | CURRENT_TIMESTAMP ON UPDATE | |

```sql
CREATE TABLE `sys_user` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `username`             VARCHAR(64)  NOT NULL                COMMENT '登录名（ASCII 小写 3-64）',
  `password_hash`        VARCHAR(255) NOT NULL                COMMENT 'Argon2id 哈希',
  `nickname`             VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '展示名',
  `email`                VARCHAR(128) NOT NULL DEFAULT ''     COMMENT '联系邮箱（不唯一）',
  `status`               TINYINT UNSIGNED NOT NULL DEFAULT 1  COMMENT '1=启用 0=禁用',
  `must_change_password` TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=下次登录必须改密',
  `last_login_at`        DATETIME     NULL DEFAULT NULL       COMMENT '最近登录成功时间',
  `password_changed_at`  DATETIME     NULL DEFAULT NULL       COMMENT '用户本人最近成功完成密码修改的时间（管理员重置不更新）',
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统用户';
```

**为什么单独加 `must_change_password`（Q13 附加要求）**

`password_changed_at IS NULL` 也能表达"从未改密"，但它是**时间语义**，不该同时承担"是否强制改密"这个**状态语义**。两者分离后：

- 认证流程只需读一个布尔位，不需要推算时间；
- 管理员重置密码时可以置 1，而不必伪造 `password_changed_at`；
- 前端 `/auth/me` 直接拿到该标记，跳转改密页。

### 3.2 `sys_role`（10 字段）

| 字段 | 类型 | 空 | 默认 | 说明 |
|---|---|---|---|---|
| `id` | bigint unsigned | 否 | auto | |
| `code` | varchar(64) | 否 | — | 唯一 |
| `name` | varchar(64) | 否 | — | |
| `is_super` | tinyint unsigned | 否 | 0 | |
| `super_uniq` | tinyint（生成列 STORED） | 是 | — | 超管唯一辅助 |
| `status` | tinyint unsigned | 否 | 1 | |
| `sort` | int | 否 | 0 | |
| `remark` | varchar(255) | 否 | `''` | |
| `created_at` / `updated_at` | datetime | 否 | 见 §2 | |

```sql
CREATE TABLE `sys_role` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `code`       VARCHAR(64)  NOT NULL                COMMENT '角色标识（代码引用）',
  `name`       VARCHAR(64)  NOT NULL                COMMENT '角色名称',
  `is_super`   TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=超管 0=普通',
  `super_uniq` TINYINT GENERATED ALWAYS AS (IF(`is_super` = 1, 1, NULL)) STORED COMMENT '超管全局唯一辅助列',
  `status`     TINYINT UNSIGNED NOT NULL DEFAULT 1  COMMENT '1=启用 0=禁用',
  `sort`       INT NOT NULL DEFAULT 0               COMMENT '排序',
  `remark`     VARCHAR(255) NOT NULL DEFAULT ''     COMMENT '备注',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  UNIQUE KEY `uk_super` (`super_uniq`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统角色';
```

### 3.3 `sys_permission`（7 字段）

```sql
CREATE TABLE `sys_permission` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `code`          VARCHAR(128) NOT NULL                COMMENT '权限码 module.resource.action',
  `name`          VARCHAR(64)  NOT NULL                COMMENT '权限名称',
  `module`        VARCHAR(32)  NOT NULL                COMMENT '归属模块',
  `is_deprecated` TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '1=已废弃',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_module` (`module`),
  KEY `idx_deprecated` (`is_deprecated`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='权限字典';
```

### 3.4 `sys_menu`（13 字段）

```sql
CREATE TABLE `sys_menu` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
  `parent_id`       BIGINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '父级ID，0=根',
  `type`            VARCHAR(16)  NOT NULL               COMMENT 'directory|menu',
  `name`            VARCHAR(64)  NOT NULL               COMMENT '标题',
  `path`            VARCHAR(128) NOT NULL               COMMENT '前端路由路径',
  `component`       VARCHAR(128) NOT NULL DEFAULT ''    COMMENT '前端组件标识',
  `icon`            VARCHAR(64)  NOT NULL DEFAULT ''    COMMENT '图标',
  `sort`            INT NOT NULL DEFAULT 0              COMMENT '排序',
  `permission_code` VARCHAR(128) NULL DEFAULT NULL      COMMENT '可见性过滤用，不参与API授权',
  `status`          TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=启用（参与下发）0=停用',
  `visible`         TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=导航展示 0=隐藏',
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_path` (`path`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜单';
```

### 3.5 / 3.6 / 3.7 绑定表（各 3 字段）

```sql
CREATE TABLE `sys_user_role` (
  `user_id`    BIGINT UNSIGNED NOT NULL COMMENT '用户ID',
  `role_id`    BIGINT UNSIGNED NOT NULL COMMENT '角色ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`user_id`, `role_id`),
  KEY `idx_role` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户-角色';

CREATE TABLE `sys_role_permission` (
  `role_id`       BIGINT UNSIGNED NOT NULL COMMENT '角色ID',
  `permission_id` BIGINT UNSIGNED NOT NULL COMMENT '权限ID',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`role_id`, `permission_id`),
  KEY `idx_permission` (`permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='角色-权限';

CREATE TABLE `sys_role_menu` (
  `role_id`    BIGINT UNSIGNED NOT NULL COMMENT '角色ID',
  `menu_id`    BIGINT UNSIGNED NOT NULL COMMENT '菜单ID',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`role_id`, `menu_id`),
  KEY `idx_menu` (`menu_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='角色-菜单';
```

### 3.8 `auth_session`（16 字段）

| 字段 | 类型 | 空 | 默认 | 说明 |
|---|---|---|---|---|
| `id` | char(26) **ascii/ascii_bin** | 否 | — | ULID（大写 Crockford Base32） |
| `user_id` | bigint unsigned | 否 | — | |
| `current_token_hash` | char(64) **ascii/ascii_bin** | 否 | — | 小写十六进制 SHA-256 |
| `prev_token_hash` | char(64) **ascii/ascii_bin** | 是 | NULL | 同上 |
| `rotated_at` | datetime | 是 | NULL | |
| `grace_used` | tinyint unsigned | 否 | 0 | |
| `last_seen_at` | datetime | **否** | — | 登录成功时间；仅 Refresh 更新 |
| `absolute_expires_at` | datetime | 否 | — | 登录 + 8h |
| `status` | varchar(16) | 否 | `active` | active/revoked/expired |
| `end_reason` | varchar(32) | 是 | NULL | 9 种 |
| `ended_at` | datetime | 是 | NULL | |
| `login_ip` | varchar(45) | 否 | `''` | 兼容 IPv6 |
| `user_agent` | varchar(255) | 否 | `''` | |
| `device_label` | varchar(64) | 否 | `''` | |
| `created_at` / `updated_at` | datetime | 否 | 见 §2 | |

```sql
CREATE TABLE `auth_session` (
  `id`                  CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                        COMMENT '会话ID（26位大写Crockford Base32 ULID，即JWT sid）',
  `user_id`             BIGINT UNSIGNED NOT NULL             COMMENT '用户ID',
  `current_token_hash`  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                        COMMENT '当前Refresh摘要（小写hex SHA-256）',
  `prev_token_hash`     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
                        COMMENT '上一代摘要（宽限重放识别）',
  `rotated_at`          DATETIME     NULL DEFAULT NULL       COMMENT '上次轮换时间',
  `grace_used`          TINYINT UNSIGNED NOT NULL DEFAULT 0  COMMENT '本代宽限是否已用',
  `last_seen_at`        DATETIME     NOT NULL                COMMENT '最近Refresh成功时间（登录时初始化）',
  `absolute_expires_at` DATETIME     NOT NULL                COMMENT '绝对过期（登录+8h）',
  `status`              VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active|revoked|expired',
  `end_reason`          VARCHAR(32)  NULL DEFAULT NULL       COMMENT '终止原因（9种）',
  `ended_at`            DATETIME     NULL DEFAULT NULL       COMMENT '终止时刻',
  `login_ip`            VARCHAR(45)  NOT NULL DEFAULT ''     COMMENT '登录IP',
  `user_agent`          VARCHAR(255) NOT NULL DEFAULT ''     COMMENT 'UA',
  `device_label`        VARCHAR(64)  NOT NULL DEFAULT ''     COMMENT '设备标识',
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_current_token` (`current_token_hash`),
  UNIQUE KEY `uk_prev_token` (`prev_token_hash`),
  KEY `idx_user_status` (`user_id`, `status`),
  KEY `idx_user_seen` (`user_id`, `last_seen_at`),
  KEY `idx_absolute_expires` (`absolute_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='登录会话';
```

#### 3.8.1 ULID 规范（D4）

| 项 | 规定 |
|---|---|
| 字符集 | **`ascii` / `ascii_bin`**——不依赖表级 `utf8mb4_unicode_ci` 的大小写不敏感比较 |
| 字段宽度 | `CHAR(26)`：数据库只保证**宽度是 26 个字符**，**不代表会验证 ULID 格式或长度是否正好 26** |
| 写入 | **应用层必须先验证恰好 26 个字符**，不足 26 位不得写入（数据库不会替你拒绝） |
| 字母表 | **大写 Crockford Base32**：`0-9` + `A-Z` 去掉 `I` `L` `O` `U` |
| **首字符** | **必须是 `0`–`7`**（D28）——ULID 是 128 bit，26 位 Base32 可表达 130 bit，首字符超过 7 即溢出 |
| 大小写 | **只允许大写**；应用层写入前校验，出现小写或非法字符即抛错 |
| 空格 | **应用层拒绝任何空格**，不依赖数据库的补齐/去尾空格行为（语义见下） |
| 生成 | T04 制定实现规范（含时间戳合法区间、随机部分熵要求）；可基于 `random_bytes`，不引第三方库 |
| 唯一性 | 由主键保证；应用层不做重复预检 |

**MySQL `CHAR` 的真实行为（D16 更正）**

v0.3 写"数据库不做任何自动补齐"是**错的**。`CHAR(N)` 的实际语义是：

| 环节 | 行为 |
|---|---|
| 写入短于 26 的值 | 数据库**右侧补空格**到 26 位（除非 `NO PAD` 排序规则，`ascii_bin` 不是） |
| 读取 | 默认**去掉尾部补齐的空格**返回（受 `PAD_CHAR_TO_FULL_LENGTH` SQL 模式影响） |
| 写入超长值 | 严格模式下报错，非严格模式截断 |

因此正确的工程表述是：

> **字段宽度 26 是存储约束，不是格式校验。** 应用层必须自己保证"恰好 26 位、全大写、无空格、字符集合法"；数据库的补空格与去尾空格是存储层的物理行为，**既不能被当作自动修复，也不能被依赖为输入校验**。

这也是为什么应用层校验必须在写入前完成：一旦允许 25 位值进入，数据库补一个空格后，主键里就出现了一个"看起来是 25 位、实际 26 位"的 ID，而读取时尾部空格被剥离，排查会非常困难。

**ULID 合法性校验清单（D28，T04 实现）**

```text
1. 长度 == 26
2. 首字符 ∈ [0-7]                  ← 128 bit 上界，防止溢出
3. 其余 25 位 ∈ 大写 Crockford Base32（0-9 A-Z，不含 I L O U）
4. 不含小写字母、空格、连字符及任何其他字符
5. 任一不满足 → 抛错，不写库
```

> 只校验"26 位大写 Base32"是不够的：`Z` 开头的 26 位串同样"看起来合法"，但它对应的时间戳超出 128 bit 范围，属于非法 ULID。

**为什么不用默认排序规则**：ULID 是机器标识，`utf8mb4_unicode_ci` 会把 `a` 和 `A` 判等，等于允许两个"看起来不同"的 ULID 互相冲突；`ascii_bin` 是逐字节比较，语义精确。

**修正一个错误说法**：v0.1 写"能按时间分片"是不准确的。ULID 具备**时间有序**特征，能改善按时间顺序写入时的索引局部性，但**不等于**自动实现数据库分片——分片是部署层设计，本项目不做。

#### 3.8.2 Token Hash 规范（D6）

| 项 | 规定 |
|---|---|
| 字符集 | `ascii` / `ascii_bin` |
| 长度 | 固定 64（SHA-256 十六进制） |
| 大小写 | **只允许小写十六进制** |
| 内容 | 只存摘要，绝不存 Refresh 明文 |

**跨列唯一性的边界**（评审指出）：`uk_current_token` 与 `uk_prev_token` 两个独立唯一索引只保证**各自列内**不重复，**不保证** A 会话的 `current` 与 B 会话的 `prev` 不相等。由于 Refresh Token 是 ≥256-bit CSPRNG，碰撞概率可忽略；**不为此增加跨列约束结构**（如合并列 + 触发器），避免过度设计。

#### 3.8.3 空闲过期语义（D5）

| 规则 | 内容 |
|---|---|
| 初始化 | 创建会话时 `last_seen_at` **必须**写入登录成功时间，**不允许 NULL**（DDL 已改为 `NOT NULL`） |
| 更新时机 | **只有 Refresh 成功**才更新；Access Token 的普通请求**不刷新**空闲期限 |
| 空闲判定 | `now() - last_seen_at > 30min` ⇒ 过期，终止原因 `idle_timeout` |
| 绝对判定 | `now() > absolute_expires_at` ⇒ 过期，`absolute_timeout` |
| 判定顺序 | 先绝对、后空闲（绝对到期优先归因） |
| 遗留数据 | 若因历史原因出现 `last_seen_at IS NULL`，**一律视为无效会话并拒绝**，不做"未过期"的宽容处理 |

> 这三条是表结构（`NOT NULL` + 索引）与 T02 认证语义的衔接点，T04 实现必须照此执行。

---

## 4. 首批权限码（20 个）

### 4.1 `sys.*`（18）

| code | 名称 |
|---|---|
| `sys.user.read` | 查看用户 |
| `sys.user.create` | 创建用户 |
| `sys.user.update` | 编辑用户 |
| `sys.user.disable` | 禁用/启用用户 |
| `sys.user.assign_role` | 分配角色 |
| `sys.role.read` | 查看角色 |
| `sys.role.create` | 创建角色 |
| `sys.role.update` | 编辑角色 |
| `sys.role.delete` | 删除角色 |
| `sys.role.bind_permission` | 绑定权限 |
| `sys.role.bind_menu` | 绑定菜单 |
| `sys.permission.read` | 查看权限清单 |
| `sys.menu.read` | 查看菜单 |
| `sys.menu.create` | 创建菜单 |
| `sys.menu.update` | 编辑菜单 |
| `sys.menu.delete` | 删除菜单 |
| `sys.session.read` | 查看他人会话 |
| `sys.session.revoke` | 强制下线他人会话 |

### 4.2 `auth.*`（2，预留）

`auth.session.read` / `auth.session.revoke` —— 供未来的自助管理页使用；`/auth/me`、`/auth/logout` 按 D-T02-16 走 `authenticated`，**不声明**权限码。

全部符合 `/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2}$/`，无通配符、无继承。

---

## 5. 初始角色与 `super_admin` 初始化校验

### 5.1 内置角色

| code | name | is_super | status | 性质 |
|---|---|---|---|---|
| `super_admin` | 超级管理员 | 1 | 1 | **内置**：不可删、不可改 `is_super` |
| `ops` | 运维 | 0 | 1 | **示例**：仅首次创建，之后完全交给人工 |

### 5.2 校验执行顺序（D14 + D17：七步，含 status 与并发重试）

```text
1. 开启事务
2. 查询库中全部 is_super=1 的角色（不管 code 是什么）
3. 若超过 1 个 → 立即报错退出（说明库已处于异常状态）
4. 若 0 个 且 super_admin 不存在 → 允许首次创建（插入 is_super=1、status=1）
5. 若已存在 super_admin → 必须同时满足：
     is_super = 1
     status   = 1        ← D17 新增，缺一即失败
6. 最终确认唯一的超管角色就是 super_admin（code 必须匹配）
7. 任何一步不匹配 → 报错退出；严禁自动修复
   （不得自动把 status 改回 1，也不得自动改 is_super）
```

**为什么校验 `status`**：`status=0` 的超管角色在运行时**不赋予任何超管能力**（T02 §3.3 规则 2）。若 Seeder 只看 `is_super`，就会出现"库里有一个被禁用的超管、系统实际上没有有效超管"的静默状态——初始化工具必须把这个状态报出来，而不是当成正常。

**并发初始化**：两个进程同时执行 Seeder 时，第二个可能撞上 `uk_super` 唯一索引（1062）。

处理方式**不单独定义**，统一走 §9.4 的整批重试流程：回滚整个 Seeder 事务 → 新事务 → **从第一步重新执行** → 第二次仍冲突则报错退出。

**不能在原事务里直接重查**：原事务的快照看不到并发事务已提交的行，会得出错误结论。

错误信息示例：

```text
[seed] 超管校验失败：库中存在 2 个 is_super=1 的角色（super_admin、ops）。
       超管必须唯一，请人工确认后修正，Seeder 不会自动修改。

[seed] 超管校验失败：super_admin 的 status=0（已被禁用）。
       系统当前没有有效的超管角色，请人工启用后重试，Seeder 不会自动修改。
```

### 5.3 为什么不允许 Seeder 修

Seeder 是**初始化工具**，不是**修复工具**。它能改超管，就意味着一个误执行可以把任意角色提权为超管——这是安全工具的经典失效模式。

---

## 6. 初始管理员账号与强制改密（D3）

### 6.1 创建规则（D18：管理员与角色绑定的一致性）

| 场景 | 行为 |
|---|---|
| `admin` 不存在 | 读取 `SEED_ADMIN_PASSWORD`；未设置则**生成随机密码**；创建用户（`must_change_password=1`），并在**同一事务内**绑定 `super_admin` |
| `admin` 已存在，且 `admin ↔ super_admin` **绑定存在** | **什么都不做**：不重置密码、不改状态、不改绑定、不改 `must_change_password` |
| `admin` 已存在，但该绑定**缺失** | **报错退出**，提示人工处理；**不自动补绑定** |

**为什么缺失绑定不自动补**：v0.3 里 §6.1 说"不改角色"、§9.2 又说"绑定缺失则补齐"，两条规则直接冲突——结果是重复执行 Seeder 会给已存在的管理员**重新加回超管角色**。管理员可能被人为降权过，Seeder 补回绑定等于把一次安全裁决覆盖掉。

初始化工具只保证"我创建的用户带着正确绑定"；对已存在的用户，它的职责是**校验并报告**，不是修复。

错误信息示例：

```text
[seed] 管理员校验失败：用户 admin 已存在，但缺少 super_admin 角色绑定。
       可能已被人工调整，请确认后手工修复，Seeder 不会自动补绑定。
```

### 6.2 执行顺序（D3 修订：条件分支 + 先提交、后输出）

密码输出与事务提交顺序必须固定，否则会出现"密码已展示但用户没建成"或"用户建成了但密码没拿到"。

**必须按分支执行，不能走无条件直线流程**：

```text
1. 开启 Seeder 总事务

2. 检查 admin 是否存在

3. 【分支 A】admin 已存在：
   a. 检查 admin ↔ super_admin 绑定是否完整
   b. 绑定完整 → 不创建、不改动、**不生成密码**、不输出
   c. 绑定缺失 → 报错，回滚整个事务
   d. 本分支任何情况下都不得输出密码

4. 【分支 B】admin 不存在：
   a. 检查密码来源（SEED_ADMIN_PASSWORD 或随机）
   b. 若为随机 → 先确认 stdout 是交互终端（§6.3），否则中止
   c. 生成候选密码，计算 Argon2id 哈希
   d. 创建用户，must_change_password = 1
   e. **在同一事务内**绑定 super_admin
   f. 标记"本次尝试确实创建了 admin"

5. 完成其他种子步骤

6. 提交整个 Seeder 事务

7. 只有同时满足以下两个条件，才允许输出初始密码：
   - 事务提交成功
   - **本次事务确实创建了 admin**
   否则不输出

8. 若第 7 步输出失败：
   明确提示"管理员已创建，初始密码无法再次获取，
   请走管理员密码重置流程"，而不是建议重跑 Seeder
```

> v0.6 原文是"检查状态 → 生成密码 → 写入 → 提交"的直线流程，隐含了"总会创建 admin"的假设，容易被实施人员忽略 §6.1 的分支规则；本版改为显式分支。
> 分支 B 的 `f` 与第 7 条共同支撑 D27：**重试后若 admin 已存在，第一次尝试生成的密码必须作废，不得输出**（§9.4.1）。

**两个安全要求**

| 项 | 规定 |
|---|---|
| 随机密码生成 | 使用 **CSPRNG**；字符选择采用 **拒绝采样或随机索引取模消除偏差**，不得直接 `random_int(0, len-1)` 以外的方式做简单取模映射，避免字符分布不均 |
| CLI 输出性质 | 这是一次性敏感凭据展示：**不得默认进入应用日志、不得被普通日志采集系统收录**；输出去向只能是当前终端的 stdout |

### 6.3 密码输出规则（D19：区分密码来源）

两种密码来源的输出去向**不同**，不能一概而论：

| 密码来源 | CLI 是否输出明文 | 说明 |
|---|---|---|
| **CSPRNG 随机生成**（未配置 `SEED_ADMIN_PASSWORD`） | ✅ 输出一次（仅本次创建成功后） | 不输出就等于永远丢失 |
| **`SEED_ADMIN_PASSWORD` 提供** | ❌ **不输出** | 提示"密码由外部配置提供，请从配置来源获取"；避免把运维已掌握的秘密再打一遍到终端/日志 |
| `admin` 已存在 | ❌ 不输出、不重置 | 见 §6.1 |

**通用禁止项（两种来源都适用）**

| 要求 | 规定 |
|---|---|
| 应用日志 | ❌ 不写 |
| Seeder 执行日志 | ❌ 不写 |
| 数据库 | ❌ 不存明文（只存哈希） |
| 项目文件 | ❌ 不写 |
| 哈希 | ❌ 不以任何形式回显 |

**输出前的终端检查（D19 新增，D25 补充 Windows 兼容）**

需要生成随机密码时，Seeder 必须先确认 stdout 是交互式终端。

**实现约束（D25）**

| 项 | 规定 |
|---|---|
| 检测函数 | `stream_isatty(STDOUT)`——PHP 跨平台函数，**Windows 下同样有效** |
| 禁止用法 | **不得**使用 POSIX 专用的 `posix_isatty()`；本项目开发环境是 Windows，该函数不可用 |
| 检测时机 | **在生成随机密码与创建管理员之前**；不能在账号写入之后才判断 |
| 检测失败 | 中止随机密码初始化，提示改用 `SEED_ADMIN_PASSWORD` |
| 检测通过 | 仍需遵守"提交成功后才输出"（§6.2）与"输出失败提示走重置流程" |
| 环境变量密码 | 无论终端是否交互，都**不输出明文** |

被重定向/非交互时的提示：

```text
→ 在创建账号之前中止，提示：
   "无法安全展示随机密码，请通过 SEED_ADMIN_PASSWORD 提供初始密码后重试。"
```

**不允许**"先建账号、密码之后再说"。那样只会产出一个人人都不知道密码的管理员，最终仍要走人工重置。

随机密码长度 ≥ 16，字符集覆盖大小写字母、数字与符号。

### 6.4 首次登录强制改密

- 登录成功响应中返回 `must_change_password`（`/auth/me` 同样返回）
- `must_change_password=1` 时只放行三个接口：`POST /auth/change-password`、`POST /auth/logout`、`GET /auth/me`；其他接口返回 **403 `AUTH_PASSWORD_CHANGE_REQUIRED`**（错误码已由 T02 v0.2.4 收录，Q17 通过）
- 改密成功后置 `must_change_password=0`、`password_changed_at=now()`，并按 T02 D8 **撤销该用户全部会话（含当前）**，清除 Refresh Cookie，要求用新密码重新登录

### 6.5 强制改密期间的 Refresh（P0 补充）

Access 只有 15 分钟。若禁止 Refresh，用户打开改密页后会被卡死；若放行一切，Refresh 又成了绕过门禁的入口。规定：

| 规则 | 内容 |
|---|---|
| 允许 `refresh_cookie` | ✅ 强制改密期间仍可轮换 Refresh（否则 15 分钟后无法继续操作） |
| 不解锁业务接口 | Refresh 成功**不改变** `must_change_password`，业务接口继续 403 |
| 不解除门禁 | Refresh 只换 Access，不视为"已完成改密" |
| 改密后 | 撤销全部会话 + 清 Cookie，强制重新登录 |

> 这段是 T02 v0.2.4 §5.2 的同一条规则在数据库/实现侧的具体化，两处必须一致。

---

## 7. 初始菜单与超管绑定

```text
系统管理            directory  /system             （permission_code = NULL）
├── 用户管理        menu       /system/users       sys.user.read
├── 角色管理        menu       /system/roles       sys.role.read
├── 菜单管理        menu       /system/menus       sys.menu.read
└── 权限清单        menu       /system/permissions sys.permission.read
```

- 超管**显式绑定**全部 5 条（`sys_role_menu`），不依赖"超管自动拥有菜单"
- 新增菜单时必须同步维护超管绑定（写入实施检查清单）

---

## 8. 迁移方案

### 8.1 工具实测结论（隔离副本，已清理）

| 项 | 结果 |
|---|---|
| 包 | `topthink/think-migration` **v3.1.1** |
| 与 TP 8.1.4 | 安装无冲突，`composer audit` 干净 |
| 命令 | `migrate:create/run/status/rollback`、`seed:create/run` 可用 |
| 目录 | **`backend/database/migrations/`**（`Creator.php:60` 硬编码） |
| 8.0.12 执行 | 建表 → `migrations` 记录 → `rollback` 删表，链路通过 |

### 8.2 迁移文件与顺序

| 序 | 文件（示意） | 内容 |
|---|---|---|
| 1 | `create_sys_user` | `sys_user` |
| 2 | `create_sys_role` | `sys_role` |
| 3 | `create_sys_permission` | `sys_permission` |
| 4 | `create_sys_menu` | `sys_menu` |
| 5 | `create_sys_user_role` | 绑定表 |
| 6 | `create_sys_role_permission` | 绑定表 |
| 7 | `create_sys_role_menu` | 绑定表 |
| 8 | `create_auth_session` | 会话表 |

### 8.3 迁移写法：统一用 `up()` / `down()`（D20 更正）

v0.3 写"每个迁移必须显式提供 `down()`，即使 `change()` 能自动反向"——**这条与 Phinx 的实际规则冲突**：

> 当迁移类存在 `change()` 方法时，Phinx 会**忽略 `up()` 与 `down()`**。

也就是说"同时写 `change()` 和 `down()`"并不能让回滚更明确，`down()` 根本不会被执行。

**本项目的选择：方案 B —— 只写 `up()` / `down()`，不用 `change()`。**

理由：

1. 本项目 DDL 含**生成列、列级字符集、唯一索引、表注释**等 MySQL 专有定义，自动反向的覆盖面不可控；
2. 回滚行为必须**显式可读**，评审时能看到"回滚就是 drop 哪张表"；
3. 避免"以为写了 down()、其实被忽略"的隐性失效。

**模板**

```php
use think\migration\Migrator;

class CreateSysUser extends Migrator
{
    public function up(): void
    {
        $this->table('sys_user', [...])->addColumn(...)->create();
    }

    public function down(): void
    {
        $this->table('sys_user')->drop();
    }
}
```

**边界说明**

| 项 | 说明 |
|---|---|
| 本批 8 个迁移 | 全部是建表，`down()` 即 `drop()` |
| **回滚的代价** | 回滚 = **删表 + 数据全丢**，不是"撤销结构变更并保留数据" |
| 种子 | **不在** `migrate:rollback` 范围内；种子回滚需单独脚本（本阶段不做） |
| 禁止写法 | 迁移中不得对业务数据做不可逆变换；不得用 `change()` |
| 一致性检查 | 实施评审时逐个确认：每个迁移类**只有** `up()/down()`，没有 `change()` |

#### 8.3.1 生成列的迁移实现约束（D29）

`sys_role.super_uniq` 是 `STORED` 生成列 + 唯一索引。**Phinx 的 Table API 是否支持生成列，需以实测为准**，不能假定：

**实现优先级（D29）**

| 优先级 | 做法 | 说明 |
|---|---|---|
| **1** | Phinx Table API 能**一次性**准确表达完整结构 | 最省事，但需实测确认支持生成列 |
| **2** | `up()` 中执行**一条完整的原生 `CREATE TABLE sys_role`** | 生成列、列级字符集、唯一索引一次成型 |
| **3** | **不采用**"先建普通表、再 `ALTER TABLE` 加生成列"的两段式 | MySQL DDL 有**隐式提交**，第一步成功、第二步失败会留下**不完整的表**，无法靠事务撤销 |

**若确实只能两段式**（优先级 3 的例外），必须增加以下保护——**不得无条件 `DROP TABLE`**：

```text
a. 迁移开始前检测：SHOW TABLES LIKE 'sys_role'
   ├─ 不存在           → 继续
   ├─ 存在且结构完整   → 说明已初始化，按"表已存在"处理并跳过，不重建
   └─ 存在但结构不完整 → **立即停止并上报**，不得自动删除
                          （可能是人工数据、可能是上次失败残留，必须由人确认）

b. 第二步（ALTER 加生成列）失败时：
   ├─ 允许清理**本次运行中自己创建**的那张不完整表
   │   （需在 a 步记录"本次确实新建"，否则禁止 DROP）
   └─ 清理后重新抛出，不得静默继续

c. 迁移报错后人工检查：SHOW TABLES LIKE 'sys_role' + SHOW CREATE TABLE sys_role
d. 实施报告记录该退化路径、检测结果与清理动作
```

> 删除 `DROP TABLE IF EXISTS sys_role` 的理由：它会把"表已存在且含数据"与"上次失败残留"一视同仁地删掉。迁移工具**没有资格**判断一张已有数据的表是否可以丢弃。

**其余约束**

| 约束 | 内容 |
|---|---|
| down() | 显式 `drop()` 该表，不依赖自动反向 |
| 验证 | 建表后 `SHOW CREATE TABLE sys_role`，逐项确认：① 生成列表达式为 `IF(is_super = 1, 1, NULL)`；② 属性为 `STORED`；③ 唯一索引 `uk_super(super_uniq)` 存在 |
| 失败处理 | 三种写法都无法在 8.0.12 上得到上述结构 → **停下上报**，不换迁移工具、不改表结构 |
| 文档留痕 | 实施报告需贴出 `SHOW CREATE TABLE sys_role` 的原文 |

> 这一条与 §10.2 的"生成列唯一性 6/6 实测"互补：那次验证的是**行为**，这里要求的是**可被迁移工具稳定重建**。

### 8.4 命令

```bash
php think migrate:create CreateSysUser
php think migrate:run
php think migrate:status
php think migrate:rollback
```

### 8.5 依赖变更（需实施阶段单独批准）

```json
"topthink/think-migration": "^3.1"
```

---

## 9. 种子策略：系统定义数据 vs 运营数据（D1）

### 9.1 核心原则

> **幂等 ≠ 反复覆盖。** Seeder 只负责"把缺失的系统基础数据补齐"，**不负责**把数据库恢复成出厂状态。

| 数据类别 | 例子 | 重复执行 Seeder 时 |
|---|---|---|
| **系统定义数据** | 权限码、基础菜单的结构字段、内置角色身份 | 可补齐、可更新**系统定义字段** |
| **运营数据** | 角色启停、菜单名称/排序/可见性、绑定关系、管理员信息、密码 | **绝不覆盖** |

### 9.2 逐表规则

| 表 | 幂等键 | 不存在 | 已存在时可更新 | **禁止覆盖** | 冲突处理 |
|---|---|---|---|---|---|
| `sys_permission` | `code` | 插入 | `name`、`module`（系统定义） | `is_deprecated`（由 `perm:sync` 管） | — |
| `sys_menu` | `path` | 插入 | `component`、`permission_code`（系统定义） | `name`、`icon`、`sort`、`visible`、`status`、`parent_id`（运营配置） | **同 `path` 但 `type` 不同 → 报错退出**（结构性冲突，不自动改类型） |
| `sys_role`（`super_admin`） | `code` | 插入 | **无**（只做 §5.2 校验） | `name`、`status`、`is_super` | 校验失败 → 报错退出 |
| `sys_role`（`ops`） | `code` | 插入 | **无** | 全部字段 | — |
| `sys_user`（`admin`） | `username` | 插入（含密码 + `must_change_password=1`）**并绑定角色** | **无** | `password_hash`、`status`、`must_change_password` 等全部 | 已存在但缺绑定 → **报错**（§6.1） |
| `sys_user_role` | `(user_id, role_id)` | **仅当本次新建 admin 时**插入 `admin↔super_admin` | 无 | **不删除**人工绑定；**不自动补**缺失绑定 | 缺绑定 → 报错（§6.1） |
| `sys_role_permission` | `(role_id, permission_id)` | 补齐 `super_admin ↔ 全部 sys.*` | 无 | **不删除**人工绑定 | — |
| `sys_role_menu` | `(role_id, menu_id)` | 补齐 `super_admin ↔ 5 条基础菜单` | 无 | **不删除**人工绑定 | — |

**`sys_menu` 13 个字段的完整归属（D21 补齐）**

| 字段 | 归属 | Seeder 行为 | 理由 |
|---|---|---|---|
| `id` | 系统标识 | 不写、不覆盖 | 由数据库生成 |
| `path` | **系统身份标识** | 作为幂等键查找；**不更新** | 路径变更应走明确的迁移，而不是 Seeder 静默改；改路径会导致前端路由失配 |
| `parent_id` | **运营配置** | 不覆盖 | 管理员可调整菜单层级 |
| `type` | **系统定义** | 不一致 → **报错退出**，不静默转换 | `directory` 与 `menu` 语义不同（有无 component），静默转换会破坏导航结构 |
| `component` | 系统定义 | 允许同步更新 | 前端组件归属系统 |
| `permission_code` | 系统定义 | 允许同步更新 | 与权限字典的结构性关联 |
| `name` / `icon` / `sort` / `visible` / `status` | 运营配置 | 不覆盖 | 展示与启停由管理员决定 |
| `created_at` / `updated_at` | 数据库维护 | 不手动写 | 由 `DEFAULT CURRENT_TIMESTAMP` 负责 |

**关于 `type` 的自相矛盾（D21 修正）**：v0.3 一边说 `type` 允许更新、一边说"同 path 但 type 不同要报错"。现统一为：**`type` 属系统定义，但与已存在记录不一致时视为结构性冲突，报错退出，不做自动转换**。系统定义 ≠ 可以无判断地覆盖。

### 9.3 实现方式（D23：统一 SELECT → 判定 → INSERT/UPDATE，禁用 ODKU）

**为什么必须弃用 `ON DUPLICATE KEY UPDATE`**

v0.4 保留了 ODKU 做"补齐 + 更新系统字段"，这与 D21 的类型冲突检查存在**并发窗口**：

```text
A: SELECT /system/users → 不存在
B: SELECT /system/users → 不存在
A: INSERT (type=menu) 提交
B: INSERT ... ON DUPLICATE KEY UPDATE ...   ← 撞 uk_path，转成 UPDATE，不抛 1062
   → D22 的"1062 → 回滚重查"根本不会触发
   → D21 的"type 不一致必须报错"被绕过
```

**统一算法（所有表一致，不再有第二种写法）**

```text
按幂等键 SELECT
  ├─ 不存在
  │    └─ 普通 INSERT
  │         ├─ 成功 → 下一行
  │         └─ 1062 → 并发窗口 → 走 §9.4 的整体重启流程
  └─ 存在
       ├─ 结构冲突校验（如 sys_menu 的 type 不一致）→ 冲突则抛错，中止整批
       ├─ 需要同步的系统定义字段 → 显式 UPDATE（只列允许列）
       └─ 否则 → 跳过
```

| 表 | 幂等键 | 存在时的动作 |
|---|---|---|
| `sys_permission` | `code` | 校验后 `UPDATE name/module`；无结构冲突 |
| `sys_menu` | `path` | **先校验 `type`**：不一致 → 抛错；一致 → `UPDATE component/permission_code` |
| `sys_role`（`super_admin`） | `code` | 只校验（§5.2），不更新 |
| `sys_role`（`ops`） | `code` | 存在即跳过 |
| `sys_user`（`admin`） | `username` | 只校验绑定完整性（§6.1），不更新 |
| 三张绑定表 | 复合主键 | 存在即跳过；**不删除** |

**明确禁止**：`INSERT IGNORE`（把错误降级为警告）、`ON DUPLICATE KEY UPDATE`（把唯一冲突转成更新，绕过上面的结构校验）。两者都会让"失败必须中止"的语义失效。

**为什么 UPDATE 不用 `REPLACE INTO`**：`REPLACE` 是"删除 + 插入"，会重置 `id`、触发级联影响，且同样不抛 1062。

### 9.4 失败与重试（D24 + D26：已定义错误码与共享重试额度）

整批种子在**一个事务**中执行。任何一步失败，**已写入的部分必须一起回滚**——所以重试不能"只重查失败那一行"，否则前面已回滚的写入不会恢复。

**错误码判定表（D26：不再区分"是否并发窗口"）**

| 驱动错误码 | 含义 | 处理 |
|---|---|---|
| **1062** | Duplicate Entry | **回滚整个事务 → 新事务 → 从第一步重跑**（见下方流程） |
| **1213** | Deadlock | InnoDB 已自动回滚受害事务；**显式确认回滚 → 新事务 → 从第一步重跑** |
| **1205** | Lock Wait Timeout | **显式回滚整个事务 → 报错退出，不自动重试** |
| 其他 | 截断、约束、结构冲突等 | 回滚 → 报错退出，不重试 |

**1062 不看冲突索引名**：PDO 不保证提供索引名，因此**任何**普通 `INSERT` 返回 1062 都触发一次完整重启，不在原事务里判断或跳过。即使那次 1062 是数据冲突而非并发，也只是多跑一次完整检查、第二次仍失败——不会掩盖问题，也不会误跳过。

**重试额度：1062 与 1213 共用，总共最多重启一次**（不是各一次）。

```text
尝试 #1：
  开事务 → 从第一步执行全部步骤
  ├─ 成功 → 提交 → （可能输出密码，见 D27）
  ├─ 1062 / 1213 → 回滚 → 清理本次尝试的临时状态 → 进入尝试 #2
  └─ 1205 / 其他 → 回滚 → 报错退出

尝试 #2：
  开新事务 → 从第一步执行全部步骤
  ├─ 成功 → 提交
  └─ 再次 1062 / 1213 / 任何错误 → 回滚 → 报错退出（不再重试）
```

**1205 必须显式回滚**：MySQL 默认只回滚当前语句，不会自动回滚整个事务。应用层必须显式 `rollBack()`，否则会留下半个事务。

**超管 `uk_super` 冲突不再单独定义语义**：统一走本节流程。

**重试上限的理由**：第二次仍失败说明存在持续并发或数据异常，继续重试只会掩盖问题。

#### 9.4.0 ThinkORM 事务层级约束（D30）

ThinkORM 3.0 的 `startTrans()` 用 `$transTimes` 记录事务层级，`rollback()` 递减该计数并按 PDO 的当前事务状态决定是否真正回滚。**MySQL 死锁（1213）发生后，数据库侧事务可能已被 InnoDB 自动结束**，此时框架计数与数据库状态可能不一致。

因此规定：

| 约束 | 内容 |
|---|---|
| 单一顶层事务 | Seeder **只在整个流程最外层**开一次事务；内部业务方法**不得**再嵌套 `startTrans()` |
| 状态归一 | 1213 之后必须确认 ThinkORM 的事务层级计数归零，才允许开启第二次尝试 |
| 连接复用 | 第二次尝试应能在同一连接上重新 `startTrans()`；若连接已不可用，先重建连接 |
| 禁止 | 在 Seeder 内部用多个业务方法各开事务（会造成部分提交/部分回滚） |

**T04 验收计划（实现层，不改变表结构）**

| # | 验证项 |
|---|---|
| 1 | 模拟 1213，确认当前事务确实已结束（而非框架认为仍在事务中） |
| 2 | 验证 ThinkORM 事务层级计数归零 |
| 3 | 同一数据库连接能够重新开启事务 |
| 4 | 第二次完整 Seeder 能成功提交 |
| 5 | 1213 重试过程中**不输出**第一次尝试的密码 |

#### 9.4.1 重试期间的一次性密码（D27）

并发的第二个进程可能在第一次尝试里生成了随机密码，但 INSERT 撞 1062 后整批回滚；第二次尝试发现 `admin` 已存在，于是不再创建管理员。

**此时那个密码必须作废**，否则会出现"输出了密码，但密码从未被写入数据库"的情况。

| 规则 | 内容 |
|---|---|
| 状态隔离 | **每次事务尝试独立维护**"本次是否创建了管理员 / 本次生成的密码" |
| 回滚即作废 | 事务回滚时立即：丢弃该次候选密码、清除"待输出"标记、解除密码变量引用。可在环境支持时用 `sodium_memzero()` 做**尽力清理**，但**不得宣称**已完成进程内所有副本的物理清零 |
| 只在成功时输出 | **只有最终提交成功的事务**，且**该事务确实创建了管理员**，才允许输出该次密码 |
| 重试后已存在 | 若第二次尝试发现 `admin` 已存在（不再创建），则**禁止输出**任何先前尝试的密码，正常结束并提示管理员已存在 |
| 上限 | 每次尝试最多持有一个候选密码；不允许累积多个候选 |

**禁止进入的通道**：候选密码与密码哈希都不得进入
异常上下文（`getMessage`/trace）、应用日志、Seeder 执行日志、**SQL 调试输出**（ThinkORM 的 SQL 日志可能带绑定参数），以及下一次事务尝试。

> 哈希不是明文，但仍属凭据材料；SQL 调试日志若记录绑定参数，等于把哈希写进日志。

这与 §6.2 的"提交成功后才输出"是同一条安全线的两个面：**输出与"本次事务确实落库"必须严格对应**。

### 9.5 执行顺序

```text
1. 角色（super_admin、ops）→ 立即执行 §5.2 的七步校验
2. 权限码
3. 菜单
4. 超管 ↔ 权限 绑定补齐
5. 超管 ↔ 菜单 绑定补齐
6. 管理员账号：
   ├─ 不存在 → 创建用户 + 绑定 super_admin（同一事务）
   └─ 已存在 → 只校验绑定是否完整；缺失即报错，不补
7. 提交（整批一次）→ 提交成功后才输出密码
```

---

## 10. MySQL 8.0.12 兼容性

### 10.1 能力矩阵

| 能力 | 引入 | 8.0.12 | 本设计 |
|---|---|---|---|
| CHECK 强制执行 | 8.0.16 | ❌ | 不用（应用层校验） |
| 函数索引 | 8.0.13 | ❌ | 不用 |
| `DEFAULT (expr)` | 8.0.13 | ❌ | 不用 |
| 生成列 + 索引 | 5.7 | ✅ | 用（`sys_role.super_uniq`） |
| `DEFAULT CURRENT_TIMESTAMP` / `ON UPDATE` | 5.6 | ✅ | 用 |
| 复合主键 / 唯一索引 | 长期 | ✅ | 用 |
| 列级 `CHARACTER SET ascii` | 长期 | ✅ | 用（ULID、token hash） |

### 10.2 实测证据

**生成列唯一性（隔离库）：**

| 测试 | 结果 |
|---|---|
| 插入 3 个 `is_super=0` | ✅ |
| 插入第一个 `is_super=1` | ✅ |
| 插入第二个 `is_super=1` | ✅ 拒绝（1062） |
| UPDATE 普通 → 超管（已有超管） | ✅ 拒绝（1062） |
| UPDATE 超管 → 普通 | ✅ |
| 回滚后重新插入超管 | ✅ |

**迁移工具（隔离副本）**：建表 → `migrate:run` → `migrate:status` → `migrate:rollback` 全链路通过。

### 10.3 实施时仍需复核

| 项 | 说明 |
|---|---|
| `utf8mb4_unicode_ci` 下 `Admin`/`admin` 判重 | 应用层已强制小写；实施时插一条 `Admin` 验证被拒 |
| 列级 `ascii_bin` 的实际排序与比较 | 建表后 `SHOW CREATE TABLE` 复核字符集落在列上 |
| `CHAR(26)` 主键的索引效率 | 数据量到万级后再评估 |

---

## 11. 数据字典（已按 DDL 逐列核对）

| 表 | 字段数 | 主键 | 唯一键 | 普通索引 |
|---|---|---|---|---|
| `sys_user` | **11** | `id` | `uk_username` | `idx_status` |
| `sys_role` | **10** | `id` | `uk_code`、`uk_super` | `idx_status` |
| `sys_permission` | **7** | `id` | `uk_code` | `idx_module`、`idx_deprecated` |
| `sys_menu` | **13** | `id` | `uk_path` | `idx_parent`、`idx_status` |
| `sys_user_role` | 3 | `(user_id, role_id)` | — | `idx_role` |
| `sys_role_permission` | 3 | `(role_id, permission_id)` | — | `idx_permission` |
| `sys_role_menu` | 3 | `(role_id, menu_id)` | — | `idx_menu` |
| `auth_session` | **16** | `id` | `uk_current_token`、`uk_prev_token` | `idx_user_status`、`idx_user_seen`、`idx_absolute_expires` |
| **合计** | **66** | | | |

> v0.1 的统计（10/9/6/12/17）有误，本版已逐列核对到 DDL。新增 `must_change_password` 后 `sys_user` 由 10 增至 11。

---

## 12. 待确认（Q12–Q17）

| 编号 | 问题 | 本轮状态 |
|---|---|---|
| Q12 | ULID(26) + ascii/ascii_bin + 大写规范 + **首字符 0–7** | **Approved**（`CHAR` 行为按 D16 更正，首字符规则按 D28 补充） |
| Q13 | 管理员密码 + 强制改密（新增 `must_change_password`） | **Approved**（输出规则按来源区分，见 §6.3） |
| Q14 | 创建示例角色 `ops` | **Approved**（首次创建，之后不覆盖） |
| Q15 | 幂等策略 | **Approved**（admin 绑定 D18、菜单 type 冲突 D21、统一写库 D23、整批重试 D24） |
| Q16 | 引入 `think-migration ^3.1` | **设计层 Approved**；安装仍待实施审批 |
| **Q17** | 新增错误码 `AUTH_PASSWORD_CHANGE_REQUIRED`（403） | **Approved**（T02 v0.2.3 §13 / D-T02-18） |
| — | D-T02-11（迁移目录 `database/migrations`） | 评审认可追认 |
| — | D-T02-17（用户名 ASCII 限定） | 评审认可追认 |
| — | **D-T02-18（强制改密语义）** | 评审"补充后追认"；T02 v0.2.4 已补字段级清单与 `password_changed_at` 语义 |
| **D23** | 弃用 ODKU，统一 SELECT → 判定 → INSERT/UPDATE | **已落地（§9.3）** |
| **D24** | 1062 回滚并重启整批 Seeder，最多一次 | **已落地（§9.4）** |
| **D25** | 终端检测 Windows 兼容（stream_isatty） | **已落地（§6.3）** |
| **D26** | 1213 纳入重试；1205 不重试；1062 不判索引；共享一次额度 | **已落地（§9.4）** |
| **D27** | 重试期候选密码作废，仅在成功创建时输出 | **已落地（§9.4.1）** |
| **D28** | ULID 首字符 0–7 | **已落地（§3.8.1）** |
| **D29** | 生成列迁移写法与 SHOW CREATE TABLE 验证 | **已落地（§8.3.1）** |

---

## 13. 风险

| 编号 | 风险 | 缓解 |
|---|---|---|
| R-T03-01 | 生成列在真实库行为差异 | 同实例同版本；实施后 `SHOW CREATE TABLE` 复核 |
| R-T03-02 | 迁移工具大版本升级改目录 | 锁 `^3.1`，升级单独评审 |
| R-T03-03 | 种子误改运营数据 | §9.2 逐表禁止覆盖清单 + 仅识别预期重复键（不用 `INSERT IGNORE`） |
| R-T03-04 | 超管被误改 | §5.2 七步校验（含 status）+ 唯一索引 |
| R-T03-05 | 回滚被当成"安全撤销" | §8.3 明示回滚=删表丢数据 |
| R-T03-06 | `AUTH_PASSWORD_CHANGE_REQUIRED` 未追认前被实现 | T04 前必须完成 T02 追认 |
| R-T03-07 | 强制改密期间接口放行范围被放宽 | 白名单只 3 个接口，代码评审检查 |

---

## 14. 移交 T04 的事项（不扩 T03 表结构）

以下两项**不需要新增表**，但必须在 T04 的实现设计里单独处理：

| # | 事项 | 为什么不在 T03 |
|---|---|---|
| **H1** | **安全审计事件的独立存储与保留规则** | 审计是 append-only 的独立数据流，字段与保留策略取决于事件分类（T02 §14 六类），与八张业务表无结构耦合；先建表会锁死形态 |
| **H2** | **并发登录时的 Session 上限可靠执行** | ADR D6 要求"登录事务内对 `sys_user` 行锁 + 踢最旧"。行锁的获取顺序、死锁重试、以及 5 个上限在并发下的原子性，属于事务实现细节，不是表结构问题 |

> H1/H2 若在 T04 设计中证明需要新表（如审计表），届时按变更单处理，**不在本轮偷偷预留字段**。

---

## 15. 本轮不做什么

- 不执行 DDL、不建表、不装依赖、不改任何项目代码
- 不写 T04 的 JWT / Cookie / 限流实现
- 不改 T01 冻结的 `client.ts` / `ExceptionHandle.php`

---

## 变更记录

| 版本 | 说明 |
|---|---|
| v0.1 | 首版：8 表 DDL、20 权限码、角色/菜单、迁移与种子方案、8.0.12 实测 |
| v0.2 | 按评审修改 8 项：Seeder 边界（D1）、超管校验（D2）、管理员初始化与强制改密（D3）、ULID 规范（D4）、Session 空闲规则（D5）、Token Hash 字符集（D6）、数据字典修正（D7）、迁移可逆性（D8） |
| v0.3 | 按复审判改 7 项：Seed 冲突处理去 IGNORE（D9）、密码事务顺序（D10）、强制改密期间 Refresh（D11）、T02 语义同步（D12）、菜单字段归属（D13）、超管校验顺序（D14）、ULID 措辞（D15） |
| v0.4 | 按复审修 7 项：CHAR(26) 行为（D16）、超管 status（D17）、admin 绑定一致性（D18）、密码来源输出（D19）、Phinx up/down（D20）、菜单字段归属补全（D21）、重复键识别收紧（D22）；新增 §14 移交 T04 两项 |
| v0.5 | 按复审修 3 项：弃用 ODKU 统一写库算法（D23）、1062 整批重启（D24）、终端检测 Windows 兼容（D25） |
| v0.6 | 按复审修 4 项：1213/1205 并发边界与共享重试额度（D26）、重试期候选密码作废（D27）、ULID 首字符 0–7（D28）、生成列迁移约束（D29）；并按终审补充 §6.2 条件分支、ThinkORM 单层事务约束（D30）、密码清理措辞、单条建表优先。**本版定稿** |
