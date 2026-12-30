<?php
declare(strict_types=1);

namespace app\auth\Support;

final class SystemAccount
{
    public static function isAdmin(string $username): bool
    {
        return strcasecmp($username, 'admin') === 0;
    }
}
