<?php

namespace app\system\Controller;

use app\system\Service\UserService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

final class UserController
{
    public function index(Request $request): Response
    {
        return ApiResponse::success(app(UserService::class)->list(
            $this->query($request, 'keyword'),
            $this->query($request, 'status'),
            (string) $request->get('page', ''),
            (string) $request->get('page_size', '')
        ));
    }

    public function show(Request $request, string $id): Response
    {
        return ApiResponse::success(app(UserService::class)->detail($id));
    }

    public function destroy(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        app(UserService::class)->delete($actor, $rid, $ip, $ua, $id);
        return ApiResponse::success(null);
    }

    public function store(Request $request): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(UserService::class)->create($actor, $rid, $ip, $ua, (array) $request->post()));
    }

    public function update(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(UserService::class)->update($actor, $rid, $ip, $ua, $id, (array) $request->put()));
    }

    public function status(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(UserService::class)->changeStatus($actor, $rid, $ip, $ua, $id, $request->put('status')));
    }

    public function resetPassword(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(UserService::class)->resetPassword($actor, $rid, $ip, $ua, $id, $request->put('new_password')));
    }

    public function roles(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(UserService::class)->updateRoles($actor, $rid, $ip, $ua, $id, $request->put('role_ids')));
    }

    public function roleOptions(): Response
    {
        return ApiResponse::success(['list' => app(UserService::class)->roleOptions()]);
    }

    private function query(Request $request, string $key): ?string
    {
        $value = $request->get($key);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array{0:int,1:string,2:string,3:string} */
    private function context(Request $request): array
    {
        $ctx = $request->sessionContext;
        return [(int) $ctx->userId, (string) $request->requestId, (string) $request->ip(), (string) $request->header('user-agent', '')];
    }
}
