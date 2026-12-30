<?php
declare(strict_types=1);

namespace app\mobile;

use think\Response;

final class MobileResponse
{
    public static function send(?array $data, string $message = '成功', int $status = 200): Response
    {
        $trace = request()->requestId;
        return json([
            'code' => $status === 200 ? 0 : $status,
            'msg' => $message,
            'data' => $data,
            'traceId' => $trace,
        ], $status, ['X-Request-Id' => $trace, 'Cache-Control' => 'no-store']);
    }
}
