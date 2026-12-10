# 批次 2 · Cookie 与成功响应诊断

| 项 | 值 |
|---|---|
| 日期 | 2026-12-10 |
| 结论 | Cookie 过期语义缺陷**已确认并修复**；但响应体缺失**与 Cookie 无关** |

## 1. 已确认的 Cookie 缺陷（已修复）

ThinkPHP 8.1.4 `Cookie::set()`：

```php
$expire = !empty($config['expire']) ? time() + intval($config['expire']) : 0;
```

即 `expire` 是**相对秒数**。项目原实现传 `time() + $ttl`（绝对时间戳），会被再次加上当前时间：

| 场景 | 修复前 | 修复后 |
|---|---|---|
| 登录下发 Refresh/CSRF | 过期时间约 2080 年 | `time() + 28800` |
| 登出清除 | `time() + (time()-3600)` → 未来，清不掉 | `time() - 3600` 立即过期 |

修复：`CookieJar::options()` 的 `expire` 改为 `$ttl`（相对秒数），清除传 `-3600`。

文件：`app/auth/Support/CookieJar.php`

## 2. 对照实验：Cookie 不是响应体缺失的原因

将 `LoginController` 中的两处 `$response->cookie(...)` 临时禁用（备份后修改，测试完已还原）：

| 实验 | 结果 |
|---|---|
| 成功登录 + 两个 Cookie | http 200，头部 1077 字节，body_len=0，15s 超时 |
| 成功登录 + **不设 Cookie** | http 200，头部 1077 字节，body_len=0，15s 超时 |

两者现象完全一致 → **Cookie 写入不是触发条件**。

## 3. 现象重新界定

- 状态行与响应头已经发出（200，1077 字节头）。
- 响应体一个字节都没有发出。
- 连接保持打开，直到客户端超时。
- 错误密码（401）路径正常，body 完整。

即：**异常发生在“头部已发送、正文未发送”之间**，且只在成功路径出现。

## 4. 下一步（待执行）

1. 抓取该请求的完整响应头（是否 `Transfer-Encoding: chunked`、有无 `Content-Length`）。
2. 在 `Response::send()` 前后与 `sendData()` 内打点（临时诊断代码，不入库），确认卡在 `getContent()`、`cookie->save()` 还是 `sendData()`。
3. 检查是否有文件输出 BOM/空白导致头部提前发送。
4. 检查 `runtime/log` 同时间是否有 `[error]`。

## 5. 状态

| 项 | 状态 |
|---|---|
| Cookie 过期语义 | ✅ 已修复（待随批次提交） |
| 成功响应 body 缺失 | ❌ 未解决（已排除 Cookie） |
| 六端点 HTTP E2E | ❌ 阻塞 |
| 批次 2 | 仍为部分通过 |
