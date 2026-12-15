<?php

namespace zxf\Trace;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use zxf\Trace\EmergencyRenderer;

/**
 * Trace 异常处理器
 *
 * 负责全局异常捕捉和处理，包括：
 * 1. 记录异常日志
 * 2. 渲染异常响应
 * 3. 支持自定义回调处理
 * 4. 防止重复报告
 */
class TraceExceptionHandler implements ExceptionHandler
{
    protected ExceptionHandler $handler;

    protected ?Throwable $lastException = null;

    protected bool $rendering = false;

    protected int $maxReportedExceptions = 100;

    protected array $reportedHashes = [];

    protected Handle $trace;

    protected static array $requestExceptionHashes = [];

    public function __construct(ExceptionHandler $handler)
    {
        $this->handler = $handler;

        // 从配置读取已报告异常的最大条目数，未配置时回退到默认值 100
        // （防止常驻进程下 reportedHashes 无限累积导致 OOM）
        try {
            $configured = \zxf\Trace\Helpers\EnvHelper::config('limits.max_reported_exceptions');
            if (is_numeric($configured) && (int) $configured > 0) {
                $this->maxReportedExceptions = (int) $configured;
            }
        } catch (\Throwable) {
            // 配置读取失败时保留默认值，不影响主流程
        }

        $this->initTrace();
    }

    /**
     * 初始化 Trace 实例
     *
     * @return void
     */
    protected function initTrace(): void
    {
        try {
            if (app()->bound('trace')) {
                $trace = app('trace');
                if ($trace instanceof Handle) {
                    $this->trace = $trace;
                    return;
                }
            }
        } catch (\Throwable) {
            // 容器不可用时走下面的最小实例
        }

        // 如果 trace 服务不可用，创建一个最小实例（不依赖容器中的 router/request）
        try {
            $this->trace = new Handle(app());
        } catch (\Throwable) {
            // 创建最小化的 Handle 实例作为回退：不调用父类构造函数，避免依赖问题
            $this->trace = new class extends Handle {
                public function __construct()
                {
                    // 不调用父类构造函数，避免依赖问题
                }
            };
        }
    }

    /**
     * 报告异常（增强异常报告逻辑）：负责记录异常（后台操作）
     *
     * 注意：使用请求级别的哈希跟踪，防止同一异常在单次请求中被多次报告
     */
    public function report(Throwable $e): void
    {
        try {
            // 生成请求级别的异常哈希（包含请求 ID）
            $requestExceptionHash = $this->getRequestExceptionHash($e);

            // 检查此异常是否已经在当前请求中报告过
            if (isset(self::$requestExceptionHashes[$requestExceptionHash])) {
                return;
            }

            // 不需要报告的异常直接跳过，且不调用 initError，
            // 避免污染静态异常状态（否则会影响后续真实异常的渲染输出）
            if ($this->shouldntReport($e)) {
                return;
            }

            // 初始化错误信息（仅当确实需要报告时）
            try {
                $this->trace->initError($e);
            } catch (\Throwable $initError) {
                error_log('[Trace] Failed to initialize error: '.$initError->getMessage());
            }

            $exceptionHash = $this->getExceptionHash($e);

            // 检查是否已经报告过（跨请求去重）
            if ($this->hasReported($exceptionHash)) {
                return;
            }

            // 防止内存泄漏，限制存储的异常数量
            $this->cleanupReportedExceptions();

            // 获取当前请求 ID，用于常驻进程环境下的按请求清理
            $requestId = method_exists($this->trace, 'getRequestId')
                ? ($this->trace->getRequestId() ?? '')
                : '';

            // 标记为已报告（值存储请求 ID，供 clearRequestExceptions 精确清理）
            $this->reportedHashes[$exceptionHash] = microtime(true);
            self::$requestExceptionHashes[$requestExceptionHash] = $requestId !== '' ? $requestId : (string) microtime(true);

            // 防止常驻进程（Octane/Swoole）下静态哈希无限累积导致 OOM
            if (count(self::$requestExceptionHashes) > 5000) {
                self::$requestExceptionHashes = array_slice(self::$requestExceptionHashes, -2500, null, true);
            }

            $this->lastException = $e;

            // 执行报告流程
            $this->executeReport($e);

        } catch (Throwable $criticalError) {
            error_log('[Trace] Critical error in report(): '.$criticalError->getMessage());
        }
    }

    /**
     * 执行异常报告流程
     *
     * @param Throwable $e
     * @return void
     */
    protected function executeReport(Throwable $e): void
    {
        try {
            // 执行跟踪相关的预处理
            $this->beforeReport($e);

            // 记录日志
            $this->performLogWrite($e);

            // 调用原始 report 方法
            if (method_exists($this->handler, 'report')) {
                $this->handler->report($e);
            }

            // 执行报告后的处理
            $this->afterReport($e);

        } catch (Throwable $reportError) {
            $this->handleReportError($reportError);
        }
    }

    /**
     * 执行日志写入
     *
     * @param Throwable $e
     * @return void
     */
    protected function performLogWrite(Throwable $e): void
    {
        // 是否为已记录标记：使用容器内共享的 Handle 状态，而不是 request 参数
        // （旧实现把 request()->has('log_already_recorded') 写回请求参数，属于逻辑错误且可被请求参数伪造）
        $logAlreadyRecorded = false;
        try {
            if (app()->bound('request') && request()) {
                $logAlreadyRecorded = request()->attributes->get('_trace_log_recorded', false) === true;
            }
        } catch (\Throwable) {
            // 静默处理
        }

        if (! $logAlreadyRecorded) {
            $this->trace->writeLog($e);
            try {
                if (app()->bound('request') && request()) {
                    request()->attributes->set('_trace_log_recorded', true);
                }
            } catch (\Throwable) {
                // 静默处理
            }
        }
    }

    /**
     * 处理报告过程中的错误
     *
     * @param Throwable $reportError
     * @return void
     */
    protected function handleReportError(Throwable $reportError): void
    {
        try {
            $this->trace->writeLog($reportError);
        } catch (\Throwable) {
            error_log('[Trace] Exception in reporting: '.$reportError->getMessage());
        }
    }

    /**
     * 增强异常渲染逻辑
     */
    public function render($request, Throwable $e): \Symfony\Component\HttpFoundation\Response
    {
        // 防止递归调用
        if ($this->rendering) {
            return $this->handler->render($request, $e);
        }

        $this->rendering = true;
        $this->lastException = $e;

        try {
            return $this->doRender($request, $e);
        } catch (Throwable $renderError) {
            if ($this->isDebugConfig()) {
                error_log('[Trace] Render error: ' . $renderError->getMessage());
            }
            return $this->handler->render($request, $e);
        } finally {
            $this->rendering = false;
        }
    }

    /**
     * 执行实际的渲染逻辑
     *
     * @param mixed $request
     * @param Throwable $e
     * @return Response
     */
    protected function doRender($request, Throwable $e): \Symfony\Component\HttpFoundation\Response
    {
        try {
            // 始终用当前异常重新初始化错误信息，避免被上一次报告的异常
            // （尤其是 shouldntReport 的异常）污染 $message/$code，导致渲染出错。
            $this->trace->initError($e);

            // 1. 尝试自定义回调处理
            $callbackResponse = $this->tryCustomCallback($e);
            if ($callbackResponse instanceof Response || $callbackResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                return $callbackResponse;
            }

            // 2. 尝试模块自定义异常处理
            $moduleResponse = $this->tryModuleHandler($e, $request);
            if ($moduleResponse instanceof Response || $moduleResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                return $moduleResponse;
            }

            // 3. Laravel 语义异常交由框架处理器渲染（保持 ValidationException 422、
            //    ModelNotFoundException 404、AuthenticationException 重定向、AuthorizationException 403
            //    等 Laravel 11+ 原生行为，不重复造轮子）
            if ($this->shouldDeferToLaravelHandler($e, $request)) {
                return $this->handler->render($request, $e);
            }

            // 4. 根据请求类型和调试模式渲染响应
            return $this->renderByContext($request, $e);

        } catch (Throwable $renderError) {
            // 如果 Trace 渲染失败，使用兜底渲染器，并返回可被 Laravel 正常发送的 Response，
            // 不再直接 exit（避免破坏中间件终止、日志 flush 与响应清理流程）
            EmergencyRenderer::logError($renderError, 'TraceExceptionHandler::doRender');

            $code = $this->resolveHttpStatus($e);
            try {
                return EmergencyRenderer::makeResponse($e, $code);
            } catch (\Throwable) {
                return new Response('Server Error', 500, ['Content-Type' => 'text/plain; charset=utf-8']);
            }
        }
    }

    /**
     * 安全解析异常对应的 HTTP 状态码（委托 ErrorCatalog 单一映射）
     */
    protected function resolveHttpStatus(Throwable $e): int
    {
        return \zxf\Trace\ErrorCatalog::statusForException($e, (int) ($this->trace::$code ?? 500));
    }

    /**
     * 是否将该异常交还 Laravel 原生处理器渲染
     *
     * 必须让位的异常类别（若 Trace 接管会破坏框架契约与前端依赖的协议字段）：
     * - ValidationException：422 + `errors` / `message` 结构，Inertia / Livewire / FormRequest 强依赖
     * - AuthenticationException：重定向到登录路由或 401 JSON `{message}`，`redirectTo` 由 App 决定
     * - AuthenticationException / AccessDeniedHttpException 等 HttpException：
     *   abort() / `$this->authorize()` 抛出的语义异常，Laravel Handler 会走 `renderable` 与
     *   `dontReport` 逻辑（如 AuthorizationException 403 JSON）
     */
    protected function shouldDeferToLaravelHandler(Throwable $e, $request): bool
    {
        // 仅当处理器确实具备 render 能力时才让位
        if (! method_exists($this->handler, 'render')) {
            return false;
        }

        // Laravel 语义异常（统一的 `Illuminate\Contracts` 约定）
        if ($e instanceof \Illuminate\Validation\ValidationException
            || $e instanceof \Illuminate\Auth\AuthenticationException
            || $e instanceof \Illuminate\Auth\Access\AuthorizationException
        ) {
            return true;
        }

        // 所有 Symfony HTTP 异常（404/403/405/419/429 等）
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            return true;
        }

        return false;
    }

    /**
     * 是否开启 app.debug（配置系统不可用时返回 false）
     */
    protected function isDebugConfig(): bool
    {
        return \zxf\Trace\Helpers\EnvHelper::isDebug();
    }

    /**
     * 尝试自定义回调处理
     *
     * @param Throwable $e
     * @return Response|null
     */
    protected function tryCustomCallback(Throwable $e): ?\Symfony\Component\HttpFoundation\Response
    {
        try {
            $result = $this->trace->runCallbackHandle($e);
            if ($result instanceof Response || $result instanceof \Symfony\Component\HttpFoundation\Response) {
                return $result;
            }
        } catch (Throwable $err) {
            if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
                error_log('[Trace] Callback error: ' . $err->getMessage());
            }
        }
        return null;
    }

    /**
     * 尝试模块自定义异常处理
     *
     * @param Throwable $e
     * @param mixed $request
     * @return Response|null
     */
    protected function tryModuleHandler(Throwable $e, $request): ?\Symfony\Component\HttpFoundation\Response
    {
        try {
            if ($this->trace->hasModuleCustomException()) {
                $response = $this->trace->handleModulesCustomException($e, $request);
                if ($response instanceof Response || $response instanceof \Symfony\Component\HttpFoundation\Response) {
                    return $response;
                }
            }
        } catch (Throwable $err) {
            if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
                error_log('[Trace] Module handler error: ' . $err->getMessage());
            }
        }
        return null;
    }

    /**
     * 根据上下文渲染响应
     *
     * @param mixed $request
     * @param Throwable $e
     * @return Response
     */
    protected function renderByContext($request, Throwable $e): \Symfony\Component\HttpFoundation\Response
    {
        $message = (string) ($this->trace::$message ?? '');
        $code = (int) ($this->trace::$code ?? 500);

        // 请求对象可能是 Symfony Request 子类，做能力判断避免非法调用
        $isAjaxRequest = $this->isApiOrJsonRequest($request, $e);

        // ★ CLI 模式默认输出纯文本；但若请求明确为 API/JSON（单元测试、常驻服务通过 HTTP 内核调用），按 JSON 返回
        if (PHP_SAPI === 'cli' && ! $isAjaxRequest) {
            return $this->trace->respText($message, $code);
        }
        $isDebug = $this->isDebugConfig();

        // 调试模式下返回详细错误信息
        if ($isDebug && ! $isAjaxRequest) {
            return $this->trace->debug($e);
        }

        // 生产环境或 AJAX 请求返回友好错误
        if ($isAjaxRequest) {
            return $this->trace->respJson($message, $code);
        }

        return $this->trace->respView($message, $code);
    }

    /**
     * 判断请求是否应按 JSON/API 方式响应错误
     *
     * 委托 Handle::isApiOrJsonRequest() 单一实现，与 CustomExceptionHandler /
     * FallbackExceptionHandler 保持完全一致。
     */
    protected function isApiOrJsonRequest($request, Throwable $e): bool
    {
        return $this->trace->isApiOrJsonRequest($request, $e);
    }

    public function shouldReport(Throwable $e): bool
    {
        return $this->handler->shouldReport($e);
    }

    /**
     * 当前是否正处于 Trace 异常渲染流程中（供外层兜底判断是否放弃渲染）
     */
    public function isRendering(): bool
    {
        return $this->rendering;
    }

    public function renderForConsole($output, Throwable $e): void
    {
        $this->handler->renderForConsole($output, $e);
    }

    /**
     * 检查异常是否在不报告列表中
     */
    protected function shouldntReport(Throwable $e): bool
    {
        $dontReport = $this->trace->dontReport ?? [];
        if (! is_array($dontReport)) {
            return false;
        }
        foreach ($dontReport as $type) {
            if (is_string($type) && class_exists($type) && $e instanceof $type) {
                return true;
            }
        }

        try {
            if (method_exists($this->handler, 'shouldReport')) {
                return ! $this->handler->shouldReport($e);
            }
        } catch (\Throwable) {
        }

        return false;
    }

    /**
     * 报告前的预处理
     */
    protected function beforeReport(Throwable $e): void
    {
        try {
            // 不是生产环境，且已绑定了 trace 组件，则注册 shutdown 钩子
            // if (app()->bound('trace') && Request::hasMacro('instance') && ! app()->isProduction()) {
            if (app()->bound('trace') && app()->bound('request')) {
                $this->trace->registerShutdownHandle(request());
            }
        } catch (Throwable $traceError) {
            // 静默处理跟踪错误，不影响主要异常报告流程
            // 记录日志
            $this->trace->writeLog($traceError);
        }
    }

    /**
     * 报告后的处理
     */
    protected function afterReport(Throwable $e): void
    {
        // 可以在这里添加报告后的额外处理逻辑
    }

    /**
     * 生成异常的唯一哈希（全局级别）
     *
     * 用于跨请求的去重检查
     */
    protected function getExceptionHash(Throwable $e): string
    {
        // 使用异常自身稳定的身份特征（类、文件、行号、代码），
        // 不再依赖可能被归一化过的静态 $message/$code，
        // 避免「不同异常被错误去重」或「同一异常无法去重」。
        return md5(
            get_class($e) .
            $e->getFile() .
            $e->getLine() .
            $this->trace->normalizeExceptionCode($e->getCode())
        );
    }

    /**
     * 生成请求级别的异常哈希
     *
     * 包含请求 ID，确保同一异常在单次请求中只被处理一次
     *
     * @param  Throwable  $e  异常对象
     * @return string 请求级别的哈希值
     */
    protected function getRequestExceptionHash(Throwable $e): string
    {
        $requestId = '';

        // 安全地获取 requestId - 使用公共方法优先，避免反射
        try {
            if (method_exists($this->trace, 'getRequestId')) {
                $requestId = $this->trace->getRequestId() ?? '';
            }
        } catch (\Throwable) {
            // 失败时，使用备选方案
            $requestId = (string) time();
        }

        return md5(
            get_class($e).
            $e->getFile().
            $e->getLine().
            $requestId
        );
    }

    /**
     * 检查异常是否已经报告过
     */
    protected function hasReported(string $exceptionHash): bool
    {
        return isset($this->reportedHashes[$exceptionHash]);
    }

    /**
     * 清理已报告的异常记录，防止内存泄漏
     */
    protected function cleanupReportedExceptions(): void
    {
        if (count($this->reportedHashes) > $this->maxReportedExceptions) {
            // 保留最近的一半记录
            $half = (int) ($this->maxReportedExceptions / 2);
            $this->reportedHashes = array_slice(
                $this->reportedHashes,
                -$half,
                $half,
                true
            );
        }

        // 可选：清理超过一定时间的记录（例如1小时）
        $oneHourAgo = microtime(true) - 3600;
        $this->reportedHashes = array_filter(
            $this->reportedHashes,
            fn ($timestamp) => $timestamp > $oneHourAgo
        );
    }

    /**
     * 获取已报告异常的数量（用于监控）
     */
    public function getReportedCount(): int
    {
        return count($this->reportedHashes);
    }

    /**
     * 清空已报告的异常记录
     */
    public function clearReportedExceptions(): void
    {
        $this->reportedHashes = [];
    }

    /**
     * 析构函数 - 清理资源
     */
    public function __destruct()
    {
        // 清空大数组，帮助GC
        $this->reportedHashes = [];
        $this->lastException = null;
        // 注：静态请求级异常哈希改由 TraceMiddleware::terminate() 按请求精确清理，
        // 析构时无条件清空会在常驻进程 (Octane) 下破坏其他并发请求的去重状态。
    }

    /**
     * 清理请求级别的异常哈希
     *
     * 此方法应在请求结束时调用（例如在中间件的 terminate 方法中）
     * 以清理当前请求的异常记录，避免内存累积
     *
     * @param  string  $requestId  请求 ID
     */
    public static function clearRequestExceptions(string $requestId): void
    {
        if ($requestId === '') {
            return;
        }

        // 哈希值为 md5 十六进制串，并不包含请求 ID 文本，
        // 因此必须按“存储的请求 ID 值”进行精确过滤以实现按请求清理。
        self::$requestExceptionHashes = array_filter(
            self::$requestExceptionHashes,
            function ($storedRequestId) use ($requestId) {
                // 保留不属于当前请求 ID 的记录
                return $storedRequestId !== $requestId;
            }
        );
    }
}
