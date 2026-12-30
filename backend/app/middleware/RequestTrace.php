<?php
declare(strict_types=1);

namespace app\middleware;

use app\Request;
use Closure;
use think\facade\Log;
use think\Response;
use think\response\Json;

/**
 * 请求追踪中间件（全局第一个执行）。
 *
 * 职责（严格两件事）：
 *   1. 去程：确定 request_id 并写入 Request，记录 startedAt
 *   2. 正常返程：产出恰好一条结构化访问日志
 *
 * 不负责：
 *   - 响应头 X-Request-Id —— 由 ApiResponse 注入（异常路径也能带上）
 *   - 异常访问日志 —— 由 ExceptionHandle::report() 产出（A4），
 *     因为异常最终渲染成 404/500/503 只有 ExceptionHandle 知道，
 *     在中间件里记 status=0 会让访问日志与异常日志状态不一致。
 */
class RequestTrace
{
    /** 可透传的请求 ID 头 */
    private const HEADER = 'X-Request-Id';

    /**
     * 白名单：8–64 位字母数字下划线连字符。
     *
     * 使用 \A ... \z 而非 ^ ... $：后者在 PHP 中允许末尾换行通过，
     * 会让 "abcd1234\n" 之类的输入绕过校验进入日志（日志注入面）。
     */
    private const PATTERN = '/\A[A-Za-z0-9_-]{8,64}\z/';

    public function handle(Request $request, Closure $next): Response
    {
        $request->requestId = $this->resolveRequestId($request);
        $request->startedAt = microtime(true);
        $request->entryPath = $request->pathinfo();

        // 异常直接向上抛：不记日志、不渲染、不吞（M12）。
        // 异常路径的访问日志由 ExceptionHandle 用最终状态补记（A4）。
        $response = $next($request);

        $this->logAccess($request, $response);

        return $response;
    }

    /**
     * 采用客户端 request_id（合法时），否则服务端生成 UUID v4。
     *
     * 非法或缺失一律重新生成：不报错、不回绝请求。
     */
    private function resolveRequestId(Request $request): string
    {
        $incoming = $request->header(self::HEADER, '');

        if (is_string($incoming) && preg_match(self::PATTERN, $incoming) === 1) {
            return $incoming;
        }

        return $this->uuidV4();
    }

    /**
     * UUID v4（RFC 4122），random_bytes 原生实现，不引依赖。
     */
    private function uuidV4(): string
    {
        $bytes = random_bytes(16);

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version = 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant = RFC 4122

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * 写入一条访问日志。
     *
     * 失败守卫（M10）：日志问题绝不影响响应、绝不掩盖原始异常。
     * 降级到 error_log 后静默返回。
     */
    private function logAccess(Request $request, Response $response): void
    {
        try {
            $fields = [
                'request_id'  => $request->requestId,
                'method'      => $request->method(),
                'path'        => $this->path($request),
                'status'      => $response->getCode(),
                'code'        => $this->businessCode($response),
                'duration_ms' => $this->durationMs($request),
                'ip'          => $request->ip(),
            ];

            // 结构化单行 JSON：白名单采集，天然无拼接、无注入面；
            // json_encode 会转义 \n 等控制字符。
            $line = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            Log::info($line === false ? '{"error":"log_encode_failed"}' : $line);
        } catch (\Throwable $e) {
            @error_log('[request-trace] access log failed: ' . $e->getMessage());
        }
    }

    /**
     * 请求路径，永远不含 query string（避免敏感参数入日志）。
     */
    private function path(Request $request): string
    {
        $path = ltrim($request->entryPath ?? $request->pathinfo(), '/');

        return $path === '' ? '/' : '/' . $path;
    }

    /**
     * 耗时毫秒。startedAt 缺失（0）时输出 0，不产生负数或纪元级巨值。
     */
    private function durationMs(Request $request): int
    {
        if ($request->startedAt <= 0.0) {
            return 0;
        }

        return max(0, (int) round((microtime(true) - $request->startedAt) * 1000));
    }

    /**
     * 安全提取业务码（M11）：只读 Json 响应的 data 数组，不渲染、不 json_decode。
     */
    private function businessCode(Response $response): string
    {
        if (!$response instanceof Json) {
            return '';
        }

        $data = $response->getData();

        if (!is_array($data) || !isset($data['code']) || !is_string($data['code'])) {
            return '';
        }

        return $data['code'];
    }
}
