<?php

namespace zxf\Trace;

/**
 * 死循环防护器
 *
 * 用途：检测和防止 Laravel 11+ 项目中的死循环和特殊异常情况
 *
 * 功能：
 * 1. 检测递归调用深度，防止无限递归
 * 2. 监控执行时间和内存使用
 * 3. 处理超时和内存耗尽错误
 * 4. 提供安全的错误恢复机制
 */
class InfiniteLoopGuard
{
    /**
     * 递归调用栈深度跟踪
     */
    private static array $callStack = [];

    /**
     * 最大递归深度
     */
    private static int $maxRecursionDepth = 50;

    /**
     * 方法调用计数器
     */
    private static array $methodCallCount = [];

    /**
     * 最大方法调用次数
     */
    private static int $maxMethodCalls = 1000;

    /**
     * 开始时间
     */
    private static ?float $startTime = null;

    /**
     * 最大执行时间（秒）
     */
    private static float $maxExecutionTime = 30.0;

    /**
     * 是否已注册 shutdown 处理
     */
    private static bool $shutdownRegistered = false;

    /**
     * 初始输出缓冲层级（清理时保留宿主/测试框架自身的缓冲层）
     */
    private static ?int $obFloor = null;

    /**
     * 初始化防护器
     */
    public static function init(): void
    {
        if (self::$startTime === null) {
            self::$startTime = microtime(true);
        }

        // 注册 shutdown 函数来处理超时/内存错误（只注册一次）
        if (! self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'handleShutdown']);
            self::$shutdownRegistered = true;
        }

        // 内存告警：仅记录日志，不中断执行（真正耗尽由 handleShutdown 处理）
        $memoryLimit = self::getMemoryLimitBytes();
        if ($memoryLimit > 0 && function_exists('memory_get_usage')) {
            $safeLimit = $memoryLimit - (5 * 1024 * 1024);
            $currentMemory = memory_get_usage(true);
            if ($safeLimit > 0 && $currentMemory > $safeLimit * 0.95) {
                @error_log('[InfiniteLoopGuard] 内存使用接近限制: ' . $currentMemory . ' / ' . $memoryLimit);
            }
        }
    }

    /**
     * 进入方法（增加调用计数）
     *
     * @param string $method 方法名
     * @return bool 是否允许继续执行
     */
    public static function enter(string $method): bool
    {
        self::init();

        // 检查递归深度
        $depth = count(self::$callStack);
        if ($depth >= self::$maxRecursionDepth) {
            self::triggerEmergencyResponse("递归深度超过限制: {$method}", 500);
            return false;
        }

        // 检查方法调用次数
        if (! isset(self::$methodCallCount[$method])) {
            self::$methodCallCount[$method] = 0;
        }
        self::$methodCallCount[$method]++;

        if (self::$methodCallCount[$method] > self::$maxMethodCalls) {
            self::triggerEmergencyResponse("方法调用次数超过限制: {$method}", 500);
            return false;
        }

        // 检查执行时间
        if (self::$startTime !== null) {
            $elapsed = microtime(true) - self::$startTime;
            if ($elapsed > self::$maxExecutionTime) {
                self::triggerEmergencyResponse('执行时间超过限制', 504);
                return false;
            }
        }

        // 压入调用栈
        self::$callStack[] = [
            'method' => $method,
            'time' => microtime(true),
        ];

        return true;
    }

    /**
     * 退出方法
     */
    public static function exit(): void
    {
        array_pop(self::$callStack);
    }

    /**
     * 执行方法（自动包装进入和退出）
     *
     * @param  string  $method  方法名
     * @param  callable  $callback  要执行的回调
     * @param  mixed  ...$args  参数
     * @return mixed
     */
    public static function execute(string $method, callable $callback, ...$args)
    {
        if (! self::enter($method)) {
            throw new \RuntimeException("死循环防护: {$method} 被阻止");
        }

        try {
            return $callback(...$args);
        } finally {
            self::exit();
        }
    }

    /**
     * 处理 shutdown（超时/内存错误）
     */
    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error === null) {
            return;
        }

        // 只处理致命错误
        $fatalErrors = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (! in_array($error['type'], $fatalErrors, true)) {
            return;
        }

        // 检查是否是内存耗尽或超时
        $isMemoryError = str_contains($error['message'], 'Allowed memory size');
        $isTimeoutError = str_contains($error['message'], 'Maximum execution time');

        if (! $isMemoryError && ! $isTimeoutError) {
            return;
        }

        // 若已有其他处理器渲染了错误页（输出已发送），不覆盖
        if (headers_sent()) {
            return;
        }

        $code = $isMemoryError ? 507 : 504;
        $message = $isMemoryError ? '服务器内存不足' : '请求处理超时';

        // 清除输出缓冲
        self::cleanOutputBuffers();

        // 发送错误响应
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');

        echo self::getMinimalErrorHtml($code, $message);
    }

    /**
     * 获取最小化的错误 HTML（深蓝科技风，与 yoc error.html 同风格，静态无动画）
     *
     * 模板位于 Resources/views/errors/loop-guard.html。
     */
    private static function getMinimalErrorHtml(int $code, string $message): string
    {
        if ($code < 100 || $code > 599) {
            $code = 500;
        }
        $renderer = \zxf\Trace\Helpers\ErrorPageRenderer::class;

        if (class_exists($renderer)) {
            $html = $renderer::loopGuard([
                'safeMessage' => $message,
                'code' => $code,
            ]);
            if (is_string($html) && $html !== '') {
                return $html;
            }
        }

        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>' . $safeMessage
            . '</title></head><body style="background:#0b1a2b;color:#e0f0ff;text-align:center;padding:60px">'
            . '<h1>' . $code . '</h1><p>' . $safeMessage . '</p></body></html>';
    }

    /**
     * 触发紧急响应
     */
    private static function triggerEmergencyResponse(string $reason, int $code): void
    {
        // 清除所有输出缓冲
        self::cleanOutputBuffers();

        if (! headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/html; charset=utf-8');
        }

        $html = self::getMinimalErrorHtml($code, $reason);
        echo $html;

        // 记录错误
        error_log("[InfiniteLoopGuard] {$reason}");

        exit(1);
    }

    /**
     * 清除输出缓冲
     */
    private static function cleanOutputBuffers(): void
    {
        if (self::$obFloor === null) {
            self::$obFloor = ob_get_level();
        }
        $level = ob_get_level();
        $guard = 0;
        while ($level > self::$obFloor && $guard < 10) {
            @ob_end_clean();
            $newLevel = ob_get_level();
            if ($newLevel === $level) {
                break;
            }
            $level = $newLevel;
            $guard++;
        }
    }

    /**
     * 获取内存限制（字节）
     */
    private static function getMemoryLimitBytes(): int
    {
        return \zxf\Trace\Helpers\EnvHelper::memoryLimitBytes();
    }

    /**
     * 重置所有计数器
     */
    public static function reset(): void
    {
        self::$callStack = [];
        self::$methodCallCount = [];
        self::$startTime = null;
    }

    /**
     * 设置最大递归深度
     */
    public static function setMaxRecursionDepth(int $depth): void
    {
        self::$maxRecursionDepth = max(1, $depth);
    }

    /**
     * 设置最大执行时间
     */
    public static function setMaxExecutionTime(float $seconds): void
    {
        self::$maxExecutionTime = max(0.1, $seconds);
    }
}
