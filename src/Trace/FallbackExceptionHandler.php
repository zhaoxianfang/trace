<?php

namespace zxf\Trace;

use Throwable;

/**
 * 兜底异常处理器
 *
 * 用途：处理 Laravel 引导阶段异常、致命错误、以及框架无法正常工作的极端情况
 *
 * 设计原则：
 * 1. 与 Laravel 11+ 兼容 - 不覆盖 Laravel 的处理器，而是作为补充
 * 2. 只在极端情况下介入 - 当 Laravel 处理器无法工作时才生效
 * 3. 协作而非替换 - 保存原始处理器，必要时调用
 * 4. 多级降级 - 从最优方案逐步降级到最终兜底方案
 *
 * 处理场景：
 * 1. bootstrap/app.php 或配置加载异常（Laravel 未启动完成）
 * 2. 文件缓存损坏导致的解析错误
 * 3. 服务提供者 register/boot 阶段异常
 * 4. PHP 致命错误（Fatal Error）
 * 5. 内存耗尽（Out of Memory）
 * 6. 编译错误（Compile Error）
 * 7. 任意 composer 包引发的异常
 * 8. PHP 8.2+ 新增错误类型
 */
class FallbackExceptionHandler
{
    /**
     * 是否已经注册
     */
    private static bool $registered = false;

    /**
     * 原始错误处理器（保存 BootErrorHandler 的处理器以形成调用链）
     */
    private static $originalErrorHandler = null;

    /**
     * 原始异常处理器
     */
    private static $originalExceptionHandler = null;

    /**
     * 是否正在处理错误（防止递归）
     */
    private static bool $isHandling = false;

    /**
     * 已处理的错误数量
     */
    private static int $handledCount = 0;

    /**
     * 最大处理次数（防止死循环）
     */
    private static int $maxHandleCount = 3;

    /**
     * Laravel 是否已启动完成
     */
    private static bool $laravelBooted = false;

    /**
     * 内存阈值（字节），低于此值时简化处理
     */
    private static int $memoryThreshold = 5242880; // 5MB

    /**
     * 初始输出缓冲层级（清理时保留宿主/测试框架自身的缓冲层）
     */
    private static ?int $obFloor = null;

    /**
     * 注册兜底处理器
     *
     * 注意：
     * 1. 此方法在 Laravel 完全启动前调用
     * 2. 由于 BootErrorHandler 已经在 bootstrap.php 中抢先注册了处理器，
     *    本方法会保存之前的处理器并形成调用链
     * 3. 调用链: PHP默认 → BootErrorHandler → FallbackExceptionHandler
     *
     * @return void
     */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        // 只在 Web 环境下注册
        if (PHP_SAPI === 'cli') {
            return;
        }

        // ★ 子进程模式下跳过（bootstrap.php 已有完整处理链）
        // 使用 global $_trace_child 检查
        if (isset($GLOBALS['_trace_child']) && $GLOBALS['_trace_child'] === true) {
            return;
        }

        // 注册 shutdown 函数（用于捕获致命错误）
        // register_shutdown_function 不会替换已在队列中的函数，
        // BootErrorHandler 的 shutdown 先注册会先执行
        register_shutdown_function([self::class, 'handleShutdown']);

        // 注册错误处理器（捕获警告和通知）
        // 注意：set_error_handler 会替换之前的处理器，
        // 但我们可以保存之前的处理器（即 BootErrorHandler 的处理器）
        // 并在我们的处理器中调用它，形成调用链
        $previousHandler = set_error_handler([self::class, 'handleError']);
        if ($previousHandler !== null) {
            self::$originalErrorHandler = $previousHandler;
        }

        self::$registered = true;
    }

    /**
     * 标记 Laravel 已启动完成
     *
     * 当 Laravel 启动完成后，兜底处理器会让位给 Laravel 的异常处理
     *
     * @return void
     */
    public static function markLaravelBooted(): void
    {
        self::$laravelBooted = true;
    }

    /**
     * 错误处理器 - 捕获非致命错误
     *
     * 注意：
     * 1. 形成调用链：BootErrorHandler(原始) → FallbackExceptionHandler
     * 2. ★ 关键警告由本处理器(顶层注册处理器)统一渲染和 exit，
     *    避免 BootErrorHandler 在嵌套调用链中 exit 导致 PHP 也输出默认错误
     *
     * @param int $severity 错误级别
     * @param string $message 错误消息
     * @param string $file 文件路径
     * @param int $line 行号
     * @return bool 是否已处理
     */
    public static function handleError(int $severity, string $message, string $file, int $line): bool
    {
        // 处理期间关闭错误显示；保留原 error_reporting 以免影响后续框架错误处理（E_ALL 级别由 Laravel 自行接管）
        @ini_set('display_errors', '0');

        // 始终先调用原始处理器（BootErrorHandler 的处理器）
        // BootErrorHandler 标记关键警告但不渲染不 exit
        $originalResult = null;
        if (self::$originalErrorHandler !== null) {
            $originalResult = call_user_func(self::$originalErrorHandler, $severity, $message, $file, $line);
        }

        // ★ BootErrorHandler 返回 true → 关键警告已被标记，本处理器执行渲染
        if ($originalResult === true) {
            // 检查全局变量是否有拦截数据（bootstrap.php 设置 $_trace_last），且必须是关键错误
            $lastError = $GLOBALS['_trace_last'] ?? null;
            $isChild = $GLOBALS['_trace_child'] ?? false;
            if ($lastError !== null && ! empty($lastError['critical']) && !$isChild) {
                // 使用 emergencyRender 进行渲染（不依赖 Laravel）
                $msg = $lastError['message'] ?? $message;
                $file2 = $lastError['file'] ?? $file;
                $line2 = $lastError['line'] ?? $line;
                EmergencyRenderer::render(new \ErrorException((string) $msg, 0, E_USER_ERROR, (string) $file2, (int) $line2), 500);
                exit(1);
            }
            return true;
        }

        // 只处理特定类型的错误
        if (!in_array($severity, [E_WARNING, E_NOTICE, E_USER_WARNING, E_USER_NOTICE], true)) {
            return false; // 让 PHP 继续处理其他错误
        }

        // 在调试模式下记录警告
        if (self::isDebugMode()) {
            EmergencyRenderer::logError("[Warning] {$message} in {$file}:{$line}", 'ErrorHandler');
        }

        return true; // 表示已处理
    }

    /**
     * 处理 Shutdown（致命错误）
     *
     * 这是兜底处理器的核心功能，用于捕获 PHP 致命错误
     * 只在以下情况介入：
     * 1. 发生了致命错误
     * 2. Laravel 未启动完成，或 Laravel 处理器未能处理错误
     * 3. BootErrorHandler 未拦截到该错误（BootErrorHandler 已先注册先执行）
     *
     * @return void
     */
    public static function handleShutdown(): void
    {
        // 防止递归
        if (self::$isHandling || self::$handledCount >= self::$maxHandleCount) {
            return;
        }

        // 检查 BootErrorHandler 是否已经拦截了此错误
        // BootErrorHandler 的 shutdown 函数比本处理器先注册，所以先执行
        // 如果它已经拦截了错误，本处理器不再重复处理
        if (class_exists(BootErrorHandler::class) && BootErrorHandler::hasIntercepted()) {
            return;
        }

        // 临时关闭 PHP 错误显示，防止处理期间产生额外输出；渲染前再统一抑制
        @ini_set('display_errors', '0');

        $error = error_get_last();
        if ($error === null) {
            return;
        }

        // 只处理致命错误
        if (!self::isFatalErrorType($error['type'])) {
            return;
        }

        // 检查 Laravel 是否已处理此错误
        if (self::$laravelBooted && self::isLaravelHandlerActive()) {
            return;
        }

        // 检查内存使用情况
        $lowMemory = self::isLowMemory();

        self::$isHandling = true;
        self::$handledCount++;

        try {
            $exception = new \ErrorException(
                (string) ($error['message'] ?? ''),
                0,
                (int) ($error['type'] ?? E_ERROR),
                (string) ($error['file'] ?? ''),
                (int) ($error['line'] ?? 0)
            );

            // 记录日志（在低内存模式下简化）
            if (!$lowMemory) {
                EmergencyRenderer::logError($exception, 'Fatal Error Handler');
            }

            // 尝试使用 Trace 处理器（如果可用且内存充足且框架已就绪）
            if (!$lowMemory && self::canUseTraceHandler() && self::isFrameworkReady()) {
                self::handleWithTrace($exception);
            } else {
                // 使用紧急渲染器（低内存模式下使用简化渲染）
                $code = self::errorTypeToHttpCode($error['type']);
                if ($lowMemory) {
                    self::renderMinimalError($exception, $code);
                } else {
                    EmergencyRenderer::render($exception, $code);
                }
            }
        } catch (Throwable $e) {
            // 如果连渲染都失败了，使用最后兜底方案
            self::lastResortOutput($e->getMessage());
        } finally {
            self::$isHandling = false;
        }

        exit(1);
    }

    /**
     * 处理引导阶段异常
     *
     * 此方法由 TraceServiceProvider 在注册时调用
     * 用于处理 Laravel 启动过程中的异常
     *
     * @param Throwable $exception
     * @return void
     */
    public static function handleBootstrapException(Throwable $exception): void
    {
        // 防止递归
        if (self::$isHandling || self::$handledCount >= self::$maxHandleCount) {
            return;
        }

        // 临时关闭 PHP 错误显示
        @ini_set('display_errors', '0');
        error_reporting(0);

        self::$isHandling = true;
        self::$handledCount++;

        try {
            // 记录日志
            EmergencyRenderer::logError($exception, 'Bootstrap Exception Handler');

            // 尝试使用 Trace 处理器（如果可用且框架已就绪）
            if (self::canUseTraceHandler() && self::isFrameworkReady()) {
                self::handleWithTrace($exception);
            } else {
                // 使用紧急渲染器
                $code = self::getHttpCode($exception);
                EmergencyRenderer::render($exception, $code);
            }
        } catch (Throwable $e) {
            // 如果连渲染都失败了
            EmergencyRenderer::render($e, 500);
        } finally {
            self::$isHandling = false;
        }

        exit(1);
    }

    /**
     * 处理任意异常（供外部调用）
     *
     * @param Throwable $exception
     * @return void
     */
    public static function handleException(Throwable $exception): void
    {
        // 防止递归
        if (self::$isHandling || self::$handledCount >= self::$maxHandleCount) {
            return;
        }

        // 临时关闭 PHP 错误显示
        @ini_set('display_errors', '0');
        error_reporting(0);

        self::$isHandling = true;
        self::$handledCount++;

        try {
            // 记录日志
            EmergencyRenderer::logError($exception, 'Exception Handler');

            // 检查内存
            $lowMemory = self::isLowMemory();

            // 尝试使用 Trace 处理器（需框架已就绪）
            if (!$lowMemory && self::canUseTraceHandler() && self::isFrameworkReady()) {
                self::handleWithTrace($exception);
            } else {
                // 使用紧急渲染器
                $code = self::getHttpCode($exception);
                if ($lowMemory) {
                    self::renderMinimalError($exception, $code);
                } else {
                    EmergencyRenderer::render($exception, $code);
                }
            }
        } catch (Throwable $e) {
            // 如果连渲染都失败了
            self::lastResortOutput($e->getMessage());
        } finally {
            self::$isHandling = false;
        }

        exit(1);
    }

    /**
     * 检查内存是否不足
     *
     * @return bool
     */
    private static function isLowMemory(): bool
    {
        try {
            $memoryLimit = ini_get('memory_limit');
            if ($memoryLimit === '-1' || trim((string) $memoryLimit) === '') {
                return false; // 无限制
            }

            $memoryLimitBytes = self::parseMemoryLimit((string) $memoryLimit);
            if ($memoryLimitBytes <= 0) {
                return false; // 无法解析或无限制，视为内存充足
            }

            $currentUsage = memory_get_usage(true);
            $available = $memoryLimitBytes - $currentUsage;

            return $available < self::$memoryThreshold;
        } catch (Throwable) {
            return false; // 默认认为内存充足
        }
    }

    /**
     * 解析内存限制字符串为字节数
     *
     * @param string $limit
     * @return int
     */
    private static function parseMemoryLimit(string $limit): int
    {
        $limit = trim($limit);

        // 空字符串或无法解析的值，返回 -1（视为无限制）
        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $last = strtolower($limit[strlen($limit) - 1]);
        $value = (int) $limit;

        return match ($last) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value > 0 ? $value : -1,
        };
    }

    /**
     * 渲染极简错误（低内存模式下）
     *
     * @param Throwable $exception
     * @param int $code
     * @return void
     */
    private static function renderMinimalError(Throwable $exception, int $code): void
    {
        // 临时关闭 PHP 错误显示
        @ini_set('display_errors', '0');
        error_reporting(0);

        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/html; charset=utf-8');
        }

        $safeMessage = htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
        $isDebug = self::isDebugMode();

        // 极简 HTML，占用最少内存
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Error ', $code, '</title><style>body{font-family:system-ui,sans-serif;background:#f5f5f5;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:20px}.box{background:#fff;padding:40px;border-radius:8px;box-shadow:0 2px 10px rgba(0,0,0,.1);text-align:center;max-width:400px}.code{font-size:48px;font-weight:700;color:#e53e3e;margin-bottom:10px}.msg{color:#666;margin:20px 0}.btn{background:#667eea;color:#fff;padding:10px 20px;text-decoration:none;border-radius:4px;display:inline-block}</style></head><body><div class="box"><div class="code">', $code, '</div><h2>System Error</h2><p class="msg">', $safeMessage, '</p><a href="/" class="btn">返回首页</a></div></body></html>';
    }

    /**
     * 检查 Laravel 处理器是否已激活
     *
     * @return bool
     */
    private static function isLaravelHandlerActive(): bool
    {
        try {
            // 若响应头已发送，说明 Laravel 已经接管并处理了异常/请求
            if (function_exists('headers_sent') && headers_sent()) {
                return true;
            }

            // Laravel 已启动完成且异常处理器已绑定，说明框架处理链已接管；
            // 但若该处理器是 Trace 包装器且本次渲染失败（TraceExceptionHandler::rendering），
            // 仍需要由兜底处理器输出，不能直接放弃
            if (self::$laravelBooted && function_exists('app')
                && app()->bound(\Illuminate\Contracts\Debug\ExceptionHandler::class)
            ) {
                $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
                if ($handler instanceof TraceExceptionHandler && $handler->isRendering()) {
                    return false;
                }
                return true;
            }

            // 注意：禁止调用 set_exception_handler(null) 来探测处理器是否存在，
            // 那会移除当前活跃的 Laravel 异常处理器（致命副作用），
            // 在 shutdown 阶段可能导致异常处理器丢失、错误页面无法渲染。
            // 此处仅依据响应头是否已发送来判断，避免破坏 Laravel 的异常链条。
            return false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 判断框架（容器、视图、响应工厂）是否已就绪，未就绪时放弃使用 Trace 的 Laravel 专属渲染
     */
    private static function isFrameworkReady(): bool
    {
        try {
            if (! function_exists('app') || ! function_exists('response')) {
                return false;
            }
            $app = app();
            return is_object($app) && method_exists($app, 'bound') && $app->bound('view') && $app->bound('router');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 判断是否可以使用 Trace 处理器
     */
    private static function canUseTraceHandler(): bool
    {
        try {
            // 检查容器是否可用
            if (!function_exists('app')) {
                return false;
            }

            $app = app();

            // 检查 trace 服务是否绑定
            if (!$app->bound('trace')) {
                return false;
            }

            // 获取 trace 实例
            $trace = app('trace');

            // 检查必要的方法是否存在
            if (!method_exists($trace, 'initError') || !method_exists($trace, 'respJson')) {
                return false;
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 使用 Trace 处理器处理异常
     */
    private static function handleWithTrace(Throwable $exception): void
    {
        try {
            $trace = app('trace');
            $trace->initError($exception);

            // 判断请求类型
            $isAjax = self::isAjaxRequest();
            $isDebug = self::isDebugMode();

            if ($isDebug && !$isAjax && self::isFrameworkReady()) {
                // 调试模式返回详细错误
                $response = $trace->debug($exception);
            } elseif ($isAjax) {
                $response = $trace->respJson($trace::$message, $trace::$code);
            } else {
                // 尝试使用 Blade 视图
                $response = self::renderWithBlade($trace::$message, $trace::$code, $exception);
            }

            // 输出响应（仅输出一次，避免 renderWithBlade 内部重复 send）
            if (is_object($response) && method_exists($response, 'send')) {
                $response->send();
            } elseif (is_string($response)) {
                echo $response;
            }
        } catch (Throwable $e) {
            // 如果 Trace 处理失败，降级到紧急渲染
            EmergencyRenderer::render($e, 500);
        }
    }

    /**
     * 使用 Blade 视图渲染错误页面
     *
     * @param string $message
     * @param int $code
     * @param Throwable $exception
     * @return mixed
     */
    private static function renderWithBlade(string $message, int $code, Throwable $exception): mixed
    {
        try {
            // 检查视图系统是否可用 - 多重检查确保安全性
            if (!function_exists('view') || !function_exists('app') || !app()->bound('view')) {
                // 降级到 respView
                if (self::canUseTraceHandler()) {
                    $trace = app('trace');
                    $response = $trace->respView($message, $code);
                    if (is_object($response) && method_exists($response, 'send')) {
                        $response->send();
                    }
                    return $response;
                }
                // 如果连 Trace 处理器都不可用，使用紧急渲染器
                EmergencyRenderer::render($exception, $code);
                exit(1);
            }

            // 获取视图工厂实例
            $view = app('view');

            // 检查 trace 命名空间是否已注册
            $hasTraceNamespace = false;
            try {
                $namespaces = $view->getFinder()->getHints();
                $hasTraceNamespace = isset($namespaces['trace']);
            } catch (\Throwable $e) {
                // 无法获取命名空间信息，继续尝试
            }

            // 如果 trace 命名空间未注册，尝试动态注册
            if (!$hasTraceNamespace) {
                $traceViewPath = __DIR__ . '/../Resources/views';
                if (is_dir($traceViewPath)) {
                    $view->addNamespace('trace', $traceViewPath);
                }
            }

            // 按优先级尝试使用不同的视图
            $viewPriorities = [
                'trace::errors.unified',    // 新的统一视图（宿主自定义）
                'trace::errors.error',      // 通用错误视图（宿主自定义）
                'trace::errors.generic',    // 兼容旧版本（宿主自定义）
                'trace::error',             // 包内置错误视图
                'trace::debug',             // 包内置调试视图
            ];

            foreach ($viewPriorities as $viewName) {
                if ($view->exists($viewName)) {
                    $response = response()->view($viewName, [
                        'code' => $code,
                        'message' => $message,
                        'exception' => $exception,
                        'isDebug' => self::isDebugMode(),
                        'requestId' => self::generateRequestId(),
                        'timestamp' => date('Y-m-d H:i:s'),
                    ], $code);

                    // 确保响应被正确发送
                    if (is_object($response) && method_exists($response, 'send')) {
                        $response->send();
                    }
                    return $response;
                }
            }

            // 降级到 respView
            if (self::canUseTraceHandler()) {
                $trace = app('trace');
                $response = $trace->respView($message, $code);
                if (is_object($response) && method_exists($response, 'send')) {
                    $response->send();
                }
                return $response;
            }

            // 最终兜底：使用紧急渲染器
            EmergencyRenderer::render($exception, $code);
            exit(1);
        } catch (Throwable $e) {
            // 如果视图渲染失败，记录错误并使用紧急渲染器
            EmergencyRenderer::logError($e, 'FallbackExceptionHandler::renderWithBlade');
            EmergencyRenderer::render($exception, $code);
            exit(1);
        }
    }

    /**
     * 生成请求 ID
     */
    private static function generateRequestId(): string
    {
        try {
            // 尝试使用随机字节生成更安全的请求ID
            if (function_exists('random_bytes')) {
                return substr(bin2hex(random_bytes(8)), 0, 12);
            }
        } catch (Throwable) {
            // 回退到传统方式
        }
        return substr(md5(uniqid('', true)), 0, 12);
    }

    /**
     * 判断是否为致命错误类型
     */
    private static function isFatalErrorType(int $type): bool
    {
        // 包含 PHP 8+ 新增的错误类型
        $fatalTypes = [
            E_ERROR,
            E_PARSE,
            E_CORE_ERROR,
            E_COMPILE_ERROR,
            E_USER_ERROR,
        ];

        // PHP 8.0+ 新增的错误类型
        if (defined('E_STRICT') && PHP_VERSION_ID >= 80000) {
            // PHP 8+ 将 E_STRICT 合并到其他错误类型中
        }

        return in_array($type, $fatalTypes, true);
    }

    /**
     * 将错误类型转换为 HTTP 状态码
     */
    private static function errorTypeToHttpCode(int $type): int
    {
        return match ($type) {
            E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR => 500,
            default => 500,
        };
    }

    /**
     * 获取异常对应的 HTTP 状态码
     */
    private static function getHttpCode(Throwable $exception): int
    {
        // 检查是否为 HTTP 异常
        if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            $statusCode = $exception->getStatusCode();
            return is_int($statusCode) ? $statusCode : 500;
        }

        // 检查异常代码是否在有效范围内（Throwable::getCode() 可能返回 string）
        $rawCode = $exception->getCode();
        $code = is_int($rawCode) ? $rawCode : (is_string($rawCode) && ctype_digit(trim($rawCode)) ? (int) trim($rawCode) : 0);
        if ($code >= 100 && $code < 600) {
            return $code;
        }

        // 根据异常类型推断状态码
        $class = get_class($exception);
        return match (true) {
            str_contains($class, 'NotFound') => 404,
            str_contains($class, 'Unauthorized') => 401,
            str_contains($class, 'Forbidden') => 403,
            str_contains($class, 'Validation') => 422,
            str_contains($class, 'MethodNotAllowed') => 405,
            default => 500,
        };
    }

    /**
     * 判断是否为 AJAX 请求
     */
    private static function isAjaxRequest(): bool
    {
        $xRequestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        if (strtolower($xRequestedWith) === 'xmlhttprequest') {
            return true;
        }

        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        return str_contains($accept, 'application/json');
    }

    /**
     * 判断是否处于调试模式
     */
    private static function isDebugMode(): bool
    {
        try {
            if (function_exists('config')) {
                $configured = config('app.debug');
                if (is_bool($configured)) {
                    return $configured;
                }
            }
        } catch (Throwable) {
        }

        // 多维度检查调试模式，与 bootstrap.php _t_dbg() 保持一致
        $debug = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? getenv('APP_DEBUG') ?? false;

        if (is_string($debug)) {
            return in_array(strtolower($debug), ['true', '1', 'yes', 'on'], true);
        }

        return (bool) $debug;
    }

    /**
     * 最后的输出方案（当所有其他方案都失败时）
     *
     * 优先尝试使用 Blade 视图，失败时使用极简内联 HTML
     */
    private static function lastResortOutput(string $message): void
    {
        // 清除输出缓冲（保留最底层的宿主/测试框架缓冲）
        $floor = self::$obFloor ?? (self::$obFloor = ob_get_level());
        $level = ob_get_level();
        $guard = 0;
        while ($level > $floor && $guard < 10) {
            @ob_end_clean();
            $newLevel = ob_get_level();
            if ($newLevel === $level) {
                break;
            }
            $level = $newLevel;
            $guard++;
        }

        // 临时关闭 PHP 错误显示
        @ini_set('display_errors', '0');
        error_reporting(0);

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }

        $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        // 尝试使用 Blade 视图
        try {
            if (function_exists('view') && function_exists('app') && app()->bound('view')) {
                $view = app('view');
                $viewPath = __DIR__ . '/../Resources/views';

                // 确保 trace 命名空间已注册
                if (is_dir($viewPath)) {
                    try {
                        $namespaces = $view->getFinder()->getHints();
                        if (!isset($namespaces['trace'])) {
                            $view->addNamespace('trace', $viewPath);
                        }
                    } catch (\Throwable $e) {
                        $view->addNamespace('trace', $viewPath);
                    }
                }

                // 尝试使用 error 视图
                if ($view->exists('trace::error')) {
                    echo $view->make('trace::error', [
                        'code' => 500,
                        'title' => 'System Error',
                        'message' => $safeMessage,
                    ])->render();
                    return;
                }
            }
        } catch (\Throwable $e) {
            // Blade 失败，使用内联模板
        }

        // 最终兜底：极简内联 HTML
        echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Error - 500</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .container { background: rgba(255,255,255,0.98); border-radius: 20px; box-shadow: 0 20px 60px rgba(0,0,0,0.3); max-width: 500px; width: 100%; padding: 40px; text-align: center; }
        .code { font-size: 72px; font-weight: bold; color: #e53e3e; margin-bottom: 15px; }
        .title { font-size: 22px; color: #2d3748; margin-bottom: 15px; }
        .message { font-size: 15px; color: #718096; margin-bottom: 25px; line-height: 1.6; word-break: break-word; }
        .btn { display: inline-block; padding: 12px 28px; border-radius: 8px; text-decoration: none; font-size: 14px; background: #667eea; color: white; }
    </style>
</head>
<body>
    <div class="container">
        <div class="code">500</div>
        <h1 class="title">System Error</h1>
        <p class="message">{$safeMessage}</p>
        <a href="/" class="btn">返回首页</a>
    </div>
</body>
</html>
HTML;
    }
}
