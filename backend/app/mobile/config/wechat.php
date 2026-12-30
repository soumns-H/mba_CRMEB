<?php
declare(strict_types=1);

return [
    'app_id' => trim((string) env('WECHAT_MINI_APP_ID', '')),
    'secret' => trim((string) env('WECHAT_MINI_APP_SECRET', '')),
    'timeout' => max(1, min(15, (int) env('WECHAT_MINI_TIMEOUT', 5))),
];
