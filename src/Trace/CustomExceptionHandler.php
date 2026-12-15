<?php

namespace zxf\Trace;

use Closure;
use Illuminate\Foundation\Configuration\Exceptions;
use zxf\Trace\EmergencyRenderer;

/**
 * Laravel 11+ 自定义异常处理配置类
 *
 * 用途：
 * 在 bootstrap/app.php 的 withExceptions() 中调用，用于配置自定义异常处理逻辑
 *
 * 使用示例：
 * ->withExceptions(function (Exceptions $exceptions): void {
 *     \zxf\Trace\CustomExceptionHandler::handle($exceptions, function ($code, $message, $exception) {
 *         if ($code == 401) {
 *             return redirect()->route('login');
 *         }
 *         return null;
 *     }, [401]);
 * })
 */
class CustomExceptionHandler
{
    /**
     * 标记是否已初始化，防止重复初始化
     */
    private static bool $initialized = false;

    /**
     * 存储的自定义回调
     */
    private static ?Closure $storedCallback = null;

    /**
     * 存储的自定义处理错误码
     */
    private static array $storedCustomHandleCode = [];

    /**
     * 存储的不报告异常列表
     */
    private static array $storedDontReport = [];

    /**
     * 初始化 Laravel 11+ 异常处理配置
     *
     * 功能说明：
     * 1. 设置自定义异常回调函数（例如处理 401 时重定向到登录页）
     * 2. 配置不需要报告的异常列表
     * 3. 确保异常只被报告一次（通过 dontReportDuplicates）
     * 4. 防止重复初始化
     *
     * @param  Exceptions  $exceptions  Laravel 11+ 异常配置对象
     * @param  Closure|null  $customHandleCallback  自定义处理回调，参数：($code, $message, $exception)
     * @param  array  $customHandleCode  需要执行回调的错误码列表，为空表示所有错误码都触发回调
     * @param  array  $dontReport  不需要被报告的异常类列表
     */
    public static function handle(Exceptions $exceptions, ?Closure $customHandleCallback = null, array $customHandleCode = [], array $dontReport = []): void
    {
        // 防止重复初始化
        if (self::$initialized) {
            // 如果已经初始化，只更新回调配置
            self::updateCallbackConfig($customHandleCallback, $customHandleCode, $dontReport);
            return;
        }

        // 记录配置
        self::$storedCallback = $customHandleCallback;
        self::$storedCustomHandleCode = $customHandleCode;
        self::$storedDontReport = $dontReport;

        // 执行初始化（回调内部延迟解析 trace 实例，不再依赖注册顺序）；
        // 若 trace 服务尚未绑定，服务提供者稍后会绑定，回调在异常发生时仍可取到
        self::performInitialization($exceptions);
    }

    /**
     * 执行实际初始化
     *
     * @param  Exceptions  $exceptions
     * @return void
     */
    private static function performInitialization(Exceptions $exceptions): void
    {
        // 去重复报告的异常，确保单个实例的异常只被报告一次
        $exceptions->dontReportDuplicates();

        // 注册渲染回调（延迟到回调内部解析 trace 实例：
        // 服务提供者可能晚于该配置回调执行，提前从容器取实例会拿到不完整的 Handle）
        $exceptions->render(function (\Throwable $e, $request) {
            if (! app()->bound('trace')) {
                return null;
            }
            $trace = app('trace');
            if (! $trace instanceof Handle) {
                return null;
            }

            return self::handleExceptionRender($request, $e, $trace);
        });

        // 注册报告回调
        $exceptions->report(function (\Throwable $e) {
            if (! app()->bound('trace')) {
                return false;
            }
            $trace = app('trace');
            if (! $trace instanceof Handle) {
                return false;
            }

            return self::handleExceptionReport($e, $trace);
        });

        // 设置自定义回调与不报告列表需要 Handle 实例；若尚未绑定则延迟到首次异常处理时生效
        if (app()->bound('trace')) {
            $trace = app('trace');
            if ($trace instanceof Handle) {
                if (self::$storedCallback !== null) {
                    $trace->setCustomCallbackHandel(self::$storedCallback, self::$storedCustomHandleCode);
                }
                if (! empty(self::$storedDontReport)) {
                    $trace->setDontReport(self::$storedDontReport);
                }
            }
        }

        // 标记为已初始化
        self::$initialized = true;
    }

    /**
     * 延迟注册处理器（当 trace 服务尚未绑定时）
     *
     * @param  Exceptions  $exceptions
     * @return void
     */
    private static function registerDeferredHandler(Exceptions $exceptions): void
    {
        // 使用容器解析事件监听，等待服务就绪
        $exceptions->render(function (\Throwable $e, $request) {
            if (app()->bound('trace')) {
                /** @var \zxf\Trace\Handle $trace */
                $trace = app('trace');
                if ($trace instanceof Handle) {
                    return self::handleExceptionRender($request, $e, $trace);
                }
            }
            return null;
        });

        $exceptions->report(function (\Throwable $e) {
            if (app()->bound('trace')) {
                $trace = app('trace');
                if ($trace instanceof Handle) {
                    return self::handleExceptionReport($e, $trace);
                }
            }
            return false;
        });
    }

    /**
     * 更新回调配置（在重复调用时）
     *
     * @param  Closure|null  $customHandleCallback
     * @param  array  $customHandleCode
     * @param  array  $dontReport
     * @return void
     */
    private static function updateCallbackConfig(?Closure $customHandleCallback, array $customHandleCode, array $dontReport): void
    {
        if (! app()->bound('trace')) {
            return;
        }

        /** @var \zxf\Trace\Handle $trace */
        $trace = app('trace');

        // 更新存储的配置
        if ($customHandleCallback !== null) {
            self::$storedCallback = $customHandleCallback;
            $trace->setCustomCallbackHandel($customHandleCallback, $customHandleCode);
        }

        if (! empty($dontReport)) {
            self::$storedDontReport = array_merge(self::$storedDontReport, $dontReport);
            $trace->setDontReport(self::$storedDontReport);
        }
    }

    /**
     * 处理异常渲染
     *
     * @param  mixed  $request
     * @param  \Throwable  $e
     * @param  Handle  $trace
     * @return mixed
     */
    private static function handleExceptionRender($request, \Throwable $e, Handle $trace)
    {
        try {
            // 始终为当前异常初始化错误信息，避免复用上一次异常的静态状态
            $trace->initError($e);

            // 运行自定义闭包回调
            $callbackResult = $trace->runCallbackHandle($e);
            if ($callbackResult instanceof \Symfony\Component\HttpFoundation\Response) {
                return $callbackResult;
            }

            // 模块自定义异常处理（Handle::handleModulesCustomException 内部已按返回值类型处理）
            if ($trace->hasModuleCustomException()) {
                $moduleResponse = $trace->handleModulesCustomException($e, $request);
                if ($moduleResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                    return $moduleResponse;
                }
            }

            // 判断是否 AJAX / API 请求
            $isAjaxRequest = false;
            if (is_object($request)) {
                if (method_exists($request, 'expectsJson') && $request->expectsJson()) {
                    $isAjaxRequest = true;
                } elseif (method_exists($request, 'is') && $request->is('api/*')) {
                    $isAjaxRequest = true;
                } elseif (method_exists($request, 'isMethod') && ! $request->isMethod('get')) {
                    $isAjaxRequest = true;
                }
            }
            if ($e instanceof \Illuminate\Validation\ValidationException || $e instanceof \Illuminate\Auth\AuthenticationException) {
                $isAjaxRequest = true;
            }

            $message = (string) ($trace::$message ?? '');
            $code = (int) ($trace::$code ?? 500);

            // CLI + 非 API 请求：纯文本输出（与 TraceExceptionHandler 保持一致）
            if (PHP_SAPI === 'cli' && ! $isAjaxRequest) {
                return $trace->respText($message, $code);
            }

            // 调试模式下返回详细错误信息
            if (self::isDebugEnabled() && ! $isAjaxRequest) {
                return $trace->debug($e);
            }

            // 非调试模式下返回友好错误响应
            if ($isAjaxRequest) {
                return $trace->respJson($message, $code);
            }

            return $trace->respView($message, $code);

        } catch (\Throwable $err) {
            // 如果 Trace 处理失败，使用兜底渲染器并返回 Response，
            // 不再 exit(1)，避免破坏框架的异常链与响应生命周期
            EmergencyRenderer::logError($err, 'CustomExceptionHandler::handleExceptionRender');

            $code = self::resolveStatusCode($e, $trace);
            try {
                return EmergencyRenderer::makeResponse($e, $code);
            } catch (\Throwable) {
                return new \Illuminate\Http\Response('Server Error', 500, ['Content-Type' => 'text/plain; charset=utf-8']);
            }
        }
    }

    /**
     * 判断是否开启调试模式（配置系统异常时默认关闭）
     */
    private static function isDebugEnabled(): bool
    {
        try {
            return (bool) config('app.debug', false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 解析异常对应的 HTTP 状态码（状态码可能为 string，必须归一化）
     */
    private static function resolveStatusCode(\Throwable $e, ?Handle $trace = null): int
    {
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            $status = (int) $e->getStatusCode();
            if ($status >= 100 && $status <= 599) {
                return $status;
            }
        }

        if ($trace instanceof Handle) {
            $status = $trace->normalizeHttpCode($trace::$code ?? 500);
            if ($status >= 100 && $status <= 599) {
                return $status;
            }
        }

        $code = $trace instanceof Handle ? $trace->normalizeExceptionCode($e->getCode()) : (is_int($e->getCode()) ? $e->getCode() : 0);
        if ($code >= 100 && $code <= 599) {
            return $code;
        }

        return 500;
    }

    /**
     * 处理异常报告
     *
     * @param  \Throwable  $e
     * @param  Handle  $trace
     * @return bool
     */
    private static function handleExceptionReport(\Throwable $e, Handle $trace): bool
    {
        try {
            // 始终为当前异常初始化错误信息，避免复用上一次异常的静态状态
            $trace->initError($e);

            // 写入日志
            $trace->writeLog($e);

            // 返回 false 表示继续执行其他报告处理
            return false;

        } catch (\Throwable $err) {
            if (self::isDebugEnabled()) {
                error_log('[Trace] Exception report error: ' . $err->getMessage());
            }
            return false;
        }
    }

    /**
     * 重置初始化状态（用于测试）
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$initialized = false;
        self::$storedCallback = null;
        self::$storedCustomHandleCode = [];
        self::$storedDontReport = [];
    }

    /**
     * 检查是否已初始化
     *
     * @return bool
     */
    public static function isInitialized(): bool
    {
        return self::$initialized;
    }
}
