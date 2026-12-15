<?php

namespace zxf\Trace;

/**
 * 紧急错误渲染器
 *
 * 用途：当 Laravel 框架完全无法工作时（如引导阶段异常、致命错误），
 * 提供独立的错误渲染能力，不依赖任何框架功能。
 *
 * 特点：
 * 1. 零依赖 - 不依赖 Laravel 的任何组件
 * 2. 原生 PHP - 使用最基础的 PHP 函数
 * 3. 防递归 - 防止错误处理过程中再次出错
 * 4. 多格式 - 支持 HTML、JSON、纯文本输出
 */
class EmergencyRenderer
{
    /**
     * 标记是否正在渲染，防止递归
     */
    private static bool $isRendering = false;

    /**
     * 是否已经发送过响应，防止重复输出
     */
    private static bool $responseSent = false;

    /**
     * 初始输出缓冲层级（清理时保留宿主/测试框架自身的缓冲层）
     */
    protected static ?int $obFloor = null;

    /**
     * 构建紧急错误响应对象（不直接 echo / header，可供上层作为 Response 返回）
     *
     * 与 render() 的区别：本方法不修改全局输出状态、不清空缓冲区，
     * 适合在 Laravel 异常处理链中作为兜底 Response 返回。
     *
     * @param \Throwable|string $error 异常对象或错误消息
     * @param int $code HTTP 状态码
     * @param string|null $format 强制格式 (html|json|text)，null 则自动检测
     * @return \Illuminate\Http\Response
     */
    public static function makeResponse(\Throwable|string $error, int $code = 500, ?string $format = null): \Illuminate\Http\Response
    {
        if ($code < 100 || $code > 599) {
            $code = 500;
        }

        $errorInfo = self::extractErrorInfo($error);
        $message = self::getPublicMessage($errorInfo['message'], $code);
        $format ??= self::detectFormat();
        if (! in_array($format, ['html', 'json', 'text'], true)) {
            $format = 'html';
        }

        $headers = ['Content-Type' => match ($format) {
            'json' => 'application/json; charset=utf-8',
            'text' => 'text/plain; charset=utf-8',
            default => 'text/html; charset=utf-8',
        }];

        if ($format === 'json') {
            $payload = [
                'success' => false,
                'code' => $code,
                'message' => $message,
                'meta' => [
                    'request_id' => self::generateRequestId(),
                    'timestamp' => date('c'),
                    'php' => PHP_VERSION,
                ],
            ];
            if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
                $payload['debug'] = [
                    'type' => $errorInfo['type'],
                    'original_message' => $errorInfo['message'],
                    'file' => $errorInfo['file'],
                    'line' => $errorInfo['line'],
                    'trace' => array_filter(explode("\n", $errorInfo['trace'])),
                ];
            }

            return new \Illuminate\Http\Response(
                \zxf\Trace\Helpers\JsonRenderer::encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                $code,
                $headers
            );
        }

        if ($format === 'text') {
            $body = "Error {$code}: {$message}";
            return new \Illuminate\Http\Response($body, $code, $headers);
        }

        $body = self::buildDeepBlueFallbackHtml($message, $code, self::getErrorTitle($code), '/', \zxf\Trace\Helpers\EnvHelper::isDebug());

        return new \Illuminate\Http\Response($body, $code, $headers);
    }

    /**
     * 渲染紧急错误响应
     *
     * @param \Throwable|string $error 异常对象或错误消息
     * @param int $code HTTP 状态码
     * @param string|null $format 强制格式 (html|json|text)，null 则自动检测
     * @return void
     */
    public static function render(\Throwable|string $error, int $code = 500, ?string $format = null): void
    {
        // 防止递归调用
        if (self::$isRendering || self::$responseSent) {
            return;
        }

        // 验证状态码范围
        if ($code < 100 || $code > 599) {
            $code = 500;
        }

        self::$isRendering = true;

        // ★ 临时关闭 PHP 错误显示，防止渲染过程被污染
        $originalDisplayErrors = ini_get('display_errors');
        $originalErrorReporting = error_reporting();
        @ini_set('display_errors', '0');
        error_reporting(0);

        try {
            // 清除所有输出缓冲
            self::cleanOutputBuffers();

            // 如果 headers 还没发送，设置 HTTP 状态码和内容类型
            if (! headers_sent()) {
                http_response_code($code);
            }

            // 自动检测格式
            if ($format === null) {
                $format = self::detectFormat();
            }

            // 验证格式
            if (!in_array($format, ['html', 'json', 'text'], true)) {
                $format = 'html';
            }

            // 获取错误信息
            $errorInfo = self::extractErrorInfo($error);

            // 根据格式渲染响应
            switch ($format) {
                case 'json':
                    self::renderJson($errorInfo, $code);
                    break;
                case 'text':
                    self::renderText($errorInfo, $code);
                    break;
                case 'html':
                default:
                    self::renderHtml($errorInfo, $code);
                    break;
            }

            self::$responseSent = true;

        } catch (\Throwable $e) {
            // 渲染失败时重置标记，允许后续重试兜底
            self::$responseSent = false;
            // 如果连紧急渲染都失败了，使用最后的兜底方案
            try {
                self::renderFallback($e->getMessage(), $code);
            } catch (\Throwable $finalError) {
                // 如果连最后的兜底方案都失败了，直接输出最简单的错误信息
                echo "Error {$code}: System Error";
            }
        } finally {
            // 恢复原始错误显示设置
            @ini_set('display_errors', $originalDisplayErrors);
            error_reporting($originalErrorReporting);
            self::$isRendering = false;
        }
    }

    /**
     * 检测客户端期望的响应格式
     */
    private static function detectFormat(): string
    {
        // ★ CLI 模式输出纯文本
        if (PHP_SAPI === 'cli') {
            return 'text';
        }

        // 检查 Accept 头
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';

        if (str_contains($accept, 'application/json')) {
            return 'json';
        }

        if (str_contains($accept, 'text/plain')) {
            return 'text';
        }

        // 检查是否是 AJAX 请求
        $xRequestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        if (strtolower($xRequestedWith) === 'xmlhttprequest') {
            return 'json';
        }

        // 检查请求路径
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (str_contains($uri, '/api/') || str_ends_with($uri, '.json')) {
            return 'json';
        }

        return 'html';
    }

    /**
     * 提取错误信息
     */
    private static function extractErrorInfo(\Throwable|string $error): array
    {
        if ($error instanceof \Throwable) {
            // 规范化异常 code：Throwable::getCode() 可能返回 string/float，
            // 统一转为 int，非法值回退 500，避免下游类型错误
            $code = ErrorCatalog::normalizeHttpStatus($error->getCode());

            return [
                'message' => $error->getMessage() ?: '系统发生错误',
                'code' => $code,
                'file' => $error->getFile(),
                'line' => $error->getLine(),
                'trace' => $error->getTraceAsString(),
                'type' => get_class($error),
            ];
        }

        return [
            'message' => $error ?: '系统发生错误',
            'code' => 500,
            'file' => '',
            'line' => 0,
            'trace' => '',
            'type' => 'Error',
        ];
    }

    /**
     * 渲染 JSON 响应
     */
    private static function renderJson(array $errorInfo, int $code): void
    {
        if (! headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        $isDebug = \zxf\Trace\Helpers\EnvHelper::isDebug();

        $response = [
            'success' => false,
            'code' => $code,
            'message' => self::getPublicMessage($errorInfo['message'], $code),
            'meta' => [
                'request_id' => self::generateRequestId(),
                'timestamp' => date('c'),
                'php' => PHP_VERSION,
            ],
        ];

        if ($isDebug) {
            $response['debug'] = [
                'type' => $errorInfo['type'],
                'original_message' => $errorInfo['message'],
                'file' => $errorInfo['file'],
                'line' => $errorInfo['line'],
                'trace' => array_filter(explode("\n", $errorInfo['trace'])),
            ];
        }

        echo \zxf\Trace\Helpers\JsonRenderer::encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 渲染纯文本响应
     */
    private static function renderText(array $errorInfo, int $code): void
    {
        if (! headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }

        $isDebug = \zxf\Trace\Helpers\EnvHelper::isDebug();
        $message = self::getPublicMessage($errorInfo['message'], $code);
        $rid = self::generateRequestId();

        $out = [];
        $out[] = '';
        $out[] = '  [TRACE ERROR]';
        $out[] = '';
        $out[] = "  ▸ Status:  {$code}";
        $out[] = "  ▸ Type:    {$errorInfo['type']}";
        $out[] = "  ▸ Message: {$message}";

        if ($isDebug) {
            $out[] = '';
            $out[] = '  ── Debug ──';
            $out[] = "  File: {$errorInfo['file']}:{$errorInfo['line']}";
            if (!empty($errorInfo['trace'])) {
                $out[] = '';
                $out[] = '  Stack Trace:';
                foreach (array_filter(explode("\n", $errorInfo['trace'])) as $line) {
                    $out[] = '    ' . $line;
                }
            }
        }

        $out[] = '';
        $out[] = "  Request ID: {$rid}";
        $out[] = "  Timestamp:  " . date('Y-m-d H:i:s');
        $out[] = '';

        echo implode("\n", $out);
    }

    /**
     * 渲染 HTML 响应
     *
     * 优先尝试使用 Blade 视图，如果不可用则使用内联模板
     */
    private static function renderHtml(array $errorInfo, int $code): void
    {
        if (! headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }

        $isDebug = \zxf\Trace\Helpers\EnvHelper::isDebug();
        $publicMessage = self::getPublicMessage($errorInfo['message'], $code);

        // 尝试使用 Blade 视图（如果 Laravel 可用）
        if (self::tryRenderBladeView($errorInfo, $code, $isDebug, $publicMessage)) {
            return;
        }

        // 降级到内联模板
        self::renderInlineTemplate($errorInfo, $code, $isDebug, $publicMessage);
    }

    /**
     * 尝试使用 Blade 视图渲染
     *
     * 视图优先级：trace::error → trace::debug
     *
     * @return bool 是否成功渲染
     */
    private static function tryRenderBladeView(array $errorInfo, int $code, bool $isDebug, string $publicMessage): bool
    {
        try {
            // 视图工厂 + trace 命名空间（单一实现，含 boot 前兜底补注册）
            if (! \zxf\Trace\Helpers\EnvHelper::ensureTraceViewNamespace()) {
                return false;
            }
            $view = app('view');

            // 准备视图数据
            $viewData = [
                'code' => $code,
                'title' => self::getErrorTitle($code),
                'message' => $publicMessage,
                'requestId' => self::generateRequestId(),
                'timestamp' => date('Y-m-d H:i:s'),
                'isDebug' => $isDebug,
            ];

            // 如果有异常对象，添加到视图数据
            if ($isDebug) {
                $viewData['exception'] = self::buildDebugException($errorInfo);
            }

            // 按优先级尝试可用视图
            foreach (['trace::error', 'trace::debug'] as $viewName) {
                if ($view->exists($viewName)) {
                    echo $view->make($viewName, $viewData)->render();
                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            // Blade 渲染失败，返回 false 让调用方使用内联模板
            return false;
        }
    }

    /**
     * 构建用于 Blade 视图的模拟异常对象
     *
     * @param array $errorInfo
     * @return \Exception
     */
    private static function buildDebugException(array $errorInfo): \Exception
    {
        return new class($errorInfo) extends \Exception {
            private array $info;

            public function __construct(array $info)
            {
                parent::__construct(
                    (string) ($info['message'] ?? ''),
                    is_int($info['code'] ?? null) ? $info['code'] : 500
                );
                $this->info = $info;

                try {
                    $reflection = new \ReflectionClass(\Exception::class);

                    $fileProp = $reflection->getProperty('file');
                    $fileProp->setValue($this, (string) ($info['file'] ?? ''));

                    $lineProp = $reflection->getProperty('line');
                    $lineProp->setValue($this, (int) ($info['line'] ?? 0));

                    $traceString = (string) ($info['trace'] ?? '');
                    $trace = [];
                    if ($traceString !== '') {
                        $lines = explode("\n", $traceString);
                        foreach ($lines as $line) {
                            if (preg_match('/^#(\d+)\s+(.+)$/', $line, $matches)) {
                                $trace[] = ['file' => $matches[2], 'line' => 0, 'function' => '', 'class' => ''];
                            }
                        }
                    }

                    $traceProp = $reflection->getProperty('trace');
                    $traceProp->setValue($this, $trace);
                } catch (\Throwable $e) {
                    // 反射失败，忽略
                }
            }
        };
    }

    /**
     * 使用内联模板渲染（零依赖兜底方案）
     *
     * 注意：仅在调试模式下显示详细的堆栈信息；
     * 生产环境只显示友好的错误提示，不暴露任何文件路径和堆栈。
     */
    private static function renderInlineTemplate(array $errorInfo, int $code, bool $isDebug, string $publicMessage): void
    {
        // 统一使用深蓝科技风模板（与 yoc error.html 同风格），与 makeResponse/renderFallback 保持一致
        $title = self::getErrorTitle($code);
        if ($isDebug && (($errorInfo['type'] ?? '') !== '')) {
            $title = $errorInfo['type'];
        }

        echo self::buildDeepBlueFallbackHtml($publicMessage, $code, $title, '/', $isDebug);
    }

    /**
     * 构建深蓝科技风兜底错误页（模板位于 Resources/views/errors/fallback.html）
     *
     * 零外部依赖（不依赖视图/容器/助手函数），可用于最终兜底与 makeResponse。
     * 模板文件通过 TemplateRenderer 渲染，动态内容全部 HTML 转义。
     */
    public static function buildDeepBlueFallbackHtml(
        string $message,
        int $code = 500,
        string $title = '',
        string $homeUrl = '/',
        bool $isDebug = false
    ): string {
        $renderer = \zxf\Trace\Helpers\ErrorPageRenderer::class;
        $resolvedTitle = $title !== '' ? $title : self::getErrorTitle($code);

        if (class_exists($renderer)) {
            $html = $renderer::fallback([
                'safeTitle' => $resolvedTitle,
                'safeMessage' => $message,
                'safeHomeUrl' => $homeUrl,
                'code' => $code,
                'isDebugFlag' => $isDebug ? '1' : '0',
            ]);
            if (is_string($html) && $html !== '') {
                return $html;
            }
        }

        // 模板文件缺失时的最小内联兜底
        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>'
            . htmlspecialchars($resolvedTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . ' - ' . $code . '</title></head><body style="background:#0b1a2b;color:#e0f0ff;text-align:center;padding:60px;font-family:system-ui,sans-serif">'
            . '<h1>' . $code . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></body></html>';
    }

    /**
     * 最后的兜底渲染方案（当所有其他方案都失败时）
     *
     * 这是最简单的 HTML 输出，确保在任何情况下都能显示错误信息
     */
    private static function renderFallback(string $message, int $code): void
    {
        if (! headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/html; charset=utf-8');
        }

        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = htmlspecialchars(self::getErrorTitle($code), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // 优先尝试使用 Blade 视图
        try {
            if (class_exists('\\zxf\\Trace\\Helpers\\EnvHelper')
                && \zxf\Trace\Helpers\EnvHelper::ensureTraceViewNamespace()
            ) {
                $view = app('view');

                // 优先尝试 error 视图，其次 debug 视图
                foreach (['trace::error', 'trace::debug'] as $viewName) {
                    if ($view->exists($viewName)) {
                        echo $view->make($viewName, [
                            'code' => $code,
                            'title' => $title,
                            'message' => $message,
                            'requestId' => self::generateRequestId(),
                            'timestamp' => date('Y-m-d H:i:s'),
                            'isDebug' => \zxf\Trace\Helpers\EnvHelper::isDebug(),
                        ])->render();
                        return;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Blade 失败，继续到内联模板
        }

        // 最终兜底：深蓝科技风内联 HTML（与 yoc error.html 同风格）
        $homeUrl = \zxf\Trace\Helpers\EnvHelper::homeUrl();

        echo self::buildDeepBlueFallbackHtml($message, $code, self::getErrorTitle($code), $homeUrl, \zxf\Trace\Helpers\EnvHelper::isDebug());
    }

    /**
     * 清除所有输出缓冲
     */
    private static function cleanOutputBuffers(): void
    {
        try {
            if (self::$obFloor === null) {
                self::$obFloor = ob_get_level();
            }
            // 获取当前输出缓冲级别（至少保留初始层级）
            $level = ob_get_level();
            $floor = self::$obFloor;
            // 防止死循环，设置最大尝试次数
            $maxAttempts = 10;
            $attempts = 0;

            while ($level > $floor && $attempts < $maxAttempts) {
                @ob_end_clean();
                $newLevel = ob_get_level();
                // 如果级别没有变化，说明清理失败，跳出循环
                if ($newLevel === $level) {
                    break;
                }
                $level = $newLevel;
                $attempts++;
            }
        } catch (\Throwable $e) {
            // 忽略输出缓冲清理错误
        }
    }

    /**
     * 重置渲染状态（供 CLI 多次调用 / 测试使用）
     */
    public static function resetState(): void
    {
        self::$isRendering = false;
        self::$responseSent = false;
        self::$obFloor = null;
    }

    /**
     * 获取公开友好的错误消息（委托 ErrorCatalog 单一映射）
     */
    private static function getPublicMessage(string $message, int $code): string
    {
        // 调试模式下返回原始消息
        if (\zxf\Trace\Helpers\EnvHelper::isDebug()) {
            return $message;
        }

        return ErrorCatalog::publicMessage($code);
    }

    /**
     * 获取错误标题（委托 ErrorCatalog 单一映射）
     */
    private static function getErrorTitle(int $code): string
    {
        return ErrorCatalog::title($code);
    }


    /**
     * 生成请求 ID
     */
    private static function generateRequestId(): string
    {
        return \zxf\Trace\Helpers\EnvHelper::requestId();
    }

    /**
     * 记录紧急错误日志（当框架日志不可用时）
     *
     * @param \Throwable|string $error
     * @param string $context 错误上下文
     * @return void
     */
    /**
     * 记录紧急错误日志（委托 EmergencyLogger 实现）
     */
    public static function logError(\Throwable|string $error, string $context = ''): void
    {
        try {
            if (class_exists(\zxf\Trace\Helpers\EmergencyLogger::class)) {
                \zxf\Trace\Helpers\EmergencyLogger::logError($error, $context);
                return;
            }
        } catch (\Throwable) {
        }

        try {
            $message = $error instanceof \Throwable ? $error->getMessage() : (string) $error;
            $safeMessage = str_replace(["\r", "\n"], ['', ' '], $message);
            @error_log('[' . date('Y-m-d H:i:s') . '] [EMERGENCY] ' . substr($safeMessage, 0, 2000) . ' | Context: ' . $context . "\n");
        } catch (\Throwable) {
        }
    }
}
