<?php
declare(strict_types=1);

namespace app\support;

use think\Response;

/**
 * 全项目唯一的 API 响应体构造器。
 *
 * 约束（A4 对 ExceptionHandle 落地）：
 *   - 控制器禁止裸调 json() / echo / 返回裸数组
 *   - ExceptionHandle 必须复用本类，不得自行拼 envelope
 *
 * envelope 固定四字段：code / message / data / request_id，全线 snake_case。
 */
final class ApiResponse
{
    private const JSON_OPTIONS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private const CONTENT_TYPE = 'application/json; charset=utf-8';

    /**
     * 成功响应。
     *
     * @param object|array|null $data    业务数据；契约要求「对象或 null」，顶层列表会被拒绝
     * @param string            $message 面向用户的中文文案，可直接展示
     *
     * @throws \InvalidArgumentException 顶层 data 为列表或标量（开发者用错 API，属编程错误）
     */
    public static function success(object|array|null $data = null, string $message = '操作成功'): Response
    {
        return self::make(ErrorCode::OK, $message, $data, 200);
    }

    /**
     * 失败响应。
     *
     * @param string $code       错误码，见 ErrorCode
     * @param string $message    面向用户的中文文案
     * @param int    $httpStatus HTTP 状态（业务失败不得用 200）
     * @param mixed  $data       附加数据
     */
    public static function error(string $code, string $message, int $httpStatus = 400, mixed $data = null): Response
    {
        return self::make($code, $message, $data, $httpStatus);
    }

    private static function make(string $code, string $message, mixed $data, int $httpStatus): Response
    {
        $requestId = self::requestId();

        $payload = [
            'code'       => $code,
            'message'    => $message,
            'data'       => self::normalizeData($data),
            'request_id' => $requestId,
        ];

        $headers = ['Content-Type' => self::CONTENT_TYPE];

        // 响应定界：显式声明正文字节长度。
        // 与 json() 使用完全相同的 payload 与编码参数计算，保证长度与实际输出一致。
        $encoded = json_encode($payload, self::JSON_OPTIONS);
        if (is_string($encoded)) {
            $headers['Content-Length'] = (string) strlen($encoded);
        }

        // M9：仅在 request_id 非空时写响应头。
        // 空值头会让响应头与 body 都不含有效追踪信息，且对客户端无意义；
        // 正常 API 请求经过 RequestTrace 后必然非空，空值只出现在 CLI 守卫场景。
        if ($requestId !== '') {
            $headers['X-Request-Id'] = $requestId;
        }

        return json($payload, $httpStatus, $headers, [
            'json_encode_param' => self::JSON_OPTIONS,
        ]);
    }

    /**
     * 契约落地：顶层 data 只允许「对象或 null」。
     *
     * 归一化规则：
     *   null      → null
     *   对象      → 原样
     *   空数组    → 空对象 {}（PHP 会把 [] 编码成 []，直接违约）
     *   列表数组  → 抛编程错误（前端 envelope 校验会判 parse，必须包装成 {list, total, ...}）
     *   非空 map  → 原样（json_encode 自然输出对象）
     *
     * 不使用 JSON_FORCE_OBJECT —— 那会把嵌套的合法列表也一并变成对象。
     * 嵌套数组不受本方法约束。
     *
     * @throws \InvalidArgumentException 顶层为列表或标量
     */
    private static function normalizeData(mixed $data): object|array|null
    {
        if ($data === null || is_object($data)) {
            return $data;
        }

        if (!is_array($data)) {
            throw new \InvalidArgumentException(
                '顶层 data 只允许对象或 null，标量请包装为 ["value" => ...]'
            );
        }

        if ($data === []) {
            return (object) [];
        }

        if (array_is_list($data)) {
            throw new \InvalidArgumentException(
                '顶层 data 不允许列表，请包装为 ["list" => $data]（可配合 total / page / page_size）'
            );
        }

        return $data;
    }

    /**
     * 当前请求的 request_id。
     *
     * CLI 场景、或异常发生得过早（请求上下文尚未建立）时返回空串：
     * 不抛异常、不产生 warning —— 响应必须始终发得出去。
     */
    private static function requestId(): string
    {
        try {
            $request = app()->request;
        } catch (\Throwable) {
            return '';
        }

        if (!$request instanceof \app\Request) {
            return '';
        }

        return $request->requestId;
    }
}
