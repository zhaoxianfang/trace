<?php

namespace zxf\Trace\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use zxf\Trace\Handle;
use zxf\Trace\TraceExceptionHandler;

/**
 * Trace 调试中间件
 *
 * 负责：
 * 1. 拦截所有 HTTP 请求和响应
 * 2. 为需要处理的响应注入 Trace 调试信息
 * 3. 防止重复处理同一请求
 */
class TraceMiddleware
{
    /**
     * @var Handle Trace 处理器实例
     */
    protected $handle;

    /**
     * 已处理请求跟踪数组 - 使用静态变量减少内存分配
     */
    protected static array $processedRequests = [];

    /**
     * 最大跟踪请求数，防止内存泄漏
     */
    protected static int $maxTrackedRequests = 1000;

    /**
     * 标记配置是否已加载（常驻进程下仅加载一次）
     */
    protected static bool $configLoaded = false;

    /**
     * 从配置加载请求跟踪上限（仅执行一次，避免每次请求重复读取配置）
     *
     * 对应 config/trace.php 中的 limits.max_tracked_requests 配置项。
     *
     * @return void
     */
    protected function loadMaxTrackedRequests(): void
    {
        if (self::$configLoaded) {
            return;
        }
        self::$configLoaded = true;

        try {
            $configured = \zxf\Trace\Helpers\EnvHelper::config('limits.max_tracked_requests');
            if (is_int($configured) && $configured > 0) {
                self::$maxTrackedRequests = $configured;
            }
        } catch (\Throwable) {
            // 配置读取失败时保留默认值
        }
    }

    /**
     * 处理 HTTP 请求
     *
     * @param  Request  $request  HTTP 请求对象
     * @param  Closure  $next      下一个中间件闭包
     *
     * @return Response|JsonResponse|BinaryFileResponse 返回支持的响应类型
     */
    public function handle(Request $request, Closure $next)
    {
        // 首次请求时加载配置中的跟踪上限
        $this->loadMaxTrackedRequests();

        // 使用请求对象 ID 检查是否已经处理过此请求
        $requestId = spl_object_id($request);

        // 如果已处理过，直接返回响应，避免重复处理
        if (isset(self::$processedRequests[$requestId])) {
            return $next($request);
        }

        // 清理过期的请求跟踪（防止内存泄漏）
        $this->cleanupProcessedRequests();

        // 仅在 trace 启用且 Handle 已注册时才获取实例
        if (! is_enable_trace() || ! app()->bound('trace')) {
            $this->handle = null;
            $response = $next($request);
            self::$processedRequests[$requestId] = time();
            return $response;
        }

        // 获取 Trace 处理器实例（确保类型正确）
        $trace = app('trace');
        if (! $trace instanceof Handle) {
            $response = $next($request);
            self::$processedRequests[$requestId] = time();
            return $response;
        }
        $this->handle = $trace;

        // 重置请求级状态：保证常驻进程（Octane/Swoole）下各请求数据隔离，
        // 清空上一请求残留的采集数据，避免串味与内存累积；
        // 同时重置死循环防护器的计时/计数（其静态状态在常驻进程下不会自动归零）。
        $this->handle->resetRequestState($request);
        \zxf\Trace\InfiniteLoopGuard::reset();
        Handle::markResponseHandled(false);

        // 注册 shutdown 处理函数（处理 die/exit 的情况）
        $this->handle->registerShutdownHandle($request);

        // 执行下一个中间件并获取响应
        $response = $next($request);

        // 标记此请求已由正常链路处理，shutdown 兜底不再重复注入
        Handle::markResponseHandled(true);

        // 标记此请求已处理
        self::$processedRequests[$requestId] = time();

        // 检查响应是否需要 Trace 处理
        if (! $this->shouldHandleResponse($response, $request)) {
            return $response;
        }

        // 在响应发送到浏览器前处理 Trace 内容
        try {
            return $this->handle->renderTraceStyleAndScript($request, $response);
        } catch (\Throwable) {
            // 如果 Trace 处理失败，返回原始响应（静默处理）
            return $response;
        }
    }

    /**
     * 清理过期的请求跟踪记录
     *
     * @return void
     */
    protected function cleanupProcessedRequests(): void
    {
        // 当跟踪的请求数超过限制时，清理一半的旧记录
        if (count(self::$processedRequests) >= self::$maxTrackedRequests) {
            self::$processedRequests = array_slice(
                self::$processedRequests,
                - (int)(self::$maxTrackedRequests / 2),
                null,
                true
            );
        }
    }

    /**
     * 判断响应是否需要 Trace 处理
     *
     * 排除不需要处理的响应类型：
     * - 文件下载响应
     * - JSON 响应（通常不需要注入 HTML）
     * - Trace 未启用的情况
     * - 可选：AJAX 请求（根据需求配置）
     *
     * @param  SymfonyResponse  $response  HTTP 响应对象（支持多种响应类型）
     * @param  Request  $request  HTTP 请求对象
     *
     * @return bool true 表示需要处理，false 表示不需要处理
     */
    protected function shouldHandleResponse(SymfonyResponse $response, Request $request): bool
    {
        // 检查是否为文件下载响应（BinaryFileResponse）/ 流式响应
        if ($response instanceof BinaryFileResponse || $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            return false;
        }

        // 检查是否为 JSON 响应（JsonResponse）
        // JSON 响应不需要注入 HTML 内容，直接返回 false
        if ($response instanceof JsonResponse) {
            return false;
        }

        // 仅处理 GET 请求的 HTML 页面；POST 等响应不做 HTML 注入（其响应体可能为 JSON/流）
        if (method_exists($request, 'isMethod') && ! $request->isMethod('get')) {
            return false;
        }

        // 检查是否为 AJAX 请求或期望 JSON 的请求（这类请求通常不需要 HTML 注入）
        // Request::expectsJson() 在 Laravel 11+ 已内含 X-Requested-With 判定，
        // Request::ajax() 在 Laravel 13 仍可用；为兼容旧版 Request 实现，保留 method_exists 判断。
        $isAjax = $request->expectsJson() || (method_exists($request, 'ajax') && $request->ajax());
        if ($isAjax) {
            return false;
        }

        // 检查是否启用了 Trace 调试功能
        if (! is_enable_trace()) {
            return false;
        }

        // 只处理 HTML 内容类型的响应
        $contentType = $response->headers->get('Content-Type', '');
        if (! str_contains(strtolower($contentType), 'text/html')) {
            return false;
        }

        // 默认处理所有符合条件的响应
        return true;
    }

    /**
     * 在响应发送到浏览器后执行的清理任务
     *
     * 注意：
     * 1. 此方法在响应发送到客户端后执行
     * 2. 测试发现此方法有时不会执行，因此不能在此做各种"输出"操作
     * 3. 仅适合做一些清理工作或记录日志
     * 4. 此处清理请求级别的数据，避免内存累积
     *
     * @param  Request  $request  HTTP 请求对象
     * @param  Response  $response  HTTP 响应对象
     *
     * @return Response
     */
    public function terminate($request, $response): void
    {
        try {
            // 如果 handle 未初始化，至少清理请求跟踪记录
            if ($this->handle === null) {
                if (is_object($request)) {
                    unset(self::$processedRequests[spl_object_id($request)]);
                }
                return;
            }

            // 获取请求对象 ID
            $requestId = is_object($request) ? spl_object_id($request) : null;
            if ($requestId !== null) {
                unset(self::$processedRequests[$requestId]);
            }

            // 清理 TraceExceptionHandler 中的请求级别异常哈希
            if ($this->handle->getRequestId()) {
                TraceExceptionHandler::clearRequestExceptions($this->handle->getRequestId());
            }

            // 清空当前请求残留的采集状态，避免常驻进程下的数据泄漏
            $this->handle->resetRequestState();

        } catch (\Throwable $e) {
            // 静默处理异常，避免影响主流程
        }
    }
}
