# Predis 安全专项 · 验收报告

| 项 | 值 |
|---|---|
| 授权 | 仅依赖安全与兼容性，不含其他依赖升级、不进入批次 2 |
| 结论 | **通过**：`predis/predis` 由 v2.4.1 升至 **v3.8.0**，审计清零，Redis 回归全过 |
| 日期 | 2026-12-10 |

---

## 1. 事实核对：两条公告

以 `composer audit --format=json` 原始输出为准（`docs/evidence/predis/audit-before.json`）：

| # | 公告 ID | GHSA | 严重度 | Composer 声明影响范围 | 标题 |
|---|---|---|---|---|---|
| 1 | `PKSA-b567-hr8h-6y87` | `GHSA-8hxw-46gv-qcm9` | medium | `>=0.7.2, <=3.7.0` | MONITOR 解析正则二次复杂度 → CPU 耗尽 |
| 2 | `PKSA-f9j7-4qg7-xnh7` | `GHSA-v32q-pmmw-cf38` | **critical** | `<=3.6.0` | 集群/复制连接下 `\r\n` 缓冲重解析 → 命令注入 |

**与审阅意见的差异（必须记录）**：

- 你引用的 `GHSA-w6f5-v2h6-g786`（影响 `>=3.0.0-RC1, <3.3.0`，修复 3.3.0）**不是**本项目审计命中的那条；它是另一条公告，且 2.4.1 不在其范围内——这一点与你的判断一致。
- 但本项目审计命中的是 `GHSA-v32q-pmmw-cf38`，Composer 公告库标注影响 `<=3.6.0`，**包含 2.4.1**。
- 我尝试访问 `https://github.com/predis/predis/security/advisories/GHSA-v32q-pmmw-cf38` 与 GitHub Advisory API，均返回 **404**，**无法独立复核该条的官方范围**。因此报告如实标注：critical 结论来自 Composer 公告库，未能二次核实。

**关键点：即使 critical 那条最终被撤回，medium 那条（≤3.7.0）仍覆盖 2.4.1，升级本身依然成立。**

---

## 2. 依赖与兼容性分析

| 项 | 结果 |
|---|---|
| 直接依赖 | 根 `composer.json` 的 `predis/predis: ^2.2`（非框架传递依赖） |
| 框架用法 | ThinkPHP `cache/driver/Redis.php` 仅 `new \Predis\Client($options, $params)` 与其连接参数、`select()`；未使用内部类或私有 API |
| 版本要求 | predis 3.x 仍为 `php ^7.2 || ^8.0`，与项目 `php >=8.0.0` 兼容 |
| 变更面 | `composer update predis/predis` 仅 1 个包更新，0 安装、0 移除 |

---

## 3. 升级决策

| 候选 | 结论 |
|---|---|
| v3.7.1 | 满足 medium 修复（>3.7.0），也满足 critical 声称的修复（>3.6.0） |
| v3.8.0 | 同样满足；`^3.7.1` 解析到 3.8.0 |

**采用 `^3.7.1`，实际锁定 v3.8.0**：不跨大版本再往上（4.x 未发布），也不为了"最新"额外引入变更。

> 说明：`composer require` 首次写入时因 Windows `cmd` 把 `^` 当转义符，临时写成了精确 `3.7.1`；已修正为 `^3.7.1` 并 `composer update predis/predis` 重新解析。

---

## 4. 回归测试

| # | 用例 | 结果 | 证据 |
|---|---|---|---|
| R1 | 获取 Redis handler（Predis 客户端构造） | ✅ | redis-smoke-after.txt |
| R2 | `set` 写入 | ✅ | 同上 |
| R3 | `get` 回读（数组值） | ✅ | 同上 |
| R4 | TTL 命中与读取 | ✅ | 同上 |
| R5 | `delete` 生效 | ✅ | 同上 |
| R6 | `incr` 自增（登录限流将使用） | ✅ | 同上 |
| R7 | `/api/health` 依赖检查 | ✅ HTTP 200，redis up（13ms） | 运行输出 |
| R8 | `php think` 命令链（迁移状态） | ✅ | migrate:status 输出 |
| R9 | 变更范围 | ✅ 仅 composer.json + lock，2 文件 | git diff --stat |

---

## 5. 升级前后

| 项 | 升级前 | 升级后 |
|---|---|---|
| predis/predis | v2.4.1 | **v3.8.0** |
| `composer audit` | 2 条（medium + critical） | **0 条** |
| Redis 健康检查 | up（150ms） | up（13ms） |
| Redis 冒烟 | 未测（原版本） | 6/6 通过 |

原始输出：`docs/evidence/predis/audit-before.json`、`audit-after.txt`、`upgrade-log.txt`、`redis-smoke-after.txt`。

---

## 6. 残余风险

| 项 | 说明 |
|---|---|
| critical 公告无法复核 | GitHub 页面 404；以 Composer 库为准，medium 已足以支撑升级 |
| 大版本行为差异 | 2.x → 3.x；本次仅回归项目实际用到的命令（get/set/del/ttl/incr），未覆盖集群/复制（V1 不使用） |
| 后续使用约束 | 若未来启用 Predis 的 cluster/replication 或 Sentinel，需重新评估 |
| 依赖约束 | `^3.7.1` 允许后续 3.x 升级；升级到 4.x 需另行评审 |

---

## 7. 结论

- 安全专项**通过**，审计由 2 条降为 0 条。
- 兼容性回归通过，Redis 健康检查与缓存读写正常。
- 未扩大范围：未升级其他依赖、未开始批次 2、未改业务代码。
- 建议：**批准进入批次 2（认证核心）**。
