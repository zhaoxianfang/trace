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
            if (self::isDebugMode()) {
                $payload['debug'] = [
                    'type' => $errorInfo['type'],
                    'original_message' => $errorInfo['message'],
                    'file' => $errorInfo['file'],
                    'line' => $errorInfo['line'],
                    'trace' => array_filter(explode("\n", $errorInfo['trace'])),
                ];
            }

            return new \Illuminate\Http\Response(
                (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $code,
                $headers
            );
        }

        if ($format === 'text') {
            $body = "Error {$code}: {$message}";
            return new \Illuminate\Http\Response($body, $code, $headers);
        }

        $body = self::buildInlineHtml($errorInfo, $code, self::isDebugMode(), $message);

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
            $rawCode = $error->getCode();
            $code = is_int($rawCode) ? $rawCode : (is_numeric($rawCode) ? (int) $rawCode : 0);
            if ($code < 100 || $code > 599) {
                $code = 500;
            }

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

        $isDebug = self::isDebugMode();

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

        $encoded = json_encode($response, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = '{"success":false,"code":500,"message":"Server Error"}';
        }
        echo $encoded;
    }

    /**
     * 渲染纯文本响应
     */
    private static function renderText(array $errorInfo, int $code): void
    {
        if (! headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }

        $isDebug = self::isDebugMode();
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

        $isDebug = self::isDebugMode();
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
            // 检查 Laravel 视图系统是否可用
            if (!function_exists('view') || !function_exists('app')) {
                return false;
            }

            $app = app();
            if (!$app->bound('view')) {
                return false;
            }

            $view = $app->make('view');

            // 确保 trace 命名空间已注册
            $viewPath = __DIR__ . '/../Resources/views';
            if (is_dir($viewPath)) {
                try {
                    $namespaces = $view->getFinder()->getHints();
                    if (!isset($namespaces['trace'])) {
                        $view->addNamespace('trace', $viewPath);
                    }
                } catch (\Throwable $e) {
                    // 如果无法获取命名空间，尝试直接添加
                    $view->addNamespace('trace', $viewPath);
                }
            }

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
            $viewPriority = ['trace::error', 'trace::debug'];
            foreach ($viewPriority as $viewName) {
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
        echo self::buildInlineHtml($errorInfo, $code, $isDebug, $publicMessage);
    }

    /**
     * 构建内联错误页面 HTML（DEBUG 区块独立拆分，供 render() 与 makeResponse() 共用）
     */
    private static function buildInlineHtml(array $errorInfo, int $code, bool $isDebug, string $publicMessage): string
    {
        $title = htmlspecialchars(self::getErrorTitle($code), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $emoji = self::getErrorEmoji($code);
        $requestId = htmlspecialchars(self::generateRequestId(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $timestamp = date('Y-m-d H:i:s');
        $safePublicMessage = htmlspecialchars($publicMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $debugSection = '';
        if ($isDebug) {
            $debugType = htmlspecialchars($errorInfo['type'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $debugMessage = htmlspecialchars($errorInfo['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $debugFile = htmlspecialchars($errorInfo['file'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $debugLine = (int) $errorInfo['line'];
            $debugTrace = htmlspecialchars($errorInfo['trace'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $debugSection = <<<DEBUG
        <div class="debug-info">
            <div class="debug-hdr">🔍 调试信息</div>
            <div class="debug-bd">
                <div class="dbg-row"><span class="dbg-label">类型</span><span class="dbg-val dbg-type">{$debugType}</span></div>
                <div class="dbg-row"><span class="dbg-label">消息</span><span class="dbg-val">{$debugMessage}</span></div>
                <div class="dbg-row"><span class="dbg-label">文件</span><span class="dbg-val dbg-file">{$debugFile}:{$debugLine}</span></div>
                <div class="dbg-row"><span class="dbg-label">堆栈</span><span class="dbg-val"><pre>{$debugTrace}</pre></span></div>
            </div>
        </div>
DEBUG;
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>{$title} - {$code}</title>
    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:linear-gradient(135deg,#0f0c29,#302b63,#24243e); min-height:100vh; display:flex; align-items:center; justify-content:center; padding:20px; background-size:400% 400%; animation:bg-shift 20s ease infinite; }
        @keyframes bg-shift { 0%{background-position:0% 50%} 25%{background-position:100% 0%} 50%{background-position:100% 100%} 75%{background-position:0% 100%} 100%{background-position:0% 50%} }
        .box { background:rgba(255,255,255,0.06); backdrop-filter:blur(24px); border-radius:28px; border:1px solid rgba(255,255,255,0.1); box-shadow:0 30px 80px rgba(0,0,0,0.5); max-width:600px; width:100%; padding:45px 35px; text-align:center; animation:enter 0.7s cubic-bezier(.16,1,.3,1); }
        @keyframes enter { from{opacity:0;transform:translateY(40px) scale(.95)} to{opacity:1;transform:translateY(0) scale(1)} }
        .emoji { font-size:70px; margin-bottom:10px; display:block; }
        .code { font-size:90px; font-weight:800; line-height:1; margin-bottom:5px; background:linear-gradient(135deg,#fa709a,#fee140); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; animation:pulse 3s ease-in-out infinite; }
        @keyframes pulse { 0%,100%{opacity:1;transform:scale(1)} 50%{opacity:.85;transform:scale(.97)} }
        .title { font-size:24px; color:#fff; margin-bottom:12px; font-weight:700; }
        .msg { font-size:15px; color:rgba(255,255,255,.7); margin-bottom:25px; line-height:1.7; word-break:break-word; }
        .actions { display:flex; gap:12px; justify-content:center; flex-wrap:nowrap; }
        .btn { padding:12px 28px; border-radius:14px; text-decoration:none; font-size:14px; font-weight:600; transition:all .3s cubic-bezier(.16,1,.3,1); border:none; cursor:pointer; display:inline-flex; align-items:center; gap:8px; white-space:nowrap; }
        .btn-primary { background:linear-gradient(135deg,#667eea,#764ba2); color:white; box-shadow:0 4px 20px rgba(102,126,234,.4); }
        .btn-primary:hover { transform:translateY(-3px); box-shadow:0 8px 30px rgba(102,126,234,.55); }
        .btn-secondary { background:rgba(255,255,255,.1); color:rgba(255,255,255,.8); border:1px solid rgba(255,255,255,.12); }
        .btn-secondary:hover { background:rgba(255,255,255,.18); transform:translateY(-2px); }
        .debug-info { margin-top:25px; border-radius:14px; overflow:hidden; border:1px solid rgba(255,255,255,.08); text-align:left; }
        .debug-hdr { background:rgba(102,126,234,.15); color:rgba(255,255,255,.9); padding:12px 18px; font-size:13px; font-weight:600; }
        .debug-bd { padding:16px 18px; background:rgba(0,0,0,.35); font-family:'JetBrains Mono',Consolas,Monaco,monospace; font-size:12px; line-height:1.7; }
        .dbg-row { margin-bottom:10px; padding-bottom:10px; border-bottom:1px solid rgba(255,255,255,.05); display:flex; gap:10px; }
        .dbg-row:last-child { margin-bottom:0; padding-bottom:0; border-bottom:none; }
        .dbg-label { color:rgba(255,255,255,.4); font-size:11px; text-transform:uppercase; letter-spacing:.5px; flex-shrink:0; min-width:50px; padding-top:2px; }
        .dbg-val { color:#68d391; word-break:break-word; }
        .dbg-type { color:#f687b3; }
        .dbg-file { color:#7f9cf5; }
        .dbg-val pre { margin:4px 0 0; background:rgba(0,0,0,.3); padding:10px; border-radius:8px; overflow-x:auto; color:rgba(255,255,255,.7); font-size:11px; max-height:250px; overflow-y:auto; }
        .meta-info { margin-top:20px; padding-top:18px; border-top:1px solid rgba(255,255,255,.06); font-size:11px; color:rgba(255,255,255,.3); }
        .tip { margin-top:16px; font-size:12px; color:rgba(255,255,255,.3); }
        .tip a { color:#7f9cf5; text-decoration:none; transition:color .3s; }
        .tip a:hover { color:#a78bfa; }
        @media (max-width:480px) { .box{padding:30px 20px} .code{font-size:64px} .title{font-size:20px} .actions{flex-direction:row;gap:8px} .btn{padding:10px 16px;font-size:13px} .tip{margin-top:12px;font-size:11px} }
    </style>
</head>
<body>
    <div class="box">
        <span class="emoji">{$emoji}</span>
        <div class="code">{$code}</div>
        <h1 class="title">{$title}</h1>
        <p class="msg">{$safePublicMessage}</p>
        <div class="actions">
            <a href="/" class="btn btn-primary">返回首页</a>
            <button onclick="location.reload()" class="btn btn-secondary">刷新页面</button>
        </div>
        <div class="tip">技术支持：<a href="https://yoc.cn" target="_blank" rel="noopener">yoc.cn</a></div>
        {$debugSection}
        <div class="meta-info">请求ID: {$requestId} | {$timestamp}</div>
    </div>
</body>
</html>
HTML;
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
            if (function_exists('view') && function_exists('app') && app()->bound('view')) {
                $view = app('view');
                $viewPath = __DIR__ . '/../Resources/views';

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

                // 优先尝试 error 视图，其次 debug 视图
                foreach (['trace::error', 'trace::debug'] as $viewName) {
                    if ($view->exists($viewName)) {
                        echo $view->make($viewName, [
                            'code' => $code,
                            'title' => $title,
                            'message' => $message,
                            'requestId' => self::generateRequestId(),
                            'timestamp' => date('Y-m-d H:i:s'),
                            'isDebug' => self::isDebugMode(),
                        ])->render();
                        return;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Blade 失败，继续到内联模板
        }

        // 最终兜底：极简内联 HTML
        echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title} - {$code}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .container { background: rgba(255,255,255,0.98); border-radius: 20px; box-shadow: 0 20px 60px rgba(0,0,0,0.3); max-width: 500px; width: 100%; padding: 40px; text-align: center; }
        .code { font-size: 72px; font-weight: bold; color: #e53e3e; margin-bottom: 15px; }
        .title { font-size: 22px; color: #2d3748; margin-bottom: 15px; }
        .message { font-size: 15px; color: #718096; margin-bottom: 25px; line-height: 1.6; }
        .btn { display: inline-block; padding: 12px 28px; border-radius: 8px; text-decoration: none; font-size: 14px; background: #667eea; color: white; }
    </style>
</head>
<body>
    <div class="container">
        <div class="code">{$code}</div>
        <h1 class="title">{$title}</h1>
        <p class="message">{$safeMessage}</p>
        <a href="/" class="btn">返回首页</a>
    </div>
</body>
</html>
HTML;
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
     * 判断是否处于调试模式
     */
    private static function isDebugMode(): bool
    {
        // 优先使用 Laravel 配置（支持运行时覆盖、config:cache）
        try {
            if (function_exists('config')) {
                $configured = config('app.debug');
                if (is_bool($configured)) {
                    return $configured;
                }
            }
        } catch (\Throwable) {
        }

        // 多维度检查调试模式，与 bootstrap.php _t_dbg() 保持一致
        $debug = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? getenv('APP_DEBUG') ?? false;

        if (is_string($debug)) {
            return in_array(strtolower($debug), ['true', '1', 'yes', 'on'], true);
        }

        return (bool) $debug;
    }

    /**
     * 获取公开友好的错误消息
     */
    private static function getPublicMessage(string $message, int $code): string
    {
        // 如果是调试模式，返回原始消息
        if (self::isDebugMode()) {
            return $message;
        }

        // 生产环境返回友好的预设消息
        $messages = [
            400 => '请求参数错误，请检查输入',
            401 => '请先登录后再访问',
            403 => '您没有权限访问此页面',
            404 => '页面不存在或已被移除',
            405 => '请求方法不被允许',
            422 => '提交的数据验证失败',
            429 => '请求过于频繁，请稍后再试',
            500 => '服务器内部错误，请稍后重试',
            502 => '网关错误，请稍后重试',
            503 => '服务暂时不可用，请稍后重试',
        ];

        return $messages[$code] ?? '系统发生错误，请稍后重试或联系管理员';
    }

    /**
     * 获取错误标题
     */
    private static function getErrorTitle(int $code): string
    {
        $titles = [
            400 => '请求错误',
            401 => '未授权',
            403 => '禁止访问',
            404 => '页面未找到',
            405 => '方法不允许',
            408 => '请求超时',
            422 => '无法处理',
            429 => '请求过多',
            500 => '服务器错误',
            502 => '网关错误',
            503 => '服务不可用',
            504 => '网关超时',
        ];

        return $titles[$code] ?? '系统错误';
    }

    /**
     * 获取错误表情符号
     */
    private static function getErrorEmoji(int $code): string
    {
        $emojis = [
            400 => '🤔',
            401 => '🔒',
            403 => '🚫',
            404 => '🤷',
            405 => '🙅',
            408 => '⏱️',
            422 => '📝',
            429 => '🐢',
            500 => '💥',
            502 => '🔌',
            503 => '🔧',
            504 => '⏳',
        ];

        return $emojis[$code] ?? '⚠️';
    }

    /**
     * 生成请求 ID
     */
    private static function generateRequestId(): string
    {
        try {
            return substr(bin2hex(random_bytes(6)), 0, 12);
        } catch (\Throwable) {
            return substr(md5(uniqid('', true)), 0, 12);
        }
    }

    /**
     * 记录紧急错误日志（当框架日志不可用时）
     *
     * @param \Throwable|string $error
     * @param string $context 错误上下文
     * @return void
     */
    public static function logError(\Throwable|string $error, string $context = ''): void
    {
        try {
            $message = $error instanceof \Throwable ? $error->getMessage() : (string) $error;

            // 转义特殊字符，防止日志注入
            $safeMessage = str_replace(["\r", "\n"], ['', ' '], $message);
            $safeMessage = substr($safeMessage, 0, 2000);
            $safeContext = str_replace(["\r", "\n"], ['', ' '], $context);

            $logMessage = sprintf(
                "[%s] [EMERGENCY] %s | Context: %s\n",
                date('Y-m-d H:i:s'),
                $safeMessage,
                $safeContext
            );

            // 尝试写入系统日志
            @error_log($logMessage);

            // 尝试写入文件（多种路径尝试）
            self::writeToLogFile($logMessage);
        } catch (\Throwable $e) {
            // 忽略所有日志记录错误，防止递归
        }
    }

    /**
     * 尝试将日志写入文件（多种路径）
     *
     * 优先级：
     * 1. Laravel storage_path() 函数（如果可用）
     * 2. 通过 vendor 路径反推项目根目录
     * 3. 通过 $_SERVER/环境变量/当前工作目录检测
     * 4. 系统临时目录（兜底）
     *
     * @param string $logMessage
     * @return void
     */
    private static function writeToLogFile(string $logMessage): void
    {
        // 优先读取 config/trace.php 的 fallback_handler.emergency_log 配置。
        // 若显式关闭紧急日志，则直接跳过文件写入（error_log 仍在 logError 中执行）。
        $emergencyEnabled = true;
        $configuredPath = '';
        try {
            if (function_exists('config')) {
                $emergencyEnabled = (bool) config('trace.fallback_handler.emergency_log.enabled', true);
                $configuredPath = (string) config('trace.fallback_handler.emergency_log.path', '');
            }
        } catch (\Throwable) {
            // 配置读取失败时保持默认启用
        }

        if (! $emergencyEnabled) {
            return;
        }

        $possibleLogDirs = [];

        // 1. 优先使用配置的日志路径（相对于 storage_path，未提供 storage_path 时按绝对路径处理）
        if ($configuredPath !== '') {
            try {
                $configuredDir = self::resolveConfiguredLogDir($configuredPath);
                if ($configuredDir !== null) {
                    $possibleLogDirs[] = $configuredDir;
                }
            } catch (\Throwable) {
                // 配置路径解析失败，回退到默认探测
            }
        }

        // 2. 尝试使用 Laravel 的 storage_path() 函数
        try {
            if (function_exists('storage_path')) {
                $storageLogs = storage_path('logs');
                if ($storageLogs) {
                    $possibleLogDirs[] = $storageLogs;
                }
            }
        } catch (\Throwable $e) {
            // storage_path() 不可用
        }

        // 2. 通过 Composer vendor 路径反推项目根目录（最可靠的方式）
        $projectBasePath = self::detectProjectBasePath();
        if ($projectBasePath) {
            $possibleLogDirs[] = $projectBasePath . '/storage/logs';
        }

        // 3. 标准 vendor 相对路径尝试
        $possibleLogDirs[] = __DIR__ . '/../../../storage/logs';      // vendor/zxf/trace/src/Trace/ -> 项目根
        $possibleLogDirs[] = __DIR__ . '/../../../../storage/logs';   // 备用：vendor/zxf/trace/src/ -> 项目根

        // 4. 包内路径（fallback）
        $possibleLogDirs[] = __DIR__ . '/../../logs';

        // 5. 系统临时目录（兜底）
        $possibleLogDirs[] = sys_get_temp_dir() . '/trace-logs';

        // 去重
        $possibleLogDirs = array_unique($possibleLogDirs);

        foreach ($possibleLogDirs as $logDir) {
            try {
                // 验证路径合法性
                if (empty($logDir) || strlen($logDir) < 3) {
                    continue;
                }

                if (!is_dir($logDir)) {
                    @mkdir($logDir, 0755, true);
                }

                if (is_dir($logDir) && is_writable($logDir)) {
                    $logFile = $logDir . '/emergency-' . date('Y-m-d') . '.log';
                    $result = @file_put_contents($logFile, $logMessage, FILE_APPEND | LOCK_EX);
                    if ($result !== false) {
                        self::cleanupExpiredLogs($logDir);
                        return; // 成功写入，退出
                    }
                }
            } catch (\Throwable $e) {
                // 继续尝试下一个目录
                continue;
            }
        }
    }

    /**
     * 按 retention_days 清理过期的紧急日志文件
     */
    private static function cleanupExpiredLogs(string $logDir): void
    {
        try {
            $retentionDays = 7;
            if (function_exists('config')) {
                $configured = config('trace.fallback_handler.emergency_log.retention_days', 7);
                if (is_numeric($configured) && (int) $configured > 0) {
                    $retentionDays = (int) $configured;
                }
            }
            $expireBefore = time() - $retentionDays * 86400;
            $files = @glob($logDir . '/emergency-*.log');
            if (! is_array($files)) {
                return;
            }
            foreach ($files as $file) {
                $mtime = @filemtime($file);
                if ($mtime !== false && $mtime < $expireBefore && is_file($file)) {
                    @unlink($file);
                }
            }
        } catch (\Throwable) {
            // 清理失败不影响日志写入
        }
    }

    /**
     * 解析并校验配置的日志目录
     *
     * 仅允许落在 storage/logs 之下（或绝对路径且包含 logs 目录），
     * 防止配置被污染后 mkdir 任意目录。
     */
    private static function resolveConfiguredLogDir(string $configuredPath): ?string
    {
        $configuredPath = trim($configuredPath);
        if ($configuredPath === '' || str_contains($configuredPath, "\0")) {
            return null;
        }

        $storageLogs = null;
        try {
            if (function_exists('storage_path')) {
                $storageLogs = realpath(storage_path('logs')) ?: storage_path('logs');
            }
        } catch (\Throwable) {
            $storageLogs = null;
        }

        // 相对路径按 storage 解析，且必须落在 storage/logs 内
        if (! str_starts_with($configuredPath, '/')) {
            $candidates = [];
            if (function_exists('storage_path')) {
                $candidates[] = storage_path($configuredPath);
            }
            if ($storageLogs !== null) {
                $candidates[] = $storageLogs . '/' . ltrim($configuredPath, '/');
            }
            foreach ($candidates as $candidate) {
                $resolved = self::normalizeSafePath($candidate);
                if ($resolved === null) {
                    continue;
                }
                if ($storageLogs === null || self::isPathWithin($resolved, $storageLogs)) {
                    return $resolved;
                }
            }

            return null;
        }

        // 绝对路径：仅允许包含 logs 段，避免误写系统目录
        $resolved = self::normalizeSafePath($configuredPath);
        if ($resolved === null) {
            return null;
        }
        $normalized = str_replace('\\', '/', $resolved);
        if (! str_contains($normalized, '/logs/') && ! str_ends_with($normalized, '/logs') && ! str_contains(strtolower($normalized), '/log/')) {
            return null;
        }

        return $resolved;
    }

    /**
     * 规范化路径并拒绝 .. 目录穿越
     */
    private static function normalizeSafePath(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return null;
        }
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        // 目标可能还未创建：对父目录做 realpath
        $parent = dirname($path);
        $base = basename($path);
        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }
        $realParent = realpath($parent);
        if ($realParent === false) {
            return rtrim($path, '/');
        }

        return rtrim($realParent, '/') . '/' . $base;
    }

    /**
     * 判断路径是否位于指定目录内
     */
    private static function isPathWithin(string $path, string $base): bool
    {
        $path = str_replace('\\', '/', $path);
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if ($base === '') {
            return false;
        }

        return $path === $base || str_starts_with($path, $base . '/');
    }

    /**
     * 检测 Laravel 项目根目录
     *
     * 通过多种方式智能检测项目根目录：
     * 1. 环境变量 APP_BASE_PATH
     * 2. $_SERVER 变量
     * 3. 通过 vendor 目录路径反推
     * 4. 查找 artisan 文件
     *
     * @return string|null 项目根目录路径，或 null 表示未找到
     */
    private static function detectProjectBasePath(): ?string
    {
        // 1. 检查 APP_BASE_PATH 环境变量
        $basePath = $_ENV['APP_BASE_PATH'] ?? $_SERVER['APP_BASE_PATH'] ?? getenv('APP_BASE_PATH');
        if ($basePath && is_string($basePath) && is_dir($basePath)) {
            return rtrim($basePath, '/');
        }

        // 2. 检查 LARAVEL_BASE_PATH 常量或环境变量
        $laravelBase = $_ENV['LARAVEL_BASE_PATH'] ?? $_SERVER['LARAVEL_BASE_PATH'] ?? getenv('LARAVEL_BASE_PATH') ?? null;
        if ($laravelBase && is_string($laravelBase) && is_dir($laravelBase)) {
            return rtrim($laravelBase, '/');
        }

        // 3. 搜索项目根目录（通过查找 artisan 文件）
        // 从当前包目录向上最多 10 层查找
        $currentDir = __DIR__;
        $maxDepth = 10;
        for ($i = 0; $i < $maxDepth; $i++) {
            if (file_exists($currentDir . '/artisan') && file_exists($currentDir . '/composer.json')) {
                return $currentDir;
            }
            $parentDir = dirname($currentDir);
            if ($parentDir === $currentDir) {
                break; // 已到达文件系统根目录
            }
            $currentDir = $parentDir;
        }

        // 4. 尝试从 $_SERVER 获取
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        if ($docRoot && is_string($docRoot)) {
            // 检查 DOCUMENT_ROOT 的父目录（常见于 Laravel 的 public/ 子目录部署）
            $parentDocRoot = dirname($docRoot);
            if (file_exists($parentDocRoot . '/artisan')) {
                return $parentDocRoot;
            }
        }

        // 5. 尝试 getcwd()（当前工作目录）
        try {
            $cwd = getcwd();
            if ($cwd) {
                // 检查当前目录
                if (file_exists($cwd . '/artisan')) {
                    return $cwd;
                }
                // 检查父目录（如从 public/ 子目录启动）
                $parentCwd = dirname($cwd);
                if (file_exists($parentCwd . '/artisan')) {
                    return $parentCwd;
                }
            }
        } catch (\Throwable $e) {
            // getcwd() 可能在某些环境下失败
        }

        return null;
    }
}
