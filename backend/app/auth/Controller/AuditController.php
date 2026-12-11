<?php

namespace app\auth\Controller;

use app\auth\Service\AuditQueryService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class AuditController
{
    public function index(Request $request): Response
    {
        $ctx = $request->sessionContext;

        $data = app(AuditQueryService::class)->query(
            (array) $request->get(),
            $ctx->userId,
            (string) $request->requestId,
            (string) $request->ip(),
            (string) $request->header('user-agent', '')
        );

        return ApiResponse::success($data);
    }
}
