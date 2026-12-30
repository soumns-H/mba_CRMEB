<?php
declare(strict_types=1);

namespace app\system\Controller;

use app\support\ApiResponse;
use app\system\Service\PointsOrderService;
use think\Request;
use think\Response;

final class PointsOrderController
{
    public function __construct(private PointsOrderService $orders) {}

    public function index(Request $request): Response
    {
        return ApiResponse::success($this->orders->page($request->get()));
    }

    public function preview(Request $request): Response
    {
        return ApiResponse::success($this->orders->preview($request->post('code')));
    }

    public function verify(Request $request): Response
    {
        return ApiResponse::success($this->orders->verify(
            $request->sessionContext->userId, $request->post('code'), $request->post('orderNo')
        ));
    }
}
