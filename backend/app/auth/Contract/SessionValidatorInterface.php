<?php

namespace app\auth\Contract;

use app\auth\Support\SessionContext;

interface SessionValidatorInterface
{
    public function validate(string $sid, int $userId): SessionContext;
}