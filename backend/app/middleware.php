<?php
// 全局中间件定义文件
return [
    // 请求追踪：必须是第一个，保证异常路径也有 request_id
    \app\middleware\RequestTrace::class,

    // 全局请求缓存
    // \think\middleware\CheckRequestCache::class,
    // 多语言加载
    // \think\middleware\LoadLangPack::class,
    // Session初始化
    // \think\middleware\SessionInit::class
];
