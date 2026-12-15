<?php

namespace zxf\Trace\Traits;

/**
 * 应用结束时的处理 Trait
 *
 * 负责：
 * 1. 注册 shutdown 函数，处理被 die/exit 终止的情况（此时 TraceMiddleware 未执行到后置逻辑）
 * 2. 调用自定义的 Trace 结束处理回调
 */
trait AppEndTrait
{
    /**
     * 标记当前是否正处于正常响应发送流程（由 TraceMiddleware 设置），
     * 正常流程中不需要 shutdown 二次处理输出缓冲。
     */
    protected static bool $responseHandled = false;

    /**
     * 标记响应已由正常中间件链处理
     */
    public static function markResponseHandled(bool $handled = true): void
    {
        self::$responseHandled = $handled;
    }

    /**
     * 注册应用被 die、exit 终止时的处理函数
     *
     * @param  \Illuminate\Http\Request  $request  请求对象
     */
    public function registerShutdownHandle($request): void
    {
        // 使用请求级别的静态标记，防止同一请求中多次注册
        if (! is_object($request)) {
            return;
        }
        $requestId = spl_object_id($request);
        static $registeredRequests = [];

        // 检查是否已经注册过此请求的 shutdown 函数
        if (isset($registeredRequests[$requestId])) {
            return;
        }

        // 常驻进程（Octane/Swoole）下，$request 每次都是新对象，
        // 以 spl_object_id 为键会导致此静态数组随请求无限增长，超过上限即清空避免内存泄漏
        if (count($registeredRequests) > 2000) {
            $registeredRequests = [];
        }

        $registeredRequests[$requestId] = true;

        // 注册 shutdown 函数，在脚本结束时执行
        register_shutdown_function(function () use ($request) {
            static $responseProcessed = false;
            if ($responseProcessed) {
                return;
            }
            $responseProcessed = true;

            // 正常请求已由 TraceMiddleware 注入，shutdown 仅在 die/exit 提前终止时兜底
            if (self::$responseHandled) {
                return;
            }
            // die/exit 终止时，若脚本已输出内容则无法再注入（输出缓冲为空），直接返回
            if (headers_sent()) {
                return;
            }

            // 仅在存在输出缓冲（正常 Laravel 响应通过 ob 输出）时处理，避免重复 echo 已发送的响应
            if (ob_get_level() < 1) {
                return;
            }

            if (function_exists('is_enable_trace') && ! is_enable_trace()) {
                return;
            }

            // 捕获并获取输出缓冲区的内容（最多清理 20 层，防止死循环）
            $output = '';
            $level = ob_get_level();
            $guard = 0;
            while ($level > 0 && $guard < 20) {
                $chunk = @ob_get_clean();
                if ($chunk === false) {
                    break;
                }
                $output = $chunk . $output;
                $level--;
                $guard++;
            }

            // 检查输出是否为空
            if (empty($output)) {
                return;
            }

            // 仅在 HTML 输出时注入调试面板，JSON/文本直接原样输出
            try {
                if (! function_exists('app') || ! app()->bound('trace')) {
                    echo $output;
                    return;
                }

                // 直接使用 Symfony Response，避免依赖 Laravel Facade/容器绑定
                $response = new \Symfony\Component\HttpFoundation\Response($output, 200, ['Content-Type' => 'text/html; charset=utf-8']);

                /** @var \zxf\Trace\Handle $trace */
                $trace = app('trace');

                if ($trace instanceof \zxf\Trace\Handle) {
                    $resp = $trace->renderTraceStyleAndScript($request, $response);
                    $output = $resp->getContent();
                }

                echo $output;
            } catch (\Throwable $e) {
                echo $output;
                if (function_exists('config') && \zxf\Trace\Helpers\EnvHelper::isDebug()) {
                    error_log('[Trace] Shutdown handler error: ' . $e->getMessage());
                }
            }
        });
    }

    /**
     * Trace 调试结束时的处理
     *
     * 调用自定义处理类来处理 Trace 收集的数据
     *
     * @param  array  $traceData  Trace 调试产生的所有数据
     */
    public function traceEndHandle(array $traceData = []): void
    {
        try {
            // 获取自定义处理类配置
            $handleClass = \zxf\Trace\Helpers\EnvHelper::config('end_handle_class');

            // 如果未配置，直接返回
            if (empty($handleClass) || ! is_string($handleClass)) {
                return;
            }

            // 检查自定义处理类是否存在
            if (! class_exists($handleClass)) {
                if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
                    error_log("[Trace] Custom end handle class not found: {$handleClass}");
                }
                return;
            }

            // 检查自定义处理类中是否存在 handle 方法
            if (! method_exists($handleClass, 'handle')) {
                if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
                    error_log("[Trace] Custom end handle class missing 'handle' method: {$handleClass}");
                }
                return;
            }

            // 实例化自定义处理类（支持容器注入）
            try {
                $callClass = function_exists('app') && app()->bound($handleClass)
                    ? app()->make($handleClass)
                    : new $handleClass();
            } catch (\Throwable $e) {
                $callClass = new $handleClass();
            }

            // 检查 handle 方法是否可调用
            if (! is_callable([$callClass, 'handle'])) {
                return;
            }

            // 调用自定义处理类的 handle 方法，传递 Trace 数据
            $callClass->handle($traceData);
        } catch (\Throwable $e) {
            // 静默处理异常，避免影响主流程
            if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
                error_log('[Trace] Error in traceEndHandle: ' . $e->getMessage());
            }
        }
    }
}
