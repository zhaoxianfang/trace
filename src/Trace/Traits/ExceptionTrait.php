<?php

namespace zxf\Trace\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use ParseError;
use Throwable;
use zxf\Trace\ErrorCatalog;

/**
 * 异常处理Trait
 */
trait ExceptionTrait
{
    // 解决 generateRequestId 方法冲突：ExceptionCodeTrait 和 ExceptionNotifyTrait 都有此方法
    use ExceptionCodeTrait {
        ExceptionCodeTrait::generateRequestId insteadof ExceptionNotifyTrait;
    }
    use ExceptionNotifyTrait {
        ExceptionNotifyTrait::generateRequestId as generateRequestIdFromNotifyTrait;
    }

    // 可使外部调用的处理好的错误码
    public static int $code = 500;

    // 可使外部调用的处理好的错误信息
    public static string $message = '出错啦!';

    // 是否为系统错误
    public static bool $isSysErr = false;

    // 是否为用户错误
    public static bool $isUserErr = false;

    // 是否初始化过异常信息
    public static bool $initErr = false;

    // 错误信息
    public static array $content = [];

    // 异常对象（可能未初始化）
    public static ?Throwable $errObj = null;

    public function initError(Throwable $e): void
    {
        // 重置所有静态状态，确保每次异常处理都是干净的
        self::$initErr = false;
        self::$isSysErr = false;
        self::$isUserErr = false;
        self::$content = [];
        self::$code = 500;
        self::$message = '出错啦!';
        self::$errObj = null;

        $this->setStatusCode($e);
        self::$isSysErr = self::isSystemException($e);
        // 先确定 isUserErr / isSysErr，再计算友好消息，
        // 否则 setErrorMessage() 读到的永远是上一轮异常残留的标志位
        $this->setErrorMessage($e);
        // setError() 内部以 initErr 作为递归守卫，必须在调用它之前置位，
        // 否则会形成 initError → setError → initError 的无限递归。
        self::$initErr = true;
        $this->setError($e);

        // 存储当前异常信息，供 Handle::output() 方法使用
        // 注意：使用 $this->currentException 而不是静态变量，以支持多实例
        if (property_exists($this, 'currentException')) {
            $this->currentException = $e;
        }
    }

    /**
     * 安全提取异常的状态码（int）
     *
     * PHP 8.4+ 起 Throwable 仍允许自定义异常声明更宽的 code 属性类型，
     * PDOException 等内置异常在部分路径下也会返回 string（SQLSTATE）。
     * 统一转换为 int，非数字字符串/浮点/对象一律视为 0，避免后续 int 约束字段报错。
     */
    public static function normalizeExceptionCode(mixed $code): int
    {
        if (is_int($code)) {
            return $code;
        }
        if (is_string($code) && preg_match('/^-?\d+$/', trim($code))) {
            return (int) $code;
        }
        if (is_float($code) && is_finite($code)) {
            return (int) $code;
        }
        if (is_bool($code)) {
            return $code ? 1 : 0;
        }

        return 0;
    }

    /**
     * 写入错误日志
     *
     * 优先使用 Laravel 日志通道（Log facade / logger()），
     * 框架不可用或写入失败时退回系统 error_log，保证任何环境都不静默丢失日志。
     *
     * 注意：不再把 `log_already_recorded` 写回请求参数（旧实现会污染输入、且可被
     * 用户请求参数伪造）；去重标记由 TraceExceptionHandler 存放在 request attributes。
     *
     * @param  Throwable  $e  异常对象
     */
    public function writeLog(Throwable $e): void
    {
        if (! self::$initErr) {
            $this->initError($e);
        }
        $message = self::$isSysErr ? (string) $e->getMessage() : self::$message;
        $context = [
            'exception' => get_class($e),
            'code' => self::$code,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];

        // 1. 优先走 Laravel 日志系统（支持多通道、结构化上下文、日志轮转与集中采集）
        try {
            if (function_exists('app') && app()->bound('log')) {
                app('log')->error('[Trace] ' . $message, $context);
                return;
            }
        } catch (Throwable) {
            // 日志系统不可用，退回 error_log
        }

        // 2. 兜底：系统 error_log（不依赖框架，单行输出避免日志注入）
        try {
            $line = str_replace(["\r", "\n"], ' ', sprintf(
                '[%s] [Trace] %s | %s:%d | %s',
                date('Y-m-d H:i:s'),
                $message,
                $e->getFile(),
                $e->getLine(),
                get_class($e)
            ));
            @error_log($line);
        } catch (Throwable) {
            // 静默处理，避免日志失败反过来打断异常处理流程
        }
    }

    /**
     * 获取 HTTP 状态码
     */
    protected function setStatusCode(Throwable $e): int
    {
        // 统一委托 ErrorCatalog::statusForException()（与 CustomExceptionHandler、
        // TraceExceptionHandler、FallbackExceptionHandler 共用同一套映射）
        self::$code = ErrorCatalog::statusForException($e);

        return self::$code;
    }

    /**
     * 获取用户友好的错误信息
     */
    protected function setErrorMessage(Throwable $e): string
    {
        if (str_contains(strtoupper($e->getMessage()) , 'SQLSTATE')) {
            // 通过错误消息中是否包含 SQLSTATE 字符串来判断是否为数据库相关异常。
            // 仅标记为系统错误，不再强行改写 self::$code，否则会覆盖 setStatusCode()
            // 已正确映射的状态码（例如重复插入 QueryException 应返回 409 而非 500），
            // 造成「响应错误码与实际异常不符」。
            self::$isSysErr = true;
        }
        // if (App::environment('production') || ! config('app.debug') || self::$isSysErr) {
        $isProduction = $this->isProductionEnvironment();
        $debug = $this->isDebugEnabled();
        // 生产环境、关闭调试或系统错误：统一返回状态码对应的友好提示；仅当“非生产 + 调试 + 用户错误”时透出原始消息
        if ($isProduction || ! $debug || self::$isSysErr || ! self::$isUserErr) {
            // 生产环境 || 关闭调试 || 系统错误 => 返回错误码对应的提示信息
            self::$message = $this->getCodeMeg(self::$code);
        } else {
            self::$message = $e->getMessage();
        }

        if (empty(self::$message)) {
            self::$message = $this->getCodeMeg(self::$code);
        }

        return self::$message;
    }

    /**
     * 当前是否为生产环境（应用不可用 / 配置读取失败时按生产环境处理，避免泄露细节）
     */
    protected function isProductionEnvironment(): bool
    {
        return \zxf\Trace\Helpers\EnvHelper::isProduction();
    }

    /**
     * 调试开关（配置不可用时视为关闭）
     */
    protected function isDebugEnabled(): bool
    {
        return \zxf\Trace\Helpers\EnvHelper::isDebug();
    }

    /**
     * 判断请求是否应按 JSON / API 方式响应错误
     *
     * 统一口径（TraceExceptionHandler / CustomExceptionHandler / FallbackExceptionHandler 共用）：
     * - ValidationException / AuthenticationException 一律 JSON（Laravel 语义）
     * - Request::expectsJson() 为真（Accept: application/json / X-Requested-With: XMLHttpRequest）
     * - 路径命中 api/*
     * - 非 GET 请求（POST/PUT/PATCH/DELETE 通常为写接口）
     *
     * @param  mixed  $request  Request 对象或 null
     * @param  Throwable|null  $e  当前异常
     */
    public function isApiOrJsonRequest($request, ?Throwable $e = null): bool
    {
        if ($e instanceof \Illuminate\Validation\ValidationException
            || $e instanceof \Illuminate\Auth\AuthenticationException
        ) {
            return true;
        }

        if (! is_object($request)) {
            return false;
        }

        if (method_exists($request, 'expectsJson') && $request->expectsJson()) {
            return true;
        }
        if (method_exists($request, 'is') && $request->is('api/*')) {
            return true;
        }
        if (method_exists($request, 'isMethod') && ! $request->isMethod('get')) {
            return true;
        }

        return false;
    }

    protected function setError(Throwable $e): array
    {
        if (! self::$initErr) {
            $this->initError($e);
        }
        self::$content = [
            'message:' => self::$message,   // 返回用户自定义的异常信息
            'code:' => self::$code,         // 返回用户自定义的异常代码
            'file:' => $e->getFile(),       // 返回发生异常的PHP程序文件名
            'line:' => $e->getLine(),       // 返回发生异常的代码所在行的行号
            // "trace:"     => $e->getTrace(),      //返回发生异常的传递路线
            // "传递路线String" => $e->getTraceAsString(),//返回发生异常的传递路线
        ];

        self::$errObj = $e; // 记录整个异常信息

        return self::$content;
    }

    /**
     * 判断是否为系统错误
     */
    private static function isSystemException(Throwable $exception): bool
    {
        // zxf/tools 扩展包中的错误不算系统错误
        $filePath = $exception->getFile();
        if (str_contains($filePath, 'zxf/tools') || str_contains($filePath, 'zxf\tools')) {
            return false;
        }

        // 空消息 || 包含中文 || 4xx 的错误通常是人为提示或客户端错误，不算系统错误
        $exceptionCode = self::normalizeExceptionCode($exception->getCode());
        if (empty($message = $exception->getMessage()) || preg_match('/[\x{4e00}-\x{9fa5}]/u', $message) || ($exceptionCode >= 400 && $exceptionCode < 500)) {
            // 4xx 状态码 (客户端错误) -> 通常是用户/调用方错误
            // 很可能是人为的 abort() 调用 或者用户提交的数据错误等
            // 先标记为用户错误，原始消息是否透出由 setErrorMessage() 按环境/调试开关决定
            self::$isUserErr = true;

            return false;
        }

        // 致命错误
        if (self::isFatalError($exception)) {
            // 判断是否为致命错误
            return true;
        }

        return match (true) {
            $exception instanceof \ErrorException => true, // 运行时错误
            $exception instanceof \Illuminate\Database\QueryException => true, // 数据库查询错误
            $exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException => true, // 模型未找到
            $exception instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException => true, // 路由未找到
            $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpException => true, // 通用HTTP错误
            $exception instanceof \BadMethodCallException => true, // 当调度的操作方法不存在时
            $exception instanceof \JsonException => true, // json 编码、解码错误
            $exception instanceof \Symfony\Component\HttpFoundation\File\Exception\FileException => false, // 文件上传错误
            $exception instanceof \Illuminate\Validation\ValidationException => false, // 验证错误
            $exception instanceof \Illuminate\Auth\AuthenticationException => false, // 认证错误
            $exception instanceof \Illuminate\Auth\Access\AuthorizationException => false, // 未授权的 Policy 错误
            $exception instanceof \Illuminate\Session\TokenMismatchException => false, // 当 CSRF 令牌不匹配,token 错误
            default => false,
        };
    }

    /**
     * 判断是否为致命错误
     */
    protected static function isFatalError(Throwable $exception): bool
    {
        return
            $exception instanceof ParseError // 语法错误，如语法拼写不正确。
            // || $exception instanceof \Error
            || $exception instanceof \TypeError // 类型错误，例如传递的参数类型不符合预期
            || $exception instanceof \DivisionByZeroError // 除以零的错误
            || $exception instanceof \AssertionError // 断言失败的错误
            || $exception instanceof \Symfony\Component\ErrorHandler\Error\FatalError; // 致命错误
        // || $exception instanceof \RuntimeException // 运行时异常，比如操作系统相关错误
    }

    /**
     * 获取当前请求对应的模块异常处理类（统一解析逻辑，避免两处重复）
     */
    protected function resolveModuleExceptionHandlerClass(): ?string
    {
        try {
            $moduleName = $this->getModuleName();
            if ($moduleName === '' || preg_match('/[^A-Za-z0-9_\\\\]/', $moduleName)) {
                return null;
            }

            $modulesExceptions = trace_modules_name() . '\\' . $moduleName . '\\Exceptions\\Handler';
            if (class_exists($modulesExceptions) && method_exists($modulesExceptions, 'render')) {
                return $modulesExceptions;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    // 是否自定义模块异常接管类
    public function hasModuleCustomException(): bool
    {
        return $this->resolveModuleExceptionHandlerClass() !== null;
    }

    // 模块下自定义的异常接管类
    public function handleModulesCustomException(Throwable $e, $request)
    {
        // 如果模块下定义了自定义的异常接管类 Handler，则交由模块下的异常类自己处理
        $modulesExceptions = $this->resolveModuleExceptionHandlerClass();
        if ($modulesExceptions === null) {
            return false;
        }

        try {
            $handlerInstance = new $modulesExceptions();
            $customRes = $handlerInstance->render($request, $e);
        } catch (Throwable $err) {
            // 记录错误日志
            $this->writeLog($err);
            // 模块处理器自身异常时返回 false，让上层走兜底渲染，而不是退出进程
            return false;
        }

        // 处理器返回空结果表示未处理，交由后续流程
        if ($customRes === null || $customRes === false || $customRes === '') {
            return false;
        }

        if (is_string($customRes)) {
            $this->showExitMessage($e);
        }

        return $customRes;
    }

    private function getModuleName(): string
    {
        $moduleName = get_trace_module_name();
        if (empty($moduleName) || strtolower($moduleName) == 'app') {
            $moduleName = get_trace_url_module_name();
        }

        return ucwords($moduleName, "_- \t\r\n");
    }

    /**
     * 获取异常代码片段
     *
     * 注意：添加异常处理，确保文件操作安全
     * 注意：返回的 HTML 已经过安全处理，可直接在视图中使用 {!! !!} 渲染
     *
     * @return false|string
     */
    private function getExceptionContent(Throwable $e): false|string
    {
        $errLine = $e->getLine();
        $startLine = max(1, $errLine - 4);
        $endLine = $errLine + 4;
        $filePath = $e->getFile();

        // 检查行号是否合理
        if ($startLine <= 0 || $endLine < $startLine || $errLine <= 0) {
            return false;
        }

        // 限制读取行数，防止内存溢出
        $maxLinesToRead = 50;
        if ($endLine - $startLine > $maxLinesToRead) {
            $endLine = $startLine + $maxLinesToRead;
        }

        // 检查文件是否存在且可读
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            return false;
        }

        // 安全检查：确保文件在允许的目录内（防止目录遍历）
        $realFilePath = realpath($filePath);
        $basePath = realpath(base_path() ?: '');
        if ($realFilePath === false || $basePath === false || ! str_starts_with($realFilePath, rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return false;
        }

        // 初始化结果数组和当前行计数器
        $exceptionCode = '';
        $currentLine = 0;
        $file = null;

        try {
            // 打开文件
            $file = fopen($filePath, 'r');
            if ($file === false) {
                return false;
            }

            // 循环读取每一行直到到达指定行范围或文件结束
            while (($line = fgets($file)) !== false) {
                $currentLine++;
                if ($currentLine >= $startLine && $currentLine <= $endLine) {
                    // 限制每行长度
                    if (strlen($line) > 600) {
                        $line = mb_strcut($line, 0, 600, 'UTF-8') . "... [TRUNCATED]\n";
                    }
                    // HTML 转义，防止 XSS（保留缩进空格）；非法 UTF-8 用替代字符，避免整行为空
                    $escapedLine = htmlspecialchars($line, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
                    // 保留换行符用于 pre 标签显示
                    if ($currentLine == $errLine) {
                        $exceptionCode .= '<span class="error-line-code">'.sprintf('%4d', $currentLine).'| '.$escapedLine.'</span>';
                    } else {
                        $exceptionCode .= sprintf('%4d', $currentLine).'| '.$escapedLine;
                    }
                }
                if ($currentLine > $endLine) {
                    break;
                }
            }
        } catch (\Throwable) {
            return false;
        } finally {
            if ($file !== null && is_resource($file)) {
                fclose($file);
            }
        }

        return $exceptionCode;
    }

    // 显示错误信息
    public function debug(Throwable $e): Response|JsonResponse
    {
        if (! self::$initErr) {
            $this->initError($e);
        }

        $file = $e->getFile();
        $line = $e->getLine();

        // 获取异常代码内容
        $exceptionContent = $this->getExceptionContent($e);

        $content = [
            [
                'label' => '异常信息',
                'type' => 'text',
                'value' => self::$message,
            ], [
                'label' => '状态码',
                'type' => 'text',
                'value' => self::$code,
            ],             [
                'label' => '异常文件',
                'type' => 'debug_file',
                'value' => $this->getRelativePath($file) . ':' . $line . ' (行)',
                'file' => $file,
                'line' => $line,
            ], [
                'label' => '异常代码',
                'type' => 'code_html',  // 使用 code_html 类型表示已包含 HTML 标签
                'value' => $exceptionContent,
            ], [
                'label' => '异常堆栈',
                'type' => 'code',
                'value' => $this->getRelativePath($e->getTraceAsString()),
            ],
        ];
        // 如果是语法错误，$showTrace 为 true 就会陷入死循环
        $showTrace = ! $e instanceof ParseError;

        return $this->outputDebugHtml($content, self::$code.':'.self::$message, self::$code, $showTrace);
    }

    /**
     * 获取相对于项目根目录的路径（委托 EnvHelper::relativePath 单一实现）
     */
    protected function getRelativePath(string $path): string
    {
        return \zxf\Trace\Helpers\EnvHelper::relativePath($path);
    }
}
