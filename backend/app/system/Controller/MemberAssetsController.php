<?php
declare(strict_types=1);

namespace app\system\Controller;

use app\support\ApiResponse;
use app\system\Service\CouponService;
use app\system\Service\PointService;
use think\Request;
use think\Response;

final class MemberAssetsController
{
    public function __construct(private PointService $points, private CouponService $coupons) {}

    public function records(Request $request, string $id): Response
    {
        return ApiResponse::success($this->points->records($id, $request->get(), true));
    }

    public function adjust(Request $request, string $id): Response
    {
        return ApiResponse::success($this->points->adjust($request->sessionContext->userId, $id, $request->post()));
    }

    public function reverse(Request $request, string $id): Response
    {
        return ApiResponse::success($this->points->reverse($request->sessionContext->userId, $id, $request->post()));
    }

    public function tickets(Request $request, string $id): Response
    {
        return ApiResponse::success($this->coupons->memberTickets($id, $request->get()));
    }

    public function options(Request $request, string $id): Response
    {
        return ApiResponse::success($this->coupons->optionsForMember($id, $request->get()));
    }

    public function undoRedemption(Request $request, string $id): Response
    {
        return ApiResponse::success($this->coupons->undoRedemption($request->sessionContext->userId, $id, $request->post()));
    }
}
