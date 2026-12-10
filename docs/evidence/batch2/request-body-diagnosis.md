# 批次 2 · 请求体与登录响应诊断

| 项 | 值 |
|---|---|
| 日期 | 2026-12-10 |
| 结论 | 请求体问题已排除（Shell 引号伪影）；成功登录的**响应输出**存在阻塞 |

## 1. 请求体链路验证（排除伪影）

测试文件：UTF-8 无 BOM，60 字节，SHA-256 `B79AB6…41ED`，首 8 字节 `7B 22 75 73 65 72 6E 61`（即 `{"userna`）。

```
curl.exe --data-binary @file  →  HTTP 401
{"code":"AUTH_INVALID_CREDENTIALS", ...}
```

说明：请求体被正确读取并通过 `StrictJson`，进入业务校验。此前出现的 `AUTH_TOKEN_INVALID` 是 PowerShell 内联 JSON 被 Shell 引号破坏导致的**测试伪影**，`StrictJson` 本身行为正确，未放宽任何校验。

## 2. 新发现：成功登录的响应不完整

真实凭据请求：

```
http=200, 已收到响应头 1077 字节, body_len=0
curl: Operation timed out after 15012 ms
```

即：状态行与头部已发出，**响应体从未发送**，连接保持打开直到客户端超时。

对照：

| 请求 | 结果 |
|---|---|
| `/api/ping`、`/api/health` | 正常 200 + body，54–100ms |
| 登录（错误密码，401） | 正常 401 + body，112–197ms |
| 登录（正确密码，200） | 头部已发、body 缺失、挂起 |

差异集中在**成功路径**：它会写入 Refresh/CSRF Cookie 并返回数据。下一步应检查 `LoginController` 中 `$response->cookie(...)` 与 TP `Response::send()` 的交互，以及响应头/输出缓冲。

## 3. 当前状态

- 请求体解析：✅ 正常
- 登录成功响应：❌ 阻塞（新定位点）
- Cookie/CSRF/Origin/门禁/登出/会话列表：仍无法取证
- 批次 2：仍为部分通过，不进入批次 3
