<?php
declare(strict_types=1);

namespace app\mobile\Controller;

use think\Request;

trait MemberAccess
{
    private function access(Request $request): string
    {
        $header = (string) $request->header('authorization', '');
        return preg_match('/^Bearer ([^ ]+)$/iD', $header, $match) ? $match[1] : '';
    }
}
