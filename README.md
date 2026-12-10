# management-system · 通用管理系统基座

T01 阶段的工程骨架：**前后端分离 + 模块化单体 + 单组织单实例**。本阶段只交付「能分别启动、经统一 API 通信、连得上 MySQL 与 Redis、具备统一响应/异常/请求追踪」的运输层，不含任何业务功能。

| 项 | 值 |
|---|---|
| 当前阶段 | T01（工程骨架） |
| 后端 | ThinkPHP 8（`topthink/framework` v8.1.4，单应用模式，Composer） |
| 前端 | React 19 + TypeScript 5.9 + Vite 8 + React Router 8 |
| 数据库 | MySQL 8（`management_system`，utf8mb4） |
| 缓存 | Redis（经 `predis/predis` 2.4.1 访问） |
| 认证 | **未实现**（ADR-009 属 T04） |

---

## 1. 环境要求

| 组件 | 版本要求 | 本项目实测 |
|---|---|---|
| PHP | ≥ 8.1，需 `pdo_mysql` / `mbstring` / `openssl` | 8.4.17（NTS x64） |
| Composer | 2.x | 2.9.5 |
| Node.js | ≥ 22.12（React Router 8 要求 ≥ 22.22） | 24.14.1 |
| npm | 随 Node | 11.19.1 |
| MySQL | 8.x | 8.0.12 |
| Redis | 6.x+ | 本机 `redis-cli ping` → PONG |

**PHP 扩展说明**：本项目使用 `predis/predis`（纯 PHP 客户端），**不需要** `redis` 扩展。若将来装了 `phpredis`，TP 的 Redis 驱动会自动优先用它，行为一致。

---

## 2. 目录结构

```text
management-system/
├── backend/                    # ThinkPHP 8 单应用
│   ├── app/
│   │   ├── controller/         # Index.php（原生）、Health.php（探针）
│   │   ├── middleware/         # RequestTrace.php（request_id + 访问日志）
│   │   ├── support/            # ApiResponse / ApiException / ErrorCode
│   │   ├── ExceptionHandle.php # 异常 → 响应 / 异常详情日志
│   │   ├── middleware.php      # 全局中间件注册（RequestTrace 必须第一个）
│   │   ├── provider.php        # 容器绑定（Request / ExceptionHandle）
│   │   └── Request.php         # + requestId / startedAt 两个属性
│   ├── config/                 # app / database / cache / log 等
│   ├── route/app.php           # /api/ping、/api/health、/api/v1 空组
│   ├── public/index.php        # 入口（含 http->end 的日志失败守卫）
│   ├── .example.env            # 环境变量模板
│   └── .env                    # 本地配置（不提交）
├── frontend/                   # Vite + React + TS
│   ├── src/
│   │   ├── app/                # App.tsx（RouterProvider）、router.tsx
│   │   ├── layouts/            # BasicLayout.tsx
│   │   ├── pages/              # HomePage.tsx、NotFoundPage.tsx
│   │   ├── shared/api/         # contracts / errors / client / index
│   │   ├── shared/config/      # env.ts
│   │   ├── shared/hooks/       # useRequest.ts
│   │   ├── shared/ui/          # Loading.tsx、ErrorBlock.tsx
│   │   └── styles/global.css
│   ├── tests/                  # api/client.test.ts、hooks/useRequest.test.tsx
│   ├── .env.example            # 环境变量模板
│   ├── .env.local              # 本地配置（不提交）
│   └── vite.config.ts          # 5173 + /api 代理 + vitest 配置
├── docs/api-contract.md        # 前后端 API 契约（唯一权威）
└── README.md
```

---

## 3. 环境配置

### 3.1 后端

```bash
cd backend
cp .example.env .env      # Windows: copy .example.env .env
```

`.env` 关键项（扁平键，与 `config/*.php` 里的 `env()` 调用一一对应）：

```ini
APP_DEBUG = true          # true=开发（异常响应带 data.debug）；false=生产
DB_HOST = 127.0.0.1
DB_PORT = 3306
DB_NAME = management_system
DB_USER = root
DB_PASS = <本机密码>
DB_CHARSET = utf8mb4

REDIS_HOST = 127.0.0.1
REDIS_PORT = 6379
REDIS_PASSWORD =
REDIS_TIMEOUT = 1
REDIS_PREFIX =            # 必须留空，见「已知限制」

CACHE_DRIVER = redis
LOG_LEVEL = debug,info,notice,warning,error,sql
```

> **改完 `.env` 必须重启后端进程**——`Env` 只在进程启动时载入。

### 3.2 前端

```bash
cd frontend
cp .env.example .env.local   # Windows: copy .env.example .env.local
```

```ini
VITE_API_BASE_URL=/api/v1
VITE_REQUEST_TIMEOUT_MS=15000
```

`.env.local` 已被 `.gitignore` 的 `*.local` 规则忽略，**不要提交任何真实敏感信息**。

---

## 4. 数据准备

**只需要一个空库，T01 零表、零迁移。**

```sql
CREATE DATABASE management_system
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Redis 无需初始化，确保服务可用即可：

```bash
redis-cli ping    # 期望 PONG
```

---

## 5. 启动

### 5.1 后端（端口 8000）

```bash
cd backend
composer install
php think run --host 127.0.0.1 --port 8000
```

验证：浏览器打开 <http://127.0.0.1:8000> 应看到 **ThinkPHP 原生欢迎页**（一个 iframe）。

### 5.2 前端（端口 5173）

```bash
cd frontend
npm install
npm run dev
```

验证：打开 <http://127.0.0.1:5173>，首页显示 MySQL / Redis 状态卡片。

> 必须用 `127.0.0.1` 而不是 `[::1]`：`vite.config.ts` 已显式设置 `host: '127.0.0.1'` 与 `strictPort: true`，端口被占用时会直接启动失败（不会静默换端口）。

---

## 6. 验证命令

| 目的 | 命令（在 `frontend/` 下） |
|---|---|
| 类型检查 + 生产构建 | `npm run build` |
| 静态检查 | `npm run lint` |
| 单元/集成测试（25 条） | `npx vitest run` |

| 目的 | 命令（在 `backend/` 下） |
|---|---|
| 语法检查 | `php -l app/ExceptionHandle.php` |
| 依赖安全检查 | `composer audit` |
| 配置校验 | `composer validate` |

**后端接口冒烟**（服务已启动时）：

```bash
curl -i http://127.0.0.1:8000/api/ping
curl -i http://127.0.0.1:8000/api/health
curl -i http://127.0.0.1:8000/api/not-exist     # 404 JSON
curl -i -X POST http://127.0.0.1:8000/api/ping  # 405 JSON
```

---

## 7. 代理说明

开发期前端通过 Vite 代理访问后端，**同源，无 CORS 预检**：

```text
浏览器 127.0.0.1:5173/api/health
  → Vite proxy（changeOrigin，不 rewrite）
  → 127.0.0.1:8000/api/health
  → ThinkPHP
```

因为后端路由**自带 `/api` 前缀**，代理配置里**不能**加 rewrite。

---

## 8. 沙箱 / 受限环境附注

以下内容只描述「在受限沙箱里跑本项目」时的额外约束，**正常本机开发不需要**：

1. **缓存目录必须落在工作区内**
   默认缓存位置（`~/.composer`、`E:\nodejs\node_cache`）在沙箱外，会 `EPERM`。需要以**命令行环境变量**临时指定，不要写进 `composer.json` / `package.json` / `.npmrc`：
   ```powershell
   $env:COMPOSER_CACHE_DIR = "<工作区>\.cache\composer"
   $env:npm_config_cache   = "<工作区>\.cache\npm"
   ```
2. **`is_writable()` 恒为 false**
   受限令牌下的假阴性。`composer require` 会拒绝改 `composer.json`，需手工编辑后再 `composer update`。
3. **写 `.env` 时不要产生 BOM**
   PowerShell 5.1 的 `Set-Content -Encoding UTF8` 会写 UTF-8 BOM，`parse_ini_file` 会读不到任何键（本项目因此踩过一次：`REDIS_PREFIX` 回落导致 Redis 探测失败）。写完请字节级确认前三字节不是 `EF BB BF`。
4. **无浏览器**
   自动化只能覆盖构建、单元测试、HTTP 层；页面渲染与按钮交互必须人工目视验收。

---

## 9. 已知限制（T01 范围外）

| 项 | 说明 |
|---|---|
| 无认证 / 权限 / 菜单 | 属 T04/T02，T01 不实现，`AUTH_*` 错误码只在 `docs/api-contract.md` 预留 |
| 无 Migration / Seeder | 数据库只有一个空库 |
| `REDIS_PREFIX` 必须为空 | TP8 的 predis 分支存在前缀叠加缺陷（`getCacheKey()` 在 `handler()` 之前执行），非空前缀会导致 set/get 键不一致 |
| `trigger_sql` 固定为 false | 开启后 SQL 日志写失败会把查询打成异常，导致健康检查误报 MySQL down |
| 无多租户 / 微服务 / 插件市场 | 基座定位就是单组织单实例 |
| 无 CI / 远程仓库 | 本地工程 |

---

## 10. 冷启动检查清单

新环境按顺序执行，每步都有可观察结果：

1. `mysql -e "CREATE DATABASE management_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"` → 库存在
2. `redis-cli ping` → `PONG`
3. `cd backend && composer install` → 生成 `vendor/` 与 `composer.lock`
4. `cp .example.env .env` 并填写数据库密码
5. `php think run --host 127.0.0.1 --port 8000` → 浏览器看到欢迎页
6. `curl -i http://127.0.0.1:8000/api/health` → 200，`mysql`/`redis` 均 `up`
7. `cd ../frontend && npm install && npm run dev` → 5173 可访问
8. 浏览器 5173 首页 → MySQL / Redis 均显示 `up`
9. `npm run build`、`npm run lint`、`npx vitest run` → 全绿
