<?php

namespace zxf\Trace\Traits;

/**
 * 异常处理状态码 Trait
 */
trait ExceptionCodeTrait
{
    // 错误码
    public static array $codeMap = [
        0 => '请求出错',

        // 1xx Information (信息响应)
        100 => '继续', // Continue (继续); 服务器已收到请求头，客户端应继续发送请求体
        101 => '切换协议', // Switching Protocols (切换协议); 服务器根据客户端请求切换协议
        102 => '处理中', // Processing (处理中); 服务器已接受并正在处理请求，但无响应可用
        103 => '早期提示', // Early Hints (早期提示); 用于在最终HTTP消息之前返回一些响应头

        // 2xx Success (成功响应)
        200 => '请求成功', // OK (成功); 请求成功。一般用于GET与POST请求
        201 => '资源已创建', // Created (已创建); 请求成功并且服务器创建了新的资源
        202 => '请求已接受', // Accepted (已接受); 服务器已接受请求，但尚未处理完成
        203 => '非授权信息', // Non-Authoritative Information (非授权信息); 请求成功，但返回的元信息不在原始服务器上
        204 => '无内容', // No Content (无内容); 服务器成功处理请求，但未返回任何内容
        205 => '重置内容', // Reset Content (重置内容); 服务器处理成功，要求客户端重置文档视图
        206 => '部分内容', // Partial Content (部分内容); 服务器成功处理了部分GET请求
        207 => '多状态', // Multi-Status (多状态); 消息体将是一个XML消息，包含多个独立的响应代码
        208 => '已报告', // Already Reported (已报告); DAV绑定的成员已经在(多状态)响应之前部分列举
        226 => 'IM已使用', // IM Used (IM已使用); 服务器已完成对资源的GET请求，响应是当前实例应用的一个或多个实例操作的结果

        // 3xx Redirection (重定向)
        300 => '多种选择', // Multiple Choices (多种选择); 请求的资源有多种选择
        301 => '永久重定向', // Moved Permanently (永久移动); 请求的资源已被永久的移动到新URI
        302 => '临时重定向', // Found (临时移动); 请求的资源临时从不同的URI响应请求
        303 => '查看其他地址', // See Other (查看其他地址); 对应当前请求的响应可以在另一个URI上被找到
        304 => '未修改', // Not Modified (未修改); 所请求的资源未修改，服务器返回此状态码时不会返回任何资源
        305 => '使用代理', // Use Proxy (使用代理); 所请求的资源必须通过代理访问
        306 => '切换代理', // Switch Proxy (切换代理); 在最新规范中，该状态码已废弃
        307 => '临时重定向', // Temporary Redirect (临时重定向); 请求的资源临时从不同的URI响应请求，但请求方法不变
        308 => '永久重定向', // Permanent Redirect (永久重定向); 资源永久重定向到新的URI，且请求方法不变

        // 4xx Client Error (客户端错误)
        400 => '错误请求', // Bad Request (错误请求); 客户端请求的语法错误，服务器无法理解
        401 => '未授权', // Unauthorized (未授权); 请求要求用户的身份认证
        402 => '需要付款', // Payment Required (需要付款); 保留，将来使用
        403 => '禁止访问', // Forbidden (禁止); 服务器理解请求客户端的请求，但是拒绝执行此请求
        404 => '页面未找到', // Not Found (未找到); 服务器无法根据客户端的请求找到资源
        405 => '方法不被允许', // Method Not Allowed (方法禁用); 客户端请求中的方法被禁止
        406 => '无法接受', // Not Acceptable (不接受); 服务器无法根据客户端请求的内容特性完成请求
        407 => '需要代理认证', // Proxy Authentication Required (需要代理授权); 请求要求代理的身份认证
        408 => '请求超时', // Request Time-out (请求超时); 服务器等待客户端发送的请求时间过长，超时
        409 => '请求冲突', // Conflict (冲突); 服务器完成请求时发生冲突
        410 => '资源已删除', // Gone (已删除); 客户端请求的资源已经不存在
        411 => '需要长度', // Length Required (需要有效长度); 服务器无法处理客户端发送的不带Content-Length的请求信息
        412 => '未满足前提条件', // Precondition Failed (未满足前提条件); 客户端请求信息的先决条件错误
        413 => '请求实体过大', // Payload Too Large (请求实体过大); 由于请求的实体过大，服务器无法处理，因此拒绝请求
        414 => '请求URI过长', // URI Too Long (请求的URI过长); 请求的URI过长，服务器无法处理
        415 => '不支持的媒体类型', // Unsupported Media Type (不支持的媒体类型); 服务器无法处理请求附带的媒体格式
        416 => '请求范围不符', // Range Not Satisfiable (请求范围不符合要求); 客户端请求的范围无效
        417 => '未满足期望值', // Expectation Failed (未满足期望值); 服务器无法满足Expect的请求头信息
        418 => '我是茶壶', // I'm a teapot (我是茶壶); 超文本咖啡壶控制协议，是愚人节玩笑
        421 => '错误定向', // Misdirected Request (错误的请求); 请求被指向到无法生成响应的服务器
        422 => '不可处理的实体', // Unprocessable Entity (不可处理的实体); 请求格式正确，但是由于含有语义错误，无法响应
        423 => '资源已锁定', // Locked (已锁定); 当前资源被锁定
        424 => '依赖失败', // Failed Dependency (失败的依赖); 由于之前的某个请求发生的错误，导致当前请求失败
        425 => '请求太早', // Too Early (太早); 服务器不愿意冒风险来处理该请求
        426 => '需要升级', // Upgrade Required (需要升级); 客户端应当切换到TLS/1.0
        428 => '需要先决条件', // Precondition Required (需要先决条件); 原始服务器要求该请求是有条件的
        429 => '请求过多', // Too Many Requests (太多请求); 用户在给定的时间内发送了太多的请求
        431 => '请求头过大', // Request Header Fields Too Large (请求头字段太大); 服务器不愿处理请求，因为一个或多个头字段过大
        444 => '无响应', // No Response (无响应); Nginx服务器扩展，服务器不向客户端返回任何信息并关闭连接
        449 => '重试操作', // Retry With (重试操作); Microsoft扩展，客户端应重新发出请求
        451 => '法律原因不可用', // Unavailable For Legal Reasons (因法律原因不可用); 该请求因法律原因不可用

        // 5xx Server Error (服务器错误)
        500 => '服务器内部错误', // Internal Server Error (服务器内部错误); 服务器遇到错误，无法完成请求
        501 => '未实现', // Not Implemented (尚未实施); 服务器不支持请求的功能，无法完成请求
        502 => '网关错误', // Bad Gateway (错误网关); 作为网关或者代理工作的服务器尝试执行请求时，从上游服务器接收到无效的响应
        503 => '服务不可用', // Service Unavailable (服务不可用); 由于超载或系统维护，服务器暂时的无法处理客户端的请求
        504 => '网关超时', // Gateway Time-out (网关超时); 充当网关或代理的服务器，未及时从远端服务器获取请求
        505 => 'HTTP版本不支持', // HTTP Version not supported (HTTP版本不受支持); 服务器不支持请求报文使用的HTTP协议版本
        506 => '变体协商错误', // Variant Also Negotiates (变体也可协商); 服务器存在内部配置错误
        507 => '存储空间不足', // Insufficient Storage (存储空间不足); 服务器无法存储完成请求所必须的内容
        508 => '检测到循环', // Loop Detected (检测到循环); 服务器在处理请求时检测到无限循环
        510 => '未扩展', // Not Extended (未扩展); 获取资源所需要的策略并没有被满足
        511 => '需要网络认证', // Network Authentication Required (需要网络认证); 客户端需要进行身份验证才能获得网络访问权限
        599 => '网络连接超时', // Network Connect Timeout Error (网络连接超时错误); 某些代理服务器使用的非标准状态码

        // Cloudflare 和 Nginx 扩展状态码
        520 => '未知错误', // Unknown Error (未知错误); Cloudflare扩展，服务器返回了未知错误
        521 => 'Web服务器宕机', // Web Server Is Down (Web服务器已关闭); Cloudflare扩展，Web服务器已关闭
        522 => '连接超时', // Connection Timed Out (连接超时); Cloudflare扩展，连接到源服务器超时
        523 => '源站不可达', // Origin Is Unreachable (源站不可达); Cloudflare扩展，无法到达源服务器
        524 => '超时发生', // A Timeout Occurred (发生超时); Cloudflare扩展，与源服务器的连接建立成功但响应超时
        525 => 'SSL握手失败', // SSL Handshake Failed (SSL握手失败); Cloudflare扩展，与源服务器的SSL握手失败
        526 => '无效SSL证书', // Invalid SSL Certificate (无效SSL证书); Cloudflare扩展，无法验证源服务器的SSL证书
        527 => 'Railgun错误', // Railgun Error (Railgun错误); Cloudflare扩展，Railgun连接器错误
        530 => '源站IP被冻结', // Origin DNS Error (源站DNS错误); Cloudflare扩展，源站DNS错误或IP被冻结
    ];

    /**
     * 获取状态码对应的中文说明
     *
     * @param int $code HTTP 状态码
     * @return string
     */
    public function getCodeMeg(int $code): string
    {
        return self::$codeMap[$code] ?? '未知错误';
    }

    /**
     * 规范化 HTTP 状态码
     *
     * 统一约束到合法范围 [100, 599]；空值、非整数、越界值一律回退为 500，
     * 避免把业务码（如 0 / 1001 / 负数）或越界值直接当作 HTTP 状态码发出，
     * 导致「响应错误码与实际不符」、客户端或代理解析异常。
     * 与 respView() 的校验逻辑保持一致，消除 JSON / 视图两条响应路径的差异。
     *
     * @param  mixed  $code  原始状态码（可能是业务码或异常 code）
     * @return int    规范化后的合法 HTTP 状态码
     */
    public function normalizeHttpCode(mixed $code): int
    {
        if (is_string($code)) {
            $code = trim($code);
            $code = preg_match('/^-?\d+$/', $code) ? (int) $code : 0;
        } elseif (is_float($code)) {
            $code = is_finite($code) ? (int) $code : 0;
        } elseif (is_bool($code) || ! is_int($code)) {
            $code = 0;
        }

        if ($code < 100 || $code > 599) {
            return 500;
        }

        return $code;
    }

    /**
     * 安全格式化当前时间（Carbon/now() 不可用时回退 date()，避免兜底路径再抛异常）
     */
    protected function formatCurrentTime(string $format = 'Y-m-d H:i:s'): string
    {
        try {
            if (function_exists('now')) {
                return now()->format($format);
            }
        } catch (\Throwable) {
        }

        return date($format);
    }

    /**
     * 展示错误异常给请求者( json )
     */
    public function respJson($message = '出错啦!', $code = 500)
    {
        $code = $this->normalizeHttpCode($code);
        $message = (string) $message;

        $payload = [
            'success' => false,
            'code' => $code,
            'message' => $message,
            'meta' => [
                'request_id' => $this->generateRequestId(),
                'timestamp' => date('c'),
                'php' => PHP_VERSION,
            ],
        ];

        if (! function_exists('response')) {
            return $payload;
        }

        try {
            return response()->json($payload, $code);
        } catch (\Throwable) {
            return new \Symfony\Component\HttpFoundation\JsonResponse($payload, $code);
        }
    }

    /**
     * 展示错误异常给请求者( view )
     *
     * 视图查找优先级：
     * 1. 用户自定义视图 (config trace.fallback_handler.custom_error_view)
     * 2. 应用标准错误视图 (resources/views/errors/{$code})
     * 3. Trace 包统一错误视图 (trace::error)
     * 4. 内置 HTML 模板（兜底）
     */
    public function respView($message = '出错啦!', $code = 500)
    {
        $code = $this->normalizeHttpCode($code);
        $message = (string) $message;

        try {
            // 检查响应工厂与视图系统是否可用（视图系统缺失时直接使用内联兜底模板）
            if (! function_exists('response') || ! function_exists('view') || ! function_exists('config')
                || ! function_exists('app') || ! app()->bound('view')
                || ! app()->bound('router')
            ) {
                return $this->renderInlineFallbackResponse($message, $code);
            }

            $view = app('view');
            
            // 1. 检查用户自定义错误视图
            $customView = config('trace.fallback_handler.custom_error_view');
            if (!empty($customView) && $view->exists($customView)) {
                return response()->view($customView, [
                    'code' => $code,
                    'message' => $message,
                    'title' => $this->getCodeMeg($code),
                    'isDebug' => config('app.debug', false),
                    'requestId' => $this->generateRequestId(),
                    'timestamp' => $this->formatCurrentTime(),
                ], $code);
            }

            // 2. 检查应用标准错误视图（统一传入完整视图变量，兼容已发布的自定义错误视图）
            $sharedViewData = [
                'code' => $code,
                'message' => $message,
                'title' => $this->getCodeMeg($code),
                'isDebug' => config('app.debug', false),
                'requestId' => $this->generateRequestId(),
                'timestamp' => $this->formatCurrentTime(),
            ];
            if ($view->exists("errors/{$code}")) {
                return response()->view("errors/{$code}", $sharedViewData, $code);
            }

            // 检查通用状态码分组视图 (4xx, 5xx)
            $generalCode = substr((string)$code, 0, 1).'xx';
            if ($view->exists("errors/{$generalCode}")) {
                return response()->view("errors/{$generalCode}", $sharedViewData, $code);
            }

            // 3. 检查 Trace 包统一错误视图
            if ($view->exists('trace::error')) {
                return response()->view('trace::error', [
                    'code' => $code,
                    'message' => $message,
                    'title' => $this->getCodeMeg($code),
                    'isDebug' => config('app.debug', false),
                    'requestId' => $this->generateRequestId(),
                    'timestamp' => $this->formatCurrentTime(),
                ], $code);
            }

            // 4. 使用内置的错误页面模板（最终兜底）
            return $this->renderFallbackHtml($message, $code);
        } catch (\Throwable $e) {
            // 任何视图渲染错误都降级到内置模板
            return $this->renderInlineFallbackResponse($message, $code);
        }
    }

    /**
     * 内联兜底响应（不依赖视图系统；响应工厂不可用时用 Symfony Response 兜底）
     */
    private function renderInlineFallbackResponse(string $message, int $code): \Symfony\Component\HttpFoundation\Response
    {
        $title = $this->getCodeMeg($code);
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>' . $safeTitle . ' - ' . $code . '</title></head>'
            . '<body style="font-family:sans-serif;text-align:center;padding:40px;"><h1>' . $code . '</h1><p>' . $safeMessage . '</p></body></html>';

        if (function_exists('response')) {
            try {
                return response($html, $code)->header('Content-Type', 'text/html; charset=utf-8');
            } catch (\Throwable) {
                // 响应工厂依赖容器，容器不可用时走 Symfony 原生响应
            }
        }

        return new \Symfony\Component\HttpFoundation\Response($html, $code, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 渲染内置的错误页面（当没有自定义视图时使用）
     *
     * @param string $message 错误消息
     * @param int $code HTTP 状态码
     * @return \Illuminate\Http\Response
     */
    private function renderFallbackHtml(string $message, int $code): \Illuminate\Http\Response
    {
        $title = $this->getCodeMeg($code);
        $isDebug = config('app.debug', false);
        $requestId = $this->generateRequestId();

        // 尝试使用 trace::error 视图
        try {
            if (function_exists('view') && app()->bound('view')) {
                $view = app('view');
                
                if ($view->exists('trace::error')) {
                    return response()->view('trace::error', [
                        'code' => $code,
                        'message' => $message,
                        'title' => $title,
                        'isDebug' => $isDebug,
                        'requestId' => $requestId,
                        'timestamp' => $this->formatCurrentTime(),
                    ], $code);
                }
            }
        } catch (\Throwable $e) {
            // 视图渲染失败，降级到内联模板
        }

        // 最终兜底：内联 HTML
        return $this->renderInlineFallback($message, $code, $title);
    }

    /**
     * 渲染内联兜底 HTML
     */
    private function renderInlineFallback(string $message, int $code, string $title): \Illuminate\Http\Response
    {
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeHomeUrl = htmlspecialchars($this->resolveHomeUrl(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>{$safeTitle} - {$code}</title>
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
        <div class="code">{$code}</div>
        <h1 class="title">{$safeTitle}</h1>
        <p class="message">{$safeMessage}</p>
        <a href="{$safeHomeUrl}" class="btn">返回首页</a>
    </div>
</body>
</html>
HTML;

        return response($html, $code)->header('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * 解析安全的首页链接（仅允许本站路径，避免配置注入外部跳转）
     */
    protected function resolveHomeUrl(): string
    {
        $homeUrl = '/';
        try {
            if (function_exists('config')) {
                $configured = config('trace.home_url');
                if (is_string($configured) && $configured !== ''
                    && (str_starts_with($configured, '/') || preg_match('#^https?://#i', $configured))
                ) {
                    $homeUrl = $configured;
                }
            }
            if (function_exists('url')) {
                $homeUrl = (string) url('/');
            }
        } catch (\Throwable) {
        }

        return $homeUrl;
    }

    /**
     * 获取错误标题
     *
     * @deprecated 直接使用 getCodeMeg() 即可，此方法仅作为语义别名保留
     */
    private function getErrorTitle(int $code): string
    {
        return $this->getCodeMeg($code);
    }

    /**
     * 获取错误表情符号
     */
    private function getErrorEmoji(int $code): string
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
     * 
     * 注意：此方法与 ExceptionNotifyTrait、ExceptionShowDebugHtmlTrait 中的 generateRequestId 方法
     * 功能相同但命名不同。在 Handle 类中使用 ExceptionTrait 时，会通过 insteadof 解决冲突。
     */
    private function generateRequestId(): string
    {
        try {
            if (function_exists('request') && request()) {
                $header = (string) request()->header('X-Request-ID', '');
                if ($header !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $header)) {
                    return $header;
                }
            }
        } catch (\Throwable $e) {
            // 忽略请求获取错误
        }
        return substr(bin2hex(random_bytes(6)), 0, 12);
    }

    /**
     * 渲染纯文本错误响应（用于 CLI 或简单场景）
     *
     * 与 bootstrap.php 的 _t_render() CLI 分支保持风格统一：
     * - 结构化 ANSI 颜色输出
     * - 背景高亮标题、▸ 字段列表、调试分区、分隔线
     *
     * @param string $message 错误消息
     * @param int $code HTTP 状态码
     * @return \Illuminate\Http\Response
     */
    public function respText(string $message, int $code = 500): \Illuminate\Http\Response
    {
        $code = $this->normalizeHttpCode($code);
        $isCli = PHP_SAPI === 'cli';
        $isDebug = config('app.debug', false);

        // CLI 模式：结构化 ANSI 输出（与 bootstrap.php 风格统一）
        if ($isCli) {
            $out = [];
            $out[] = '';
            $out[] = "  \033[48;5;196m\033[1;97m  ⚠ TRACE ERROR  \033[0m";
            $out[] = '';
            $out[] = "  \033[1;91m▸ Status:\033[0m  {$code}";
            $out[] = "  \033[1;91m▸ Message:\033[0m {$message}";

            if ($isDebug) {
                $out[] = '';
                $out[] = '  \033[0;90m── Debug ──\033[0m';
                $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10);
                foreach ($trace as $i => $t) {
                    $file = $t['file'] ?? 'unknown';
                    $line = $t['line'] ?? 0;
                    $out[] = "    #{$i} {$file}:{$line}";
                }
            }

            $out[] = '';
            $out[] = "  \033[0;90m  PHP:     \033[0m" . PHP_VERSION;
            try {
                $memUsage = memory_get_usage(true);
                $memPeak  = memory_get_peak_usage(true);
                // 安全调用 size_format，若不可用则回退到原生字节显示
                if (function_exists('size_format')) {
                    $out[] = "  \033[0;90m  Memory:  \033[0m" . size_format($memUsage) . ' (peak: ' . size_format($memPeak) . ')';
                } else {
                    $out[] = "  \033[0;90m  Memory:  \033[0m" . $memUsage . ' B (peak: ' . $memPeak . ' B)';
                }
            } catch (\Throwable) {}
            $out[] = "  \033[0;90m  ID:      \033[0m" . $this->generateRequestId();
            $out[] = "  \033[0;90m  Time:    \033[0m" . $this->formatCurrentTime();
            $out[] = '';
            $out[] = "  \033[0;90m" . str_repeat('─', 50) . "\033[0m";
            $out[] = '';

            $content = implode("\n", $out);
        } else {
            // Web 纯文本模式（极少使用，保持极简）
            $content = "Error {$code}: {$message}\n";
            if ($isDebug) {
                $content .= "\nStack Trace:\n";
                $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10);
                foreach ($trace as $i => $t) {
                    $file = $t['file'] ?? 'unknown';
                    $line = $t['line'] ?? 0;
                    $content .= "#{$i} {$file}:{$line}\n";
                }
            }
            $content .= "\n";
        }

        return response($content, $code)
            ->header('Content-Type', 'text/plain; charset=utf-8');
    }
}
