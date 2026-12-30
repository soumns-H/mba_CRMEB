<?php
declare(strict_types=1);

// 按累计有效获得的积分升序排列，首档从 0 开始。
return [
    'tiers' => [
        ['id' => 1, 'code' => 'LV1', 'name' => '普通会员', 'upgradeThreshold' => 0],
        ['id' => 2, 'code' => 'LV2', 'name' => '白银会员', 'upgradeThreshold' => 100],
        ['id' => 3, 'code' => 'LV3', 'name' => '黄金会员', 'upgradeThreshold' => 500],
        ['id' => 4, 'code' => 'LV4', 'name' => '铂金会员', 'upgradeThreshold' => 1500],
        ['id' => 5, 'code' => 'LV5', 'name' => '黑金会员', 'upgradeThreshold' => 3000],
    ],
];
