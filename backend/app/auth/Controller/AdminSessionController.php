<?php

namespace app\auth\Controller;

use app\auth\Service\SessionQueryService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/** 管理员 Session 列表（sys.session.read）。 */
final class AdminSessionController
{
    public function index(Request $request): Response
    {
        $data = app(SessionQueryService::class)->query((array) $request->get());
        return ApiResponse::success($data);
    }
}
