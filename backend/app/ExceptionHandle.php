<?php
declare(strict_types=1);

namespace app;

use app\support\ApiException;
use app\support\ApiResponse;
use app\support\ErrorCode;
use think\db\exception\DbException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 全局异常处理器。
 *
 * 两条职责严格分离：
 *   render()  把异常转成响应。API 请求强制 JSON envelope（无视 APP_DEBUG），
 *             非 API 请求原样交回框架（欢迎页 / HTML 调试页不受影响）。
 *   report()  只记录「异常详情」，绝不写访问日志。
 *             访问日志由 RequestTrace 唯一产出（每请求恰好一条，含 404/500 的真实状态）。
 *
 * 为什么 report() 不调用 parent::report()：
 *   1. 父类 $ignoreReport 含 HttpException / ValidateException，
 *      404/405/422 将一条日志都不会有；
 *   2. 父类用字符串拼接，没有 request_id，且有日志注入面；
 *   3. 父类级别固定为 error，404 也记 error，级别失真。
 */
class ExceptionHandle extends Handle
{
    /** API 路径前缀 */
    private const API_PATH_PREFIX = '/api/';

    /**
     * 视为「连接不可用」的 PDO driver error code。
     *
     * 全部经本机实测（非推断）：
     *   1045  认证失败（Access denied）
     *   1049  数据库不存在（Unknown database）
     *   2002  连接被拒（目标计算机积极拒绝）
     * 未实测的 2003 / 2005 / 2006 / 1130 一律不预置——宁可返回 500，不做投机性归类。
     */
    private const DB_CONNECT_ERROR_CODES = [1045, 1049, 2002];

    /** 依赖不可用时的统一文案（M13：不透传异常原文） */
    private const MSG_DEPENDENCY = '服务暂时不可用，请稍后重试';

    /** 兜底文案（M13：不透传异常原文） */
    private const MSG_INTERNAL = '服务器内部错误';

    // ------------------------------------------------------------------
    // 渲染
    // ------------------------------------------------------------------

    public function render(\think\Request $request, Throwable $e): Response
    {
        // 1. 显式响应（redirect 等）原样透传，绝不包 envelope。
        //    这是 A1「API 永不 HTML」的已知例外：HttpResponseException 代表显式意图。
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        if (str_starts_with(ltrim($request->entryPath ?? $request->pathinfo(), '/'), 'app-api/')) {
            $error = $this->mapException($e);
            return \app\mobile\MobileResponse::send(null, $error['message'], $error['status']);
        }

        // 2. 非 API 请求交回框架：保持原生行为（欢迎页、HTML 调试页）。
        if (!$this->isApiRequest($request)) {
            return parent::render($request, $e);
        }

        // 3. API 请求：强制 JSON envelope，无视 APP_DEBUG。
        return $this->renderApi($e);
    }

    /**
     * API 请求判定：/api/ 前缀 OR Accept 含 application/json OR X-Requested-With。
     */
    private function isApiRequest(\think\Request $request): bool
    {
        $path = '/' . ltrim($request->entryPath ?? $request->pathinfo(), '/');
        if (str_starts_with($path, self::API_PATH_PREFIX)) {
            return true;
        }

        $accept = (string) $request->header('accept', '');
        if ($accept !== '' && str_contains(strtolower($accept), 'application/json')) {
            return true;
        }

        return $request->header('x-requested-with', '') === 'XMLHttpRequest';
    }

    private function renderApi(Throwable $e): Response
    {
        $map = $this->mapException($e);

        $data = $map['data'];

        // Debug 隔离：只在最终 HTTP 状态 >= 500 时附带调试信息。
        // 4xx 是客户端错误，挂堆栈没有诊断价值，只会撑大响应与日志。
        if ($map['server_fault'] && $this->app->isDebug()) {
            $data = is_array($data) ? $data : [];
            $data['debug'] = [
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
                'trace'     => $e->getTraceAsString(),
            ];
        }

        return ApiResponse::error($map['code'], $map['message'], $map['status'], $data);
    }

    /**
     * 异常 → (HTTP 状态, 业务码, 安全文案, data, 是否服务端故障)。
     *
     * message 一律走固定映射表（M13），禁止透传 $e->getMessage()，
     * 否则 debug=false 时 SQL / DSN / 绝对路径仍会从 message 泄露。
     *
     * @return array{status:int, code:string, message:string, data:mixed, server_fault:bool}
     */
    private function mapException(Throwable $e): array
    {
        if ($e instanceof ApiException) {
            $status = $e->getHttpStatus();

            return [
                'status'       => $status,
                'code'         => $e->getErrorCode(),
                // 唯一允许透传 message 的场景：契约规定它就是面向用户的文案
                'message'      => $e->getMessage(),
                'data'         => $this->normalizeDetails($e->getDetails()),
                'server_fault' => $status >= 500,
            ];
        }

        if ($e instanceof ValidateException) {
            $error = $e->getError();

            return [
                'status'       => 422,
                'code'         => ErrorCode::COMMON_VALIDATION_ERROR,
                'message'      => is_string($error) ? $error : '参数校验失败',
                'data'         => ['errors' => $this->normalizeValidateErrors($e)],
                'server_fault' => false,
            ];
        }

        if ($e instanceof HttpException) {
            $status = $e->getStatusCode();

            return match ($status) {
                404 => [
                    'status' => 404, 'code' => ErrorCode::COMMON_NOT_FOUND,
                    'message' => '资源不存在', 'data' => null, 'server_fault' => false,
                ],
                405 => [
                    'status' => 405, 'code' => ErrorCode::COMMON_METHOD_NOT_ALLOWED,
                    'message' => '请求方法不允许', 'data' => null, 'server_fault' => false,
                ],
                default => [
                    'status' => $status, 'code' => ErrorCode::COMMON_HTTP_ERROR,
                    'message' => '请求无法完成', 'data' => null, 'server_fault' => $status >= 500,
                ],
            };
        }

        if ($this->isDependencyUnavailable($e)) {
            return [
                'status'       => 503,
                'code'         => ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE,
                'message'      => self::MSG_DEPENDENCY,
                'data'         => null,
                'server_fault' => true,
            ];
        }

        return [
            'status'       => 500,
            'code'         => ErrorCode::COMMON_INTERNAL_ERROR,
            'message'      => self::MSG_INTERNAL,
            'data'         => null,
            'server_fault' => true,
        ];
    }

    /**
     * 依赖不可用识别（M15/M16：全部窄判定，宁可漏判为 500，不可宽判为 503）。
     */
    private function isDependencyUnavailable(Throwable $e): bool
    {
        // —— MySQL：只认 PDO Error Info 里的 driver code ——
        if ($e instanceof DbException) {
            $info = $e->getData()['PDO Error Info'] ?? null;

            if (!is_array($info)) {
                return false;   // 读不到就返回 false，不猜
            }

            $driverCode = $info['Driver Error Code'] ?? null;

            return is_int($driverCode)
                && in_array($driverCode, self::DB_CONNECT_ERROR_CODES, true);
        }

        // —— Redis：phpredis ——
        if ($e instanceof \RedisException) {
            return true;
        }

        // —— Redis：predis（A5 安装后生效；class_exists 保护避免 A4 阶段报错） ——
        if (class_exists('Predis\Connection\ConnectionException')
            && $e instanceof \Predis\Connection\ConnectionException) {
            return true;
        }

        // —— Redis 驱动缺失：精确消息匹配，不用 instanceof 单判（SPL 通用异常） ——
        if ($e instanceof \BadFunctionCallException && $e->getMessage() === 'not support: redis') {
            return true;
        }

        return false;
    }

    /**
     * ApiException details 归一：列表要包一层，否则 ApiResponse 的契约校验会在异常处理器里二次抛错。
     */
    private function normalizeDetails(?array $details): ?array
    {
        if ($details === null) {
            return null;
        }

        return array_is_list($details) ? ['details' => $details] : $details;
    }

    /**
     * ValidateException → {field: [msg]}。
     */
    private function normalizeValidateErrors(ValidateException $e): array
    {
        $error = $e->getError();
        $key   = $e->getKey();

        if (is_array($error)) {
            $out = [];
            foreach ($error as $field => $msg) {
                $out[$field] = is_array($msg) ? array_values($msg) : [(string) $msg];
            }

            return $out;
        }

        return [($key !== '' ? $key : '_self') => [(string) $error]];
    }

    // ------------------------------------------------------------------
    // 记录
    // ------------------------------------------------------------------

    /**
     * 只记异常详情：request_id / exception / message / file / line（+ 5xx 的 trace）。
     * 不含 status / code / duration_ms / ip / method / path —— 那是访问日志的字段，
     * 由 RequestTrace 唯一产出，此处再写就是双写。
     */
    public function report(Throwable $exception): void
    {
        // 显式响应不是错误：HttpResponseException 承载的是开发者主动给出的 Response
        // （redirect 等）。记 error + trace 会污染告警，原生 $ignoreReport 同样排除它。
        // 访问日志不受影响 —— RequestTrace 仍会记一条 status=302 的记录。
        if ($exception instanceof HttpResponseException) {
            return;
        }

        try {
            $map = $this->mapException($exception);
            $mobile = str_starts_with(ltrim(request()->entryPath ?? '', '/'), 'app-api/');

            $fields = [
                'request_id' => $this->currentRequestId(),
                'exception'  => get_class($exception),
                'message'    => $mobile ? $map['message'] : $exception->getMessage(),
                'file'       => $exception->getFile(),
                'line'       => $exception->getLine(),
            ];

            // 4xx 不带 trace：404 的堆栈全是框架内部帧，噪声大于信息
            if ($map['server_fault'] && !$mobile) {
                $fields['trace'] = $exception->getTraceAsString();
            }

            $line = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            Log::record($line === false ? '{"error":"log_encode_failed"}' : $line, $this->logLevel($map));
        } catch (Throwable $inner) {
            // 日志失败不得掩盖原始异常，也不得影响响应
            @error_log('[exception-handle] report failed: ' . $inner->getMessage());
        }

        // 不调用 parent::report()：见类注释
    }

    private function logLevel(array $map): string
    {
        if ($map['code'] === ErrorCode::COMMON_DEPENDENCY_UNAVAILABLE) {
            return 'error';
        }

        if ($map['status'] >= 500) {
            return 'error';
        }

        if ($map['status'] >= 400) {
            return 'info';
        }

        return 'error';
    }

    private function currentRequestId(): string
    {
        try {
            $request = app()->request;
        } catch (Throwable) {
            return '';
        }

        return $request instanceof \app\Request ? $request->requestId : '';
    }
}
