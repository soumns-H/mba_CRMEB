<?php

namespace app\auth\Support;

use app\support\ApiException;
use app\support\ErrorCode;
use think\Request;

/** JSON 请求体：媒体类型、重复键、顶层对象校验。 */
final class JsonBody
{
    public static function parse(Request $request): array
    {
        $ct = strtolower((string) $request->header('content-type', ''));
        if ($ct !== '' && !str_starts_with($ct, 'application/json')) {
            throw new ApiException(ErrorCode::COMMON_HTTP_ERROR, '仅支持 application/json', 415);
        }

        $raw = (string) $request->getContent();
        if ($raw === '') {
            return [];
        }
        StrictJson::assertObject($raw);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '请求体必须是 JSON 对象', 422);
        }
        return $data;
    }
}