<?php

// +----------------------------------------------------------------------
// | 日志设置
// +----------------------------------------------------------------------
return [
    // 默认日志记录通道
    'default'      => 'file',
    // 日志记录级别
    // 注意：这是「过滤器」——非空时只记录列表内的级别（见 think\Log::record）。
    // 因此默认值必须是完整列表；只写 debug 会把访问日志(info)与异常日志(error)一起丢掉。
    'level'        => array_values(array_filter(
        explode(',', (string) env('LOG_LEVEL', 'debug,info,notice,warning,error,sql'))
    )),
    // 日志类型记录的通道 ['error'=>'email',...]
    'type_channel' => [],
    // 关闭全局日志写入
    'close'        => false,
    // 全局日志处理 支持闭包
    'processor'    => null,

    // 日志通道列表
    'channels'     => [
        'file' => [
            // 日志记录方式
            'type'           => 'File',
            // 日志保存目录
            'path'           => '',
            // 单文件日志写入
            'single'         => false,
            // 独立日志级别
            'apart_level'    => [],
            // 最大日志文件数量
            'max_files'      => 0,
            // 使用JSON格式记录
            'json'           => false,
            // 日志处理
            'processor'      => null,
            // 关闭通道日志写入
            'close'          => false,
            // 日志输出格式化
            'format'         => '[%s][%s] %s',
            // 是否实时写入
            // 置 true 后落盘发生在 Log::record() 内部（见 think/Log.php:108），
            // 从而被 RequestTrace / ExceptionHandle 的 try-catch 覆盖：
            // 日志目录不可写时不再把整个请求打成 500。
            'realtime_write' => true,
        ],
        // 其它日志通道配置
    ],

];
