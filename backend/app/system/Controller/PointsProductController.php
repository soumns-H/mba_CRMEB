<?php
declare(strict_types=1);

namespace app\system\Controller;

use app\support\ApiResponse;
use app\system\Service\PointsProductService;
use think\Request;
use think\Response;

final class PointsProductController
{
    public function __construct(private PointsProductService $products)
    {
    }

    public function index(Request $request): Response
    {
        return ApiResponse::success($this->products->search($request->get()));
    }

    public function show(string $id): Response
    {
        return ApiResponse::success($this->products->detail($id));
    }

    public function store(Request $request): Response
    {
        return ApiResponse::success($this->products->create($request->sessionContext->userId, $request->post()));
    }

    public function update(Request $request, string $id): Response
    {
        return ApiResponse::success($this->products->update($request->sessionContext->userId, $id, $request->put()));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->products->delete($request->sessionContext->userId, $id);
        return ApiResponse::success(null);
    }

    public function publish(Request $request, string $id): Response
    {
        return ApiResponse::success($this->products->update($request->sessionContext->userId, $id, $request->put(), true));
    }
}
