# 批次 2 · 成功响应定位结论

| 项 | 值 |
|---|---|
| 日期 | 2026-12-10 |
| 结论 | 静态 JSON 正常、真实登录正常；此前“body 缺失”是**测试客户端与残留服务状态**造成的伪影 |

## 1. 静态 JSON 探针（不经过认证）

临时路由 `GET /api/probe` → `json(['code'=>'OK','data'=>['probe'=>'ok']])`：

| 指标 | 值 |
|---|---|
| HTTP | 200 |
| 正文 | `{"code":"OK","data":{"probe":"ok"}}` |
| 耗时 | 0.057s |

说明框架成功响应链路本身正常。

## 2. 真实登录（curl.exe + 文件请求体 + Cookie Jar）

| 指标 | 值 |
|---|---|
| 状态 | 200 |
| 起始传输 | 0.96–1.42s（Argon2id 校验约 0.9s） |
| 响应总字节 | 1580 |
| 头/体分隔 | 存在（索引 517） |
| Set-Cookie | `ms_rt`、`ms_csrf` 分别下发 |
| 正文开头 | `{"code":"OK","message":"操作成功","data":{"a...` |

**登录成功响应完整，两个 Cookie 正确下发。**

## 3. 此前“1077 字节只有头、没有 body”的解释

对比：

| 客户端 | 结果 |
|---|---|
| `curl.exe`（文件体） | 完整响应 1580 字节，正常结束 |
| PHP curl（`CURLOPT_HEADER`，无 `Content-Length`） | 等待连接关闭直到超时，body 判为 0 |

框架未发送 `Content-Length`，PHP 内置服务器保持连接；PHP curl 的封装在该场景下不结束读取，导致“body 缺失”的假象。**不是应用缺陷。**

## 4. 其他 HTTP 观测

| 请求 | 结果 |
|---|---|
| 缺少 CSRF 的 refresh | 403 `AUTH_CSRF_FAILED` |
| Origin 非白名单的 refresh | 403 `AUTH_ORIGIN_REJECTED` |
| 无 Bearer 访问 sessions | 401 `AUTH_TOKEN_INVALID` |

## 5. vendor 与临时物清理

| 项 | 结果 |
|---|---|
| `Response.php` 恢复后 SHA-256 | `9355E200…F83E8` ✅ 与原始一致 |
| `ms_diag` 残留 | 0 |
| 临时探针路由残留 | 0 |
| `route/app.php` | 已从备份恢复 |

## 6. 仍未验证

- Bearer 令牌下的 `GET /sessions`、`DELETE /sessions/{sid}`、`POST /logout`（测试脚本取 token 失败，非服务端问题）。
- 强制改密门禁、管理员重置。
- PHPUnit、并发、Redis 故障、审计失败、密钥撤销。

## 7. 状态

成功响应问题**已关闭**（伪影）；批次 2 仍为部分通过，不进入批次 3。
