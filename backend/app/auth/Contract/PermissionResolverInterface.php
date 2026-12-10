<?php

namespace app\auth\Contract;

interface PermissionResolverInterface
{
    public function isSuper(int $userId): bool;

    /** @return string[] */
    public function permissionsFor(int $userId): array;
}