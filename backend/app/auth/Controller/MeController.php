<?php

namespace app\auth\Controller;

use app\auth\Service\MeService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class MeController
{
    public function show(Request $request): Response
    {
        $ctx = $request->sessionContext;

        return ApiResponse::success(app(MeService::class)->me($ctx->userId));
    }
}
