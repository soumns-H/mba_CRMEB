# API 契约 · management-system T01

> **唯一事实来源**：本文档逐条对照后端源码写成——
> `app/support/ApiResponse.php`、`app/support/ErrorCode.php`、`app/ExceptionHandle.php`、
> `app/middleware/RequestTrace.php`、`app/controller/Health.php`、`route/app.php`。
> 前端镜像类型见 `frontend/src/shared/api/contracts.ts`。两者不一致时**以后端源码为准**。

---

## 1. 响应结构

所有 `/api/*` 响应（除第 7 节明确列出的例外）都是同一个四字段外壳：

```json
{
  "code": "OK",
  "message": "操作成功",
  "data": null,
  "request_id": "0f8c2d1e-3b4a-4c5d-8e9f-0a1b2c3d4e5f"
}
```

| 字段 | 类型 | 约束 |
|---|---|---|
| `code` | string | 业务码。成功恒为 `"OK"`；失败见第 3 节 |
| `message` | string | **面向用户的中文文案**，前端可直接展示 |
| `data` | object \| null | **只能是对象或 null**，不允许数组、标量（见第 5 节） |
| `request_id` | string | 与响应头 `X-Request-Id`、访问日志严格一致 |

**编码与头部**（`ApiResponse.php`）：

- `Content-Type: application/json; charset=utf-8`
- `json_encode` 使用 `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`（中文与 `/` 不转义）
- 字段顺序固定：`code` → `message` → `data` → `request_id`
- `X-Request-Id` 响应头**仅在 `request_id` 非空时写入**（CLI 等无请求上下文场景不写空值头）

---

## 2. 成功约定

```json
{ "code": "OK", "message": "操作成功", "data": { }, "request_id": "..." }
```

- `code === "OK"` 是唯一成功判据；**HTTP 200 不等于成功**（业务失败也可能 200？——不会，见第 3 节：业务失败一律用非 200）。
- 前端 `api.get<T>()` **直接返回 `data`**，不返回外壳。
- `data` 为 `null` 时表示「无返回体」，前端拿到的是 `null`。

---

## 3. 失败约定

**HTTP 表达协议层语义，`code` 表达业务语义。业务失败不得返回 HTTP 200。**

### 3.1 错误码常量（`ErrorCode.php`，共 7 个）

| 常量 | 默认 HTTP | 含义 |
|---|---|---|
| `OK` | 200 | 成功 |
| `COMMON_VALIDATION_ERROR` | 422 | 参数校验失败 |
| `COMMON_NOT_FOUND` | 404 | 路由或资源不存在 |
| `COMMON_METHOD_NOT_ALLOWED` | 405 | 请求方法不允许 |
| `COMMON_HTTP_ERROR` | —（由异常自带状态决定） | 其他 `HttpException` |
| `COMMON_DEPENDENCY_UNAVAILABLE` | 503 | MySQL / Redis 不可用 |
| `COMMON_INTERNAL_ERROR` | 500 | 未捕获异常 |

> `ErrorCode::httpStatus()` 返回 `?int`：`COMMON_HTTP_ERROR` 与未登记的 code 返回 `null`，
> 由调用方回落到 400（`ApiException`）或原状态（`ExceptionHandle`）。

### 3.2 映射表（`ExceptionHandle::mapException()` 实际实现）

| 异常类型 | HTTP | `code` | `message` | `data` |
|---|---|---|---|---|
| `ApiException` | 异常携带 | 异常携带 | **异常携带**（唯一允许透传的场景） | 异常 `details`；若为列表则包成 `{"details": [...]}` |
| `ValidateException` | 422 | `COMMON_VALIDATION_ERROR` | 校验消息（字符串错误取原文，否则「参数校验失败」） | `{"errors": {"字段": ["消息"]}}` |
| `HttpException` 404 | 404 | `COMMON_NOT_FOUND` | `资源不存在` | null |
| `HttpException` 405 | 405 | `COMMON_METHOD_NOT_ALLOWED` | `请求方法不允许` | null |
| 其他 `HttpException` | 原状态 | `COMMON_HTTP_ERROR` | `请求无法完成` | null |
| DB 连接类异常 | 503 | `COMMON_DEPENDENCY_UNAVAILABLE` | `服务暂时不可用，请稍后重试` | null |
| Redis 连接类异常 | 503 | `COMMON_DEPENDENCY_UNAVAILABLE` | `服务暂时不可用，请稍后重试` | null |
| 其他 `Throwable` | 500 | `COMMON_INTERNAL_ERROR` | `服务器内部错误` | null |

**注意**：除 `ApiException` 与 `ValidateException` 外，**`message` 绝不透传异常原文**——否则 `APP_DEBUG=false` 时 SQL、DSN、绝对路径会从 `message` 泄露。

### 3.3 依赖故障的「窄判定」

不是所有数据库异常都算 503：

```text
MySQL：仅当 think\db\exception\DbException 的
       getData()['PDO Error Info']['Driver Error Code'] ∈ {1045, 1049, 2002}
       → 503；其余（语法错误 1064、字段不存在…）→ 500

Redis：\RedisException
       或 Predis\Connection\ConnectionException（class_exists 保护）
       或 BadFunctionCallException 且 message 恰为 "not support: redis"
       → 503
```

这三个 PDO 码是实测值：1045 认证失败 / 1049 库不存在 / 2002 连接被拒。未实测的码**不预置**（宁可 500，不做投机归类）。

---

## 4. Request ID

### 4.1 规则（`RequestTrace.php`）

```text
读请求头 X-Request-Id
  ├─ 命中 /\A[A-Za-z0-9_-]{8,64}\z/ → 采用
  └─ 缺失或非法                       → 服务端生成 UUID v4（random_bytes 原生实现）
非法输入不报错、不回绝请求。
```

使用 `\A … \z` 而不是 `^ … $`：后者会放过尾部换行（日志注入面）。

### 4.2 三处一致

| 位置 | 内容 |
|---|---|
| 响应头 | `X-Request-Id: <id>`（仅非空时写） |
| 响应体 | `request_id: <id>` |
| 访问日志 | `{"request_id":"<id>","method":…}` |

开发模式下，若响应头的值与 body 的 `request_id` 不一致，前端会 `console.warn`（不阻断）。

### 4.3 访问日志（每请求恰好一条）

由 `RequestTrace` 在正常返回后写入，字段固定 7 个、**白名单采集**：

```json
{"request_id":"…","method":"GET","path":"/api/health","status":200,"code":"OK","duration_ms":17,"ip":"127.0.0.1"}
```

- `path` 不含 query string
- 密码 / token / cookie / authorization 等**根本不采集**（不是过滤，是不进代码路径）
- 日志为单行 JSON，写入 `runtime/log/YYYYMM/DD.log`

异常详情日志由 `ExceptionHandle::report()` 另写一条，字段为
`request_id / exception / message / file / line`（5xx 额外带 `trace`），**不含任何 access 字段**。

---

## 5. `data` 约束

**顶层 `data` 只允许对象或 null。**

| 传入 | 输出 |
|---|---|
| `null` | `"data": null` |
| `[]`（空数组） | `"data": {}`（空对象） |
| 关联数组 / 对象 | `"data": {...}` |
| 列表数组 | **抛 `InvalidArgumentException`**（开发者用错 API，属编程错误） |
| 标量 | **抛 `InvalidArgumentException`** |

列表必须包装：

```json
{ "list": [...], "total": 42, "page": 1, "page_size": 20 }
```

前端 `client.ts` 的 envelope 校验同样拒绝数组——**前后端各拦一次，是契约不是重复**。

---

## 6. HTTP 异常的实际行为

### 6.1 何时进入「API 模式」

异常处理器按三条件判定，命中任一即强制 JSON（**无视 `APP_DEBUG`**）：

1. 路径以 `/api/` 开头
2. 请求头 `Accept` 含 `application/json`
3. 请求头 `X-Requested-With: XMLHttpRequest`

**未命中**时交回框架原生处理：`/` 欢迎页、`/foo/bar` 的 HTML 404 页面均保持原样。

### 6.2 典型响应

**404**

```http
HTTP/1.1 404 Not Found
Content-Type: application/json; charset=utf-8
X-Request-Id: 8f2c…

{"code":"COMMON_NOT_FOUND","message":"资源不存在","data":null,"request_id":"8f2c…"}
```

**405**（`POST /api/ping`）

```json
{"code":"COMMON_METHOD_NOT_ALLOWED","message":"请求方法不允许","data":null,"request_id":"…"}
```

**422**

```json
{"code":"COMMON_VALIDATION_ERROR","message":"用户名不能为空",
 "data":{"errors":{"username":["用户名不能为空"]}},"request_id":"…"}
```

**503**（依赖故障）

```json
{"code":"COMMON_DEPENDENCY_UNAVAILABLE","message":"服务暂时不可用，请稍后重试",
 "data":null,"request_id":"…"}
```

**500 + `APP_DEBUG=true`**

```json
{"code":"COMMON_INTERNAL_ERROR","message":"服务器内部错误",
 "data":{"debug":{"exception":"RuntimeException","message":"…","file":"…","line":11,"trace":"#0 …"}},
 "request_id":"…"}
```

**500 + `APP_DEBUG=false`**：`"data": null`，响应体全文不含堆栈 / 路径 / SQL / 密码。

> `debug` 只在**最终 HTTP 状态 ≥ 500** 时附带；4xx 不带（业务错误挂堆栈没有诊断价值）。

---

## 7. `HttpResponseException` —— A1 不变量的已知例外

`render()` 的第一分支：

```php
if ($e instanceof HttpResponseException) {
    return $e->getResponse();
}
```

含义：开发者**主动抛出的显式响应**（如 `redirect()`）原样透传，**不包 envelope、不保证 `X-Request-Id` 头**。

- 这是有意为之：它代表显式意图，不是错误
- `report()` 同样跳过它（不写 error 日志），但访问日志仍会记录真实状态码（如 302）
- **约束**：API 控制器**禁止**用 `HttpResponseException` 返回 HTML

---

## 8. 健康检查

### 8.1 `GET /api/ping` —— 零依赖存活探针

```json
{"code":"OK","message":"pong",
 "data":{"app":"management-system","version":"1.0.0","time":"2026-12-09T19:00:00+08:00"},
 "request_id":"…"}
```

`time` 为 ISO 8601（`DATE_ATOM`）。不触碰数据库与缓存。

### 8.2 `GET /api/health` —— 依赖自检

**全部正常 → 200**

```json
{"code":"OK","message":"服务正常",
 "data":{"status":"up","checks":{
   "mysql":{"status":"up","latency_ms":17},
   "redis":{"status":"up","latency_ms":12}}},
 "request_id":"…"}
```

**任一不可用 → 503**（仍然是完整 envelope，`data` 保留明细）

```json
{"code":"COMMON_DEPENDENCY_UNAVAILABLE","message":"服务暂时不可用，请稍后重试",
 "data":{"status":"down","checks":{
   "mysql":{"status":"down","latency_ms":2030,"error_code":"DB_CONNECT_FAILED"},
   "redis":{"status":"up","latency_ms":25}}},
 "request_id":"…"}
```

| 字段 | 说明 |
|---|---|
| `status` | 整体状态：`up` / `down` |
| `checks.mysql` / `checks.redis` | 单依赖状态；`down` 时附 `error_code` |
| `latency_ms` | 该依赖探测耗时（失败时为失败耗时） |
| `error_code` | `DB_CONNECT_FAILED` / `REDIS_CONNECT_FAILED` |

**探测方式**：MySQL `select 1`；Redis 真实往返 `set → get → delete`（键 `health:ping:{request_id}`，TTL 10s），不是 `PING` 命令。两个探测串行执行、各自 try/catch，一个失败不影响另一个上报。

**超时**：`PDO::ATTR_TIMEOUT = 2`、Redis `timeout = 1`；单依赖故障实测 ≤ 2.3s，双依赖同时故障理论上界 ≈ 3s（未实测）。

**失败原因去哪了**：不进响应体，只写一条依赖故障详情日志：

```json
{"request_id":"…","dependency":"mysql","exception":"think\\db\\exception\\PDOException","message":"SQLSTATE[HY000] [2002] …"}
```

---

## 9. API 版本

| 路径 | 说明 |
|---|---|
| `/api/ping`、`/api/health` | **探针，不带版本** |
| `/api/v1/*` | 业务路由组，**T01 为空**（访问任意子路径 → 404 JSON） |

业务接口未来一律挂在 `/api/v1` 下。模块路由装载（`ModuleRegistry` 之类）**T01 不做**，T04 起在 `route/app.php` 显式 `include`。

---

## 10. `AUTH_*` 预留（**未实现**）

以下错误码为后续认证模块（T04/T05）预留，**T01 中不存在于 `app/support/ErrorCode.php`**，
调用方不得依赖其存在性，也不得把它当成已实现的能力：

| 预留 code | 规划 HTTP | 含义 | 状态 |
|---|---|---|---|
| `AUTH_INVALID_CREDENTIALS` | 401 | 账号或密码错误 | 未实现 |
| `AUTH_TOKEN_EXPIRED` | 401 | Access Token 过期（唯一触发 refresh 的 401） | 未实现 |
| `AUTH_TOKEN_INVALID` | 401 | Token 非法 / 签名不符 | 未实现 |
| `AUTH_SESSION_REVOKED` | 401 | 会话已撤销 | 未实现 |
| `AUTH_FORBIDDEN` | 403 | 无权限（**不触发 refresh**） | 未实现 |
| `AUTH_REFRESH_REPLAY` | 401 | Refresh Token 重放 | 未实现 |

T01 的可执行事实是：`ErrorCode::has('AUTH_TOKEN_EXPIRED') === false`。

---

## 11. 变更记录

| 版本 | 说明 |
|---|---|
| T01 | 初始契约：四字段 envelope、7 个错误码、Request ID 三处一致、`data` 对象约束、`HttpResponseException` 例外、两个探针端点 |
