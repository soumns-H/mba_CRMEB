<?php
declare(strict_types=1);

namespace app\system\Controller;

use app\support\ApiResponse;
use app\system\Service\CouponService;
use think\Request;
use think\Response;

final class CouponController
{
    public function __construct(private CouponService $coupons)
    {
    }

    public function index(Request $request): Response
    {
        return ApiResponse::success($this->coupons->search($request->get()));
    }

    public function show(string $id): Response
    {
        return ApiResponse::success($this->coupons->detail($id));
    }

    public function store(Request $request): Response
    {
        return ApiResponse::success($this->coupons->save($request->sessionContext->userId, $request->post()));
    }

    public function update(Request $request, string $id): Response
    {
        return ApiResponse::success($this->coupons->save($request->sessionContext->userId, $request->put(), $id));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->coupons->delete($request->sessionContext->userId, $id);
        return ApiResponse::success(null);
    }

    public function recipients(Request $request): Response
    {
        return ApiResponse::success($this->coupons->recipients($request->get()));
    }

    public function issue(Request $request, string $id): Response
    {
        return ApiResponse::success($this->coupons->issue($request->sessionContext->userId, $id, $request->post('member_ids')));
    }

    public function records(Request $request, string $id): Response
    {
        return ApiResponse::success($this->coupons->records($id, $request->get()));
    }

    public function preview(Request $request): Response
    {
        return ApiResponse::success($this->coupons->preview($request->post('code')));
    }

    public function redeem(Request $request): Response
    {
        return ApiResponse::success($this->coupons->redeem(
            $request->sessionContext->userId, $request->post('code'), $request->post('spend')
        ));
    }
}
