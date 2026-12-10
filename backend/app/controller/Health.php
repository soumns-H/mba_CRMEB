<?php
declare(strict_types=1);

namespace app\controller;

use app\support\ApiResponse;
use app\support\ErrorCode;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 健康检查：/api/ping 零依赖，/api/health 串行自检 MySQL 与 Redis。
 *
 * 安全：响应体不含 host / port / 账号 / 密码 / 库名 / 路径 / 异常原文；
 * 异常原文只进服务端日志（见 logDependencyFailure）。
 */
class Health
{
    private const APP = 'management-system';
    private const VERSION = '1.0.0';
    private const REDIS_TTL = 10;

    public function ping(): Response
    {
        return ApiResponse::success([
            'app'     => self::APP,
            'version' => self::VERSION,
            'time'    => date(DATE_ATOM),
        ], 'pong');
    }

    public function check(): Response
    {
        $checks = [];

        [$checks['mysql'], $mysqlUp] = $this->probeMysql();
        [$checks['redis'], $redisUp] = $this->probeRedis();

        $up   = $mysqlUp && $redisUp;
        $data = ['status' => $up ? 'up' : 'down', 'checks' => $checks];

        if ($up) {
            return ApiResponse::success($data, '服务正常');
        }

        // 直接 return 以携带 checks 明细（抛异常会被 A4 映射成 data=null）
        return ApiResponse::error(
            ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE,
            '服务暂时不可用，请稍后重试',
            503,
            $data
        );
    }

    /** @return array{0: array<string,mixed>, 1: bool} */
    private function probeMysql(): array
    {
        $start = microtime(true);

        try {
            Db::query('select 1');

            return [['status' => 'up', 'latency_ms' => $this->elapsed($start)], true];
        } catch (Throwable $e) {
            $this->logDependencyFailure('mysql', $e);

            return [['status' => 'down', 'latency_ms' => $this->elapsed($start), 'error_code' => 'DB_CONNECT_FAILED'], false];
        }
    }

    /**
     * 真实往返 set → get → delete，不是 ping 命令。
     *
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function probeRedis(): array
    {
        $start = microtime(true);
        $key   = 'health:ping:' . $this->requestId();

        try {
            $store = Cache::store('redis');
            $store->set($key, 'pong', self::REDIS_TTL);
            $value = $store->get($key);
            $store->delete($key);

            if ($value !== 'pong') {
                throw new \RuntimeException('redis roundtrip mismatch');
            }

            return [['status' => 'up', 'latency_ms' => $this->elapsed($start)], true];
        } catch (Throwable $e) {
            $this->logDependencyFailure('redis', $e);

            return [['status' => 'down', 'latency_ms' => $this->elapsed($start), 'error_code' => 'REDIS_CONNECT_FAILED'], false];
        }
    }

    /**
     * 依赖故障详情日志：不含 access 字段，异常原文只进日志。
     * 自身 try/catch，日志失败不影响 503 响应。
     */
    private function logDependencyFailure(string $dependency, Throwable $e): void
    {
        try {
            $fields = [
                'request_id' => $this->requestId(),
                'dependency' => $dependency,
                'exception'  => get_class($e),
                'message'    => $e->getMessage(),
            ];

            $line = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            Log::record($line === false ? '{"error":"log_encode_failed"}' : $line, 'error');
        } catch (Throwable) {
            @error_log('[health] dependency failure log failed');
        }
    }

    private function requestId(): string
    {
        try {
            $request = request();
        } catch (Throwable) {
            return '';
        }

        return $request instanceof \app\Request ? $request->requestId : '';
    }

    private function elapsed(float $start): int
    {
        return max(0, (int) round((microtime(true) - $start) * 1000));
    }
}
