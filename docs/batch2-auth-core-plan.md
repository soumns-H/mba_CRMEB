# 批次 2 · 认证核心实施文件清单与验收标准

| 项 | 值 |
|---|---|
| 批次 | 批次 2（认证核心后端） |
| 授权 | 已批准（依赖 `firebase/php-jwt:^7.3`、认证核心代码、测试） |
| 不含 | RBAC 判定、`/auth/me`、菜单下发、审计查询接口、前端、管理界面 |
| 依据 | T04 v1.0（§2–§5、§7.5、§10.3），T02 v0.2.4，T03 v0.6 |
| 状态 | **待确认清单**；确认后编码 |

---

## 1. 文件清单

### 1.1 配置与密钥（新增 4 / 修改 2）

| 文件 | 职责 |
|---|---|
| `backend/config/auth.php` | TTL、宽限、会话上限、Cookie 配置、限流参数、熔断冷却 |
| `backend/config/jwt.php` | issuer/audience/ttl/leeway/key dir/registry 路径 |
| `backend/keys/.gitignore` | 忽略全部密钥文件（`*`，保留 `.gitignore`） |
| `backend/keys/registry.example.json` | Registry 结构示例（不含真实密钥） |
| `backend/.example.env` | 新增 `JWT_*`、`AUTH_*` 示例项 |
| `backend/config/console.php` | 注册两个命令（keygen / audit-recover） |

> `backend/keys/` 下真实私钥/公钥**永不入库**；`.env` 已在忽略范围。

### 1.2 契约与支撑（新增 6）

| 文件 | 职责 |
|---|---|
| `app/auth/Contract/SessionValidatorInterface.php` | `validate(string $sid, string $subjectUserId): SessionContext` |
| `app/auth/Contract/PermissionResolverInterface.php` | `permissionsFor / isSuper`（批次 2 仅定义，实现最小化） |
| `app/auth/Support/SessionContext.php` | 会话上下文值对象 |
| `app/auth/Support/Clock.php` | UTC 时间基准（可注入，便于测试） |
| `app/auth/Support/Random.php` | ULID、32B token、jti |
| `app/auth/Support/Errors.php` | 认证错误码常量（与 §5.4 对齐） |

### 1.3 JWT 与密钥（新增 6）

| 文件 | 职责 |
|---|---|
| `app/auth/Support/KeyRegistry.php` | 读取/校验 registry：kid、状态、路径边界、RSA 3072、签名选择 |
| `app/auth/Support/JwtIssuer.php` | RS256 签发 Access（claims 见 §3） |
| `app/auth/Support/JwtVerifier.php` | 逐项校验：alg/typ/kid、claims、时间边界、`sub` 字符串 |
| `app/auth/Support/StrictJson.php` | **独立实现**重复键检测（递归、Unicode 等价、深度上限、原始字节一致） |
| `app/auth/Command/KeyGenerateCommand.php` | 生成 3072 位密钥、写 registry、轮换/撤销 |
| `app/auth/Support/BootCheck.php` | 启动自检：PHP≥8.0、64 位、registry 可解析、密钥位数/权限 |

### 1.4 会话与令牌（新增 4）

| 文件 | 职责 |
|---|---|
| `app/auth/Repository/UserRepository.php` | 按用户名/ID 读用户；锁内复核；状态更新 |
| `app/auth/Repository/SessionRepository.php` | 创建/查询/`FOR UPDATE`/撤销/超时判定/计数 |
| `app/auth/Support/RefreshToken.php` | 生成 32B token、SHA-256 摘要、格式校验 |
| `app/auth/Support/CookieJar.php` | Refresh/CSRF Cookie 下发、轮换、清除（属性与 §10.3 一致） |

### 1.5 服务（新增 6）

| 文件 | 职责 |
|---|---|
| `app/auth/Service/LoginService.php` | 登录全流程（限流→验密→锁内复核→会话上限→建会话→签发→审计→提交） |
| `app/auth/Service/SessionService.php` | 会话校验、终态写入、撤销、登出、并发上限辅助 |
| `app/auth/Service/RefreshService.php` | 两阶段意图、B1–B11、S1/S2、重放判定、Cookie 轮换 |
| `app/auth/Service/PasswordService.php` | 自助改密、强制改密标记、管理员重置（Service 级） |
| `app/auth/Service/AuditWriter.php` | A 类同事务 / B 类独立事务；`super_access` fail-closed |
| `app/auth/Service/Breaker.php` | `auth_runtime_state` 断言、trip、release；pending 登记 |

### 1.6 仓储（新增 3）

| 文件 | 职责 |
|---|---|
| `app/auth/Repository/AuditRepository.php` | 写审计、按 `operation_id` 锁定读、一致性字段 |
| `app/auth/Repository/RuntimeStateRepository.php` | 单行状态读/锁/更新 |
| `app/auth/Repository/PendingOpRepository.php` | 插入/遍历/删除 pending，`FOR UPDATE` |

### 1.7 中间件与控制器（新增 7）

| 文件 | 职责 |
|---|---|
| `app/auth/Middleware/AccessGuard.php` | 访问类型解析、熔断检查、认证、改密门禁、RBAC 委派 |
| `app/auth/Controller/LoginController.php` | `POST /auth/login` |
| `app/auth/Controller/RefreshController.php` | `POST /auth/refresh`（Cookie+Origin+CT+CSRF） |
| `app/auth/Controller/LogoutController.php` | `POST /auth/logout` |
| `app/auth/Controller/PasswordController.php` | `POST /auth/change-password` |
| `app/auth/Controller/SessionController.php` | `GET /auth/sessions`、`DELETE /auth/sessions/{sid}` |
| `app/auth/Service/PermissionResolver.php` | 最小实现：批次 2 一律 deny（`permission` 路由不可用，符合默认拒绝） |

### 1.8 路由与绑定（修改 3）

| 文件 | 职责 |
|---|---|
| `backend/route/auth.php` | 6 个端点 + 访问类型元数据 |
| `backend/route/app.php` | 引入 auth 路由组 |
| `backend/app/provider.php` | 绑定两个契约接口 |

### 1.9 恢复命令（新增 1）

| 文件 | 职责 |
|---|---|
| `app/auth/Command/AuditRecoverCommand.php` | 排空 pending（幂等重放）、满足条件后 release、退出码语义 |

### 1.10 测试（新增 1 配置 + 5 组用例）

| 文件 | 职责 |
|---|---|
| `backend/phpunit.xml` | 测试配置（测试库 `ms_test`、Redis DB 15） |
| `backend/tests/Unit/JwtTest.php` | 签发/验签、claims、`exp+29/+30`、重复键、alg/typ/kid 异常 |
| `backend/tests/Unit/StrictJsonTest.php` | 嵌套/Unicode/转义/深度/非法 UTF-8 |
| `backend/tests/Integration/LoginTest.php` | 成功/失败/禁用/锁定/会话上限/审计 |
| `backend/tests/Integration/RefreshTest.php` | S1/S2/S3/S4/S5、B1–B11、CSRF/Origin/CT |
| `backend/tests/Integration/PasswordTest.php` | 自助改密撤会话、强制改密门禁、管理员重置 |
| `backend/tests/Concurrency/refresh_race_test.php` | 多进程并发刷新、重放、pending/熔断 |
| `backend/tests/Integration/BreakerTest.php` | 状态缺失→503、pending>0→503、release 条件、审计失败→503 |

### 1.11 依赖（修改 2）

| 文件 | 变更 |
|---|---|
| `backend/composer.json` | `firebase/php-jwt: ^7.3`（prod）；`phpunit/phpunit: ^11`（dev，见 §7 待确认） |
| `backend/composer.lock` | 锁定实际版本 |

---

## 2. 密钥实施方案

| 阶段 | 做法 |
|---|---|
| 生成 | `php think auth:keygen --kid=<id>`：`openssl_pkey_new` RSA 3072 → 写 `keys/<kid>.key.pem`（600）与 `<kid>.pub.pem`（644），更新 registry |
| 存储 | `backend/keys/`（git 忽略）；registry 只存**相对路径**，解析后必须仍在 `JWT_KEY_DIR` 内（防穿越） |
| 加载 | 每次验签前读取 registry，按 `SHA-256(内容)` 判缓存版本；变更即重载；文件缺失/损坏 → 503 |
| 校验 | 启动自检 + 每次加载：RSA 3072、状态合法、至少 1 个非 revoked 密钥、非 revoked 密钥文件存在 |
| 轮换 | 新钥 `signing`，旧钥降为 `verify_only`（保留 ≥16 分钟）；`--revoke` 置 `revoked`（立即生效） |
| 零 signing | 允许；签发接口返回 503 `AUTH_SIGNING_UNAVAILABLE`，验签照常 |
| 请求内快照 | 同一请求签发/验签使用同一 registry 快照 |

---

## 3. 代码调用流程

### 3.1 登录 `POST /auth/login`

```text
AccessGuard(public) → 熔断断言 → LoginController
→ LoginService:
   限流检查（Redis Lua）→ 读用户 → password_verify
   失败：计数 + 独立事务写 login_failure → 401
   成功：begin → SELECT user FOR UPDATE → 复核 status/hash
        → 终止逻辑过期会话 → 统计有效会话 → ≥5 撤最旧
        → 建会话（ULID+refresh hash）
        → Access JWT 签发（失败回滚）→ last_login_at → 审计 login_success
        → commit → 清限流 → Set-Cookie → 200
```

### 3.2 请求认证 `/auth/{change-password,logout,sessions}`

```text
AccessGuard: 访问类型 → 熔断 → Bearer 解析 → 验签 + StrictJson + claims
→ SessionValidator(sid, sub)：锁外读 → 归属/状态/超时 →（疑似超时）锁内复核
→ 用户状态检查 → 强制改密门禁 → 资源归属校验
```

### 3.3 刷新 `POST /auth/refresh`

```text
RefreshGuard: Cookie 格式 / Origin / Content-Type / CSRF（常量时间）
→ RefreshService:
   ① 无锁定位 (sid,user_id)
   ② 阶段一预判（只读）：Δ<0 → 时钟异常 503（不登记）
      prev 且可能 B9 → 登记 replay_candidate（短事务 trip）→ 状态=tripped
   ③ begin → 锁 user → 锁 session → 读事实 → B1–B11
   ④ 分支：撤销（B4/B5/B7/B8/B9）/ 轮换（S1/S2）/ 取消
   ⑤ 需要回滚的异常 → 保持 pending；成功 → 删 pending → commit
   ⑥ 由 CLI/定时任务 release 状态（HTTP 不写 healthy）
```

### 3.4 密码

```text
change-password：验旧密码 → begin → 锁 user → 复核 hash → 校验新密码
  → 更新 hash + must_change_password=0 + password_changed_at
  → 撤销全部活跃会话 → 审计 → commit → 清 Cookie
管理员重置（Service 级）：锁 user → 新 hash + must_change_password=1（不改 changed_at）
  → 撤销全部会话 → 审计 → commit
```

---

## 4. Refresh 两阶段与熔断的落地边界

| 机制 | 本批次落地 |
|---|---|
| `auth_pending_op` | ✅ 写入/锁定读/删除、`operation_id` 幂等 |
| `auth_runtime_state` | ✅ trip 短事务、assertHealthy、release 条件 |
| 审计 A 类 | ✅ 与业务同事务；失败回滚 + 503 |
| 审计 B 类 | ✅ 独立事务；`super_access` fail-closed |
| 恢复命令 | ✅ `auth:audit-recover`：逐条重放 + 条件 release |
| 审计查询接口 | ❌ 批次 3 |
| `/auth/me`、菜单 | ❌ 批次 3 |

> 明确：不会用空接口占位——Refresh 只有在 pending/state/审计闭环全部可用后才算完成。

---

## 5. 与 T04 §10.3 的接口对应

| 接口 | 本批次 | 契约来源 |
|---|---|---|
| `POST /api/v1/auth/login` | ✅ | §10.3 |
| `POST /api/v1/auth/refresh` | ✅ | §10.3 + §2.4 |
| `POST /api/v1/auth/logout` | ✅ | §10.3 |
| `POST /api/v1/auth/change-password` | ✅ | §10.3 |
| `GET /api/v1/auth/sessions` | ✅ | §10.3 |
| `DELETE /api/v1/auth/sessions/{sid}` | ✅ | §10.3 |
| `GET /api/v1/auth/me` | ❌ 批次 3 | §10.3 |
| `DELETE /api/v1/auth/users/{uid}/sessions/{sid}` | ❌ 批次 3 | §10.3 |
| `GET /api/v1/system/audit` | ❌ 批次 3 | §10.3 |

字段级实现以 §10.3 为准：ID 字符串、时间 ISO-8601、错误码 §5.4。

---

## 6. 测试与验收标准

### 6.1 单元

| # | 用例 | 通过条件 |
|---|---|---|
| U1 | 签发/验签 | RS256 通过，篡改任一字节失败 |
| U2 | Header 严格 | `none`/`HS256`/`RS512`/未知 `typ`/`jku`/`x5u` 全部拒绝 |
| U3 | 重复 JSON 键 | 嵌套/Unicode 等价/转义/深度/非法 UTF-8 全部拒绝 |
| U4 | 时间边界 | `exp+29` 接受、`exp+30` 拒绝；`iat/nbf` 未来 31s 拒绝 |
| U5 | `sub` 契约 | 非规范化十进制（前导零/符号/空）拒绝 |
| U6 | Registry | 越界路径、位数不足、全部 revoked、文件缺失 行为正确 |

### 6.2 集成

| # | 用例 | 通过条件 |
|---|---|---|
| I1 | 登录成功 | 返回 access；Cookie 属性正确；审计一条 |
| I2 | 密码错误 | 401、计数 +1、无 Session |
| I3 | 禁用用户 | 401、同文案、无 Session |
| I4 | 5 次失败锁定 | 第 6 次 429；成功登录清计数 |
| I5 | 会话上限 | 第 6 次登录撤销最旧、active=5 |
| I6 | 刷新 S1 | 轮换 current/prev；旧 current 立即失效 |
| I7 | 刷新 S2 | 宽限内重试成功；`prev` 不变、`grace_used=1` |
| I8 | 刷新 S3/S4 | 重放 → 撤销 + `replay_detected` + 401 `AUTH_REFRESH_REPLAY` |
| I9 | 刷新 B4/B5/B7/B8 | 对应归因、先提交后返回 |
| I10 | CSRF/Origin/CT | 分别 403/403/415 |
| I11 | 强制改密门禁 | 仅 3 接口放行，其余 403 |
| I12 | 自助改密 | 撤销全部会话、清 Cookie、`password_changed_at` 更新 |
| I13 | 管理员重置 | `must_change_password=1`、`password_changed_at` 不变 |
| I14 | 登出 | 会话撤销、Cookie 清除 |

### 6.3 并发与故障

| # | 用例 | 通过条件 |
|---|---|---|
| C1 | 并发刷新（双请求同 current） | 第二个走 S2；无脏写；最终 active 正确 |
| C2 | 重放 + 并发撤销 | 仅一次撤销、一次 `refresh_replay` 审计 |
| C3 | 登录并发（×6） | 任意时刻 active ≤5 |
| C4 | Redis 故障 | 仅登录 503；已有 Session 认证/刷新不受影响 |
| C5 | 审计写入失败 | A 类回滚 + 503；pending 保留；状态 `tripped` |
| C6 | 状态行缺失 | 所有认证请求 503（不默认 healthy） |
| C7 | 恢复命令 | 补做成功 → pending 清空 → 条件满足 → release；不一致保持 tripped |
| C8 | 密钥异常 | 无 signing → 签发 503；revoked kid → 401；registry 损坏 → 503 |

### 6.4 交付验收

| # | 检查 |
|---|---|
| D1 | `composer audit` 0 条 |
| D2 | PHPUnit 全绿，输出存档 `docs/evidence/batch2/` |
| D3 | `/api/ping`、`/api/health` 不回归 |
| D4 | 批次 1 的 11 张表结构未变（schema_check 仍过） |
| D5 | 单次提交 + 双推；工作区干净 |

---

## 7. 依赖变更与回滚

| 项 | 内容 |
|---|---|
| 新增 prod | `firebase/php-jwt: ^7.3`（锁定实际版本，提交 lock） |
| 新增 dev | `phpunit/phpunit: ^11`（**需确认**，见 §8） |
| 不升级 | 其他任何包（含 TP、ORM、predis） |
| 审计 | 安装前后各跑一次 `composer audit`，存档 |
| 回滚 | `composer remove firebase/php-jwt phpunit/phpunit --dev` + `git revert` 本批次提交；数据库无迁移变更，无需回滚 DDL |

---

## 8. 需你确认（4 项）

| # | 事项 | 建议 |
|---|---|---|
| 1 | PHPUnit `^11` 作为 dev 依赖 | **批准**（后端测试从本批次开始可复现） |
| 2 | 测试库 | 新建 `ms_test`（由迁移建表）+ Redis DB 15，不碰 `management_system` |
| 3 | 密钥目录 `backend/keys/` | 入 `.gitignore`，只提交 `registry.example.json`；实施时用命令生成真实密钥 |
| 4 | `permission` 类型路由 | 批次 2 一律 deny（默认拒绝），批次 3 接入 RBAC |

确认后我按此清单编码，完成后交付《批次 2 验收报告》。
