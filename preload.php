<?php

/**
 * Trace 包 Opcache 预加载文件
 *
 * 使用方法：
 * 在 php.ini 中添加：
 * opcache.preload=/path/to/vendor/zxf/trace/preload.php
 * opcache.preload_user=www-data
 *
 * 此文件用于在 PHP-FPM 启动时预加载 Trace 包的核心文件到内存中，
 * 可以显著减少请求响应时间和内存使用。
 */

if (! function_exists('opcache_compile_file')) {
    return;
}

// 获取包目录
$traceDir = __DIR__ . '/src';

$coreFiles = [
    // 基础辅助函数
    $traceDir . '/helpers.php',

    // Trait 文件（按依赖顺序）
    $traceDir . '/Trace/Traits/ExceptionCodeTrait.php',
    $traceDir . '/Trace/Traits/ExceptionNotifyTrait.php',
    $traceDir . '/Trace/Traits/ExceptionShowDebugHtmlTrait.php',
    $traceDir . '/Trace/Traits/ExceptionCustomCallbackTrait.php',
    $traceDir . '/Trace/Traits/ExceptionTrait.php',
    $traceDir . '/Trace/Traits/AppEndTrait.php',
    $traceDir . '/Trace/Traits/TraceResponseTrait.php',
    $traceDir . '/Trace/Traits/SqlCollectorTrait.php',
    $traceDir . '/Trace/Traits/ModelCollectorTrait.php',
    $traceDir . '/Trace/Traits/ViewCollectorTrait.php',
    $traceDir . '/Trace/Traits/RouteCollectorTrait.php',
    $traceDir . '/Trace/Traits/InfoCollectorTrait.php',

    // 辅助类 / Helpers
    $traceDir . '/Trace/ErrorCatalog.php',
    $traceDir . '/Trace/Helpers/EnvHelper.php',
    $traceDir . '/Trace/Helpers/TemplateRenderer.php',
    $traceDir . '/Trace/Helpers/ErrorPageRenderer.php',
    $traceDir . '/Trace/Helpers/EmergencyLogger.php',
    $traceDir . '/Trace/SafeStorage.php',
    $traceDir . '/Trace/PerformanceMonitor.php',
    $traceDir . '/Trace/ViewGuard.php',
    $traceDir . '/Trace/InfiniteLoopGuard.php',
    $traceDir . '/Trace/RouteFileAnalyzer.php',
    $traceDir . '/Trace/EmergencyRenderer.php',
    $traceDir . '/Trace/Helpers/JsonRenderer.php',

    // 核心类
    $traceDir . '/Trace/Handle.php',
    $traceDir . '/Trace/TraceExceptionHandler.php',
    $traceDir . '/Trace/CustomExceptionHandler.php',
    $traceDir . '/Trace/FallbackExceptionHandler.php',
    $traceDir . '/Trace/BootErrorHandler.php',

    // 中间件 / 控制器 / 服务提供者
    $traceDir . '/Trace/Middleware/TraceMiddleware.php',
    $traceDir . '/Trace/AssetController.php',
    $traceDir . '/Trace/Providers/RouteServiceProvider.php',
    $traceDir . '/Trace/Providers/TraceServiceProvider.php',
];

// 兼容旧版本预加载列表（保留 TraceServiceProvider 中的路由注解等原文末梢）
foreach ($coreFiles as $file) {
    if (is_file($file)) {
        @opcache_compile_file($file);
    }
}
