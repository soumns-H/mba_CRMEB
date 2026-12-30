<?php

namespace app\system\Controller;

use app\auth\Support\StrictJson;
use app\system\Service\RoleService;
use app\support\ApiException;
use app\support\ApiResponse;
use app\support\ErrorCode;
use think\Request;
use think\Response;

final class RoleController
{
    public function index(Request $request): Response
    {
        $data = app(RoleService::class)->list(
            $this->query($request, 'keyword'),
            $this->query($request, 'status'),
            (string) $request->get('page', ''),
            (string) $request->get('page_size', '')
        );
        return ApiResponse::success($data);
    }

    public function show(Request $request, string $id): Response
    {
        return ApiResponse::success(app(RoleService::class)->detail($id));
    }

    public function destroy(Request $request, string $id): Response
    {
        [$actor, $rid, $ip, $ua] = $this->context($request);
        app(RoleService::class)->delete($actor, $rid, $ip, $ua, $id);
        return ApiResponse::success(null);
    }

    public function store(Request $request): Response
    {
        [$actor, $requestId, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(RoleService::class)->create($actor, $requestId, $ip, $ua, (array) $request->post()));
    }

    public function update(Request $request, string $id): Response
    {
        [$actor, $requestId, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(RoleService::class)->update($actor, $requestId, $ip, $ua, $id, (array) $request->put()));
    }

    public function status(Request $request, string $id): Response
    {
        [$actor, $requestId, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(RoleService::class)->changeStatus($actor, $requestId, $ip, $ua, $id, $request->put('status')));
    }

    public function permissions(Request $request, string $id): Response
    {
        [$actor, $requestId, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(RoleService::class)->updatePermissions($actor, $requestId, $ip, $ua, $id, $request->put('permission_codes')));
    }

    public function menus(Request $request, string $id): Response
    {
        [$actor, $requestId, $ip, $ua] = $this->context($request);
        return ApiResponse::success(app(RoleService::class)->updateMenus($actor, $requestId, $ip, $ua, $id, $request->put('menu_ids')));
    }

    public function access(Request $request, string $id): Response
    {
        [$actor, $requestId, $ip, $ua] = $this->context($request);
        $raw = (string) $request->getContent();
        try {
            StrictJson::assertObject($raw);
        } catch (ApiException $e) {
            throw new ApiException(ErrorCode::COMMON_VALIDATION_ERROR, '请提交有效且无重复字段的 JSON 对象', 422);
        }
        // 仅转换顶层对象，避免将字段中的 {} 误解为清空绑定的 []。
        $input = (array) json_decode($raw);
        return ApiResponse::success(app(RoleService::class)->updateAccess($actor, $requestId, $ip, $ua, $id, $input));
    }

    public function permissionCatalog(): Response
    {
        return ApiResponse::success(['list' => app(RoleService::class)->permissionsCatalog()]);
    }

    /** 角色权限绑定选项：权限要求 sys.role.bind_permission，与权限清单页解耦。 */
    public function permissionOptions(): Response
    {
        return ApiResponse::success(['list' => app(RoleService::class)->permissionsCatalog()]);
    }

    public function menuOptions(): Response
    {
        return ApiResponse::success(['list' => app(RoleService::class)->menuOptions()]);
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
        return [
            (int) $ctx->userId,
            (string) $request->requestId,
            (string) $request->ip(),
            (string) $request->header('user-agent', ''),
        ];
    }
}
