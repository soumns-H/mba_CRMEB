<?php

namespace app\auth\Service;

use app\auth\Repository\UserRepository;
use app\auth\Support\Errors;
use app\support\ApiException;

/** 组装 /auth/me 响应数据（仅暴露契约字段）。 */
final class MeService
{
    public function __construct(
        private PermissionResolver $resolver,
        private MenuResolver $menus,
        private UserRepository $users
    ) {
    }

    /** @return array{user:array<string,mixed>, permissions:string[], menus:array} */
    public function me(int $userId): array
    {
        $row = $this->users->findById($userId);
        if ($row === null) {
            throw new ApiException(Errors::SESSION_REVOKED, '用户不存在', 401);
        }

        $roleIds = $this->resolver->activeRoleIds($userId);
        $permissions = $this->resolver->permissionsForRoles($roleIds);

        return [
            'user' => [
                'id'                   => (string) $row['id'],
                'username'             => (string) $row['username'],
                'nickname'             => (string) $row['nickname'],
                'must_change_password' => (int) $row['must_change_password'] === 1,
            ],
            'permissions' => $permissions,
            'menus'       => $this->menus->treeForRoles($roleIds, $permissions),
        ];
    }
}
