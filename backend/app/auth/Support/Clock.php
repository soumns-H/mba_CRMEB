<?php

namespace app\auth\Support;

/** 统一 UTC 时间基准，便于测试注入。 */
class Clock
{
    public function now(): int
    {
        return time();
    }

    public function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}