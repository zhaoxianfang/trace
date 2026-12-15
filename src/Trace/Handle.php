<?php

namespace zxf\Trace;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use ParseError;
use Throwable;
use zxf\Trace\Traits\AppEndTrait;
use zxf\Trace\Traits\ExceptionCustomCallbackTrait;
use zxf\Trace\Traits\ExceptionShowDebugHtmlTrait;
use zxf\Trace\Traits\ExceptionTrait;
use zxf\Trace\Traits\InfoCollectorTrait;
use zxf\Trace\Traits\ModelCollectorTrait;
use zxf\Trace\Traits\RouteCollectorTrait;
use zxf\Trace\Traits\SqlCollectorTrait;
use zxf\Trace\Traits\TraceResponseTrait;
use zxf\Trace\Traits\ViewCollectorTrait;

/**
 * Trace 调试处理器
 *
 * 核心功能:
 * - 监听和记录 SQL 查询（支持分组）
 * - 监听和记录模型事件
 * - 收集请求性能数据
 * - 提供调试信息输出
 *
 * 注意事项:
 * - 使用单例模式，但通过 requestId 进行请求级别的状态隔离
 * - 支持常驻内存环境（如 Octane、Swoole）
 *
 * @property-read int $startTime 请求开始时间（微秒时间戳）
 * @property-read int $startMemory 请求开始内存使用量（字节）
 * @property-read string $requestId 当前请求的唯一标识符
 * @property-read array $sqlList SQL查询列表
 * @property-read array $messages 调试消息列表
 * @property-read Throwable|null $currentException 当前异常对象
 *
 * @package zxf\Trace
 */
class Handle
{
    use AppEndTrait;
    use ExceptionCustomCallbackTrait;
    // 解决 generateRequestId 方法冲突：ExceptionShowDebugHtmlTrait 和 ExceptionNotifyTrait 都有此方法
    // ExceptionTrait 内部已经使用了 ExceptionCodeTrait 和 ExceptionNotifyTrait
    use ExceptionTrait {
        ExceptionTrait::generateRequestId insteadof ExceptionShowDebugHtmlTrait;
    }
    use ExceptionShowDebugHtmlTrait {
        ExceptionShowDebugHtmlTrait::generateRequestId as generateRequestIdFromHtmlTrait;
    }
    // 数据收集 Traits
    use SqlCollectorTrait;
    use ModelCollectorTrait;
    use ViewCollectorTrait;
    use RouteCollectorTrait;
    use InfoCollectorTrait;
    // 渲染 Trait
    use TraceResponseTrait;

    /** @var \Illuminate\Foundation\Application|null */
    protected $app;

    /** @var Router|null */
    protected $router;

    /** 请求开始时间（秒，浮点） */
    protected float $startTime = 0.0;

    /** 请求开始内存占用（字节） */
    protected int $startMemory = 0;

    /** 请求对象（常驻进程下每个请求会变化） */
    /** @var Request|null 注意不使用属性类型约束，避免外部历史写入或反序列化导致的 TypeError */
    protected $request = null;

    /** 响应对象（渲染调试面板时注入） */
    protected $response = null;

    protected array $config = [
        'tabs' => [
            'messages' => 'Messages',
            'base' => 'Base',
            'route' => 'Route',
            'view' => 'View',
            'models' => 'Models',
            'sql' => 'SQL',
            'exception' => 'Exception',
            'session' => 'Session',
            'request' => 'Request',
        ],
    ];

    protected array $sqlList = [];

    protected static array $modelList = [];

    // 请求 ID，用于区分不同请求
    protected ?string $requestId = null;

    protected array $messages = [];

    // 存储当前请求的异常信息
    protected ?Throwable $currentException = null;

    // SQL 列表最大条目数
    protected int $maxSqlListSize = 500;

    // 单条 SQL 最大长度
    protected int $maxSqlLength = 1500;

    // 最大绑定参数数量
    protected int $maxBindings = 50;

    // 全局标记：事件监听器是否已注册
    protected static bool $eventListenersRegistered = false;

    // 全局标记：当前正在处理的请求 ID
    protected static ?string $currentRequestId = null;

    // 请求计数器，用于追踪请求次数
    protected static int $requestCounter = 0;

    // 视图数据收集：按请求ID存储每个视图的详细信息（路径 + 参数）
    protected static array $viewDataCollector = [];

    // 模型事件类型标记：区分 DB查询 / 关联引用 / 写操作
    protected static array $modelEventTypes = [];

    /**
     * 实例化并初始化请求级别状态
     *
     * @param  Application|null  $app
     * @param  array  $config
     *
     * @throws BindingResolutionException
     */
    public function __construct(?Application $app = null, array $config = [])
    {
        // 生成唯一的请求 ID
        $this->requestId = $this->generateUniqueRequestId();

        // 更新全局当前请求 ID
        self::$currentRequestId = $this->requestId;
        self::$requestCounter++;

        // 配置合并提前到启用判断之前，保证最小实例也能拿到自定义 tabs 配置
        if (! empty($config)) {
            $this->config = array_merge($this->config, $config);
        }

        // 提前检查：如果 trace 未启用，跳过所有调试收集初始化
        // 仅在请求开始时做一次判断，避免重复调用 is_enable_trace()
        if (! is_enable_trace()) {
            return;
        }

        // 从配置读取限制值
        $this->loadConfigLimits();

        // 非静态属性覆写（保持默认值），避免动态属性问题
        $this->startMemory = memory_get_usage();

        if (! $app) {
            $app = app();
        }
        $this->app = $app;

        try {
            $this->router = $app->bound('router') ? $app['router'] : null;
        } catch (\Throwable) {
            $this->router = null;
        }

        // 安全获取开始时间
        $this->startTime = $this->getStartTime();

        // 请求对象：CLI / 尚未绑定 request 时可能不可用，不能抛异常
        try {
            if ($app->bound('request')) {
                $request = $app['request'];
                $this->request = $request instanceof Request ? $request : null;
            }
        } catch (\Throwable) {
            $this->request = null;
        }

        $this->listenModelEvent();
        $this->listenSql();
        $this->listenViewComposing();
    }

    /**
     * 生成请求级别的唯一标识
     *
     * 使用内置 random_bytes 避免 uniqid(..., true) 在并发/快进时钟下的低熵碰撞。
     */
    protected function generateUniqueRequestId(): string
    {
        try {
            return 'trace_' . bin2hex(random_bytes(12));
        } catch (\Throwable) {
            return uniqid('trace_', true);
        }
    }

    /**
     * 加载配置中的限制值
     */
    protected function loadConfigLimits(): void
    {
        $limits = config('trace.limits', []);
        if (! is_array($limits)) {
            return;
        }
        $this->maxSqlListSize = max(1, $this->toPositiveInt($limits['max_sql_count'] ?? 500, 500));
        $this->maxSqlLength = max(200, $this->toPositiveInt($limits['max_sql_length'] ?? 1500, 1500));
        $this->maxBindings = max(0, $this->toPositiveInt($limits['max_bindings'] ?? 50, 50));
        $this->maxModelCount = max(1, $this->toPositiveInt($limits['max_model_count'] ?? 1000, 1000));
    }

    /**
     * 将配置值安全转换为正整数（兼容字符串配置 / 非法值回退默认）
     */
    protected function toPositiveInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : $default;
        }
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * 获取 PHP 内存限制（字节），-1 表示无限制
     */
    protected function getMemoryLimitBytes(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return -1;
        }
        $last = strtolower($limit[strlen($limit) - 1]);
        $value = (int) $limit;

        return match ($last) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /**
     * 内存是否处于临界状态（>= 90% 限制）。
     *
     * 采集器在写入前调用：一旦内存临界即停止采集，
     * 从根源避免本调试包自身引发 “Allowed memory size ... exhausted” 致命错误。
     */
    public function isMemoryCritical(): bool
    {
        $limit = $this->getMemoryLimitBytes();
        if ($limit <= 0) {
            return false;
        }

        return memory_get_usage(true) > $limit * 0.9;
    }

    /**
     * 获取当前请求ID
     */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * 解析当前可用的 HTTP Request 对象（容器中的值可能失效或非 Request，需类型防御）
     */
    protected function resolveRequestObject(): ?Request
    {
        try {
            if ($this->request instanceof Request) {
                return $this->request;
            }
        } catch (\Throwable) {
            // 属性类型不匹配（被外部写入非法值）时重新解析
            $this->request = null;
        }

        try {
            if ($this->app && $this->app->bound('request')) {
                $candidate = $this->app['request'];
                if ($candidate instanceof Request) {
                    return $candidate;
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (function_exists('request')) {
                $candidate = request();
                if ($candidate instanceof Request) {
                    return $candidate;
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * 重置请求级状态（常驻进程 / 每次请求开始时调用）
     *
     * Handle 以单例形式存在。在 Octane / Swoole 等常驻进程下构造函数只执行一次，
     * 若不重置，requestId 与采集数据会跨请求共享，导致：
     *  - SQL / 模型 / 视图数据在多个请求间串味
     *  - sqlList 等数组无限增长直至 OOM
     * 因此中间件在每个请求开始时调用本方法，生成全新的请求身份并清空上一请求残留。
     */
    public function resetRequestState(?Request $request = null): void
    {
        $oldRequestId = $this->requestId;

        // 生成全新的请求身份，保证采集器按请求隔离
        $this->requestId = $this->generateUniqueRequestId();
        self::$currentRequestId = $this->requestId;
        self::$requestCounter++;
        $this->startMemory = memory_get_usage();
        $this->startTime = microtime(true);

        // 更新当前请求相关引用（常驻进程下请求对象会随每个请求变化）
        if ($this->app) {
            try {
                if ($this->app->bound('request')) {
                    $current = $this->app['request'];
                    if ($current instanceof Request) {
                        $this->request = $request ?? $current;
                    }
                }
                if ($this->app->bound('router')) {
                    $this->router = $this->app['router'];
                }
            } catch (\Throwable) {
                // 请求对象暂不可用时忽略，下次请求再刷新
            }
        }

        // 清空上一个请求遗留的采集数据，避免跨请求污染与内存累积
        if ($oldRequestId !== null) {
            unset(self::$modelList[$oldRequestId]);
            unset(self::$modelEventTypes[$oldRequestId]);
            unset(self::$viewDataCollector[$oldRequestId]);
        }
        $this->sqlList = [];
        $this->messages = [];
        $this->currentException = null;
        $this->response = null;

        // 即使 trace 未启用也要刷新请求身份：异常处理器在启用配置下可能仍依赖 requestId 做去重
        if (! is_enable_trace()) {
            return;
        }

        $this->loadConfigLimits();
    }

    /**
     * 刷新当前请求对象（中间件在请求进入时调用）
     */
    public function setRequest(?Request $request): void
    {
        $this->request = $request;
    }

    /**
     * 获取请求开始时间
     */
    protected function getStartTime(): float
    {
        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if ($requestTime === null && $this->app && $this->app->bound('request')) {
            try {
                $requestTime = $this->app['request']->server('REQUEST_TIME_FLOAT');
            } catch (\Throwable) {
                $requestTime = null;
            }
        }

        // REQUEST_TIME_FLOAT 在常驻进程 / CLI 下可能是过期值，仅当处于合理范围内才采用
        if (is_numeric($requestTime)) {
            $requestTimeFloat = (float) $requestTime;
            if ($requestTimeFloat > 0 && $requestTimeFloat <= microtime(true) + 1.0) {
                // 只采用不超过 5 秒前的值，避免 Octane 长驻进程沿用过旧的请求时间
                if (microtime(true) - $requestTimeFloat < 5.0) {
                    return $requestTimeFloat;
                }
            }
        }

        if (defined('LARAVEL_START') && is_float(LARAVEL_START) && microtime(true) - LARAVEL_START < 5.0) {
            return LARAVEL_START;
        }

        return microtime(true);
    }

    /**
     * 输出 Trace 调试信息
     *
     * @param  Response  $response  HTTP 响应对象
     * @return string Trace 调试 HTML 内容
     */
    public function output($response): string
    {
        if (! is_enable_trace()) {
            return '';
        }

        if (self::$currentRequestId !== $this->requestId) {
            return '';
        }

        $this->response = $response;

        // 解析可用的 HTTP 请求对象（显式传入的 request 优先，其次从容器/助手函数获取）
        $request = $this->resolveRequestObject();
        if (! $request) {
            return '';
        }
        $this->request = $request;

        $exception = [];
        $hasParseError = false;

        // 获取异常对象
        $exceptionObj = null;

        if ($this->currentException instanceof Throwable) {
            $exceptionObj = $this->currentException;
        } elseif (property_exists($response, 'exception') && ! empty($response->exception)) {
            $exceptionObj = $response->exception;
        } elseif (property_exists($this, 'initErr') && self::$initErr && ! empty(self::$message ?? null)) {
            $fileName = (self::$content['file:'] ?? '');
            $line = (int)(self::$content['line:'] ?? 0);
            $code = (int)(self::$content['code:'] ?? 500);
            $message = self::$message;
            $exceptionContent = $this->getExceptionContent(self::$errObj ?? new \Exception($message)) ?: '';

            $editor = $this->safeEditorProtocol((string) (config('trace.editor') ?? 'phpstorm'));
            $exception = [
                'message' => $message,
                'line' => $line,
                'exception' => [
                    'raw_html' => true,
                    'content' => $exceptionContent,
                ],
                'file' => [
                    'raw_html' => true,
                    'content' => '<span class="json-string-content" style="font-size:13px;"><a href="' . $this->escapeHtml($editor) . '://open?file=' . urlencode($fileName) . '&amp;line=' . $line . '" class="phpdebugbar-link">' . $this->escapeHtml($this->getFilePath($fileName)) . '#' . $line . '</a></span>',
                ],
                'code' => $code,
            ];
        }

        if ($exceptionObj instanceof Throwable) {
            $hasParseError = $exceptionObj instanceof ParseError;
            $exceptionString = $this->getExceptionContent($exceptionObj) ?: '';
            $fileName = $this->getFilePath($exceptionObj->getFile());
            $editor = $this->safeEditorProtocol((string) (config('trace.editor') ?? 'phpstorm'));
            // Throwable::getCode() 在 PHP 中可能返回 string/float（如 PDOException 的 SQLSTATE 字符串），
            // 不能直接用于 int 约束字段或算术比较，统一安全转换为 int
            $exception = [
                'message' => $exceptionObj->getMessage(),
                'line' => $exceptionObj->getLine(),
                'exception' => [
                    'raw_html' => true,
                    'content' => $exceptionString,
                ],
                'file' => [
                    'raw_html' => true,
                    'content' => '<span class="json-string-content" style="font-size:13px;"><a href="' . $editor . '://open?file=' . urlencode($exceptionObj->getFile()) . '&amp;line=' . $exceptionObj->getLine() . '" class="phpdebugbar-link">' . $this->escapeHtml($fileName . '#' . $exceptionObj->getLine()) . '</a></span>',
                ],
                'code' => $exceptionObj->getCode(),
            ];
        }

        [$sql, $sqlTimes] = $this->getSqlInfo();
        $messages = $this->messages;
        $base = $this->getBaseInfo($sqlTimes);
        $route = $this->getRouteInfo($hasParseError);
        $session = $this->getSessionInfo();
        $requestInfo = $this->getRequestInfo();
        $view = $this->getViewInfo();
        $models = $this->getModelList();

        // 页面Trace信息
        // 使用白名单映射替代变量变量（$$name），防止潜在的安全风险
        $trace = [];
        $dataMap = [
            'messages' => $messages,
            'sql' => $sql,
            'base' => $base,
            'route' => $route,
            'view' => $view,
            'models' => $models,
            'exception' => $exception,
            'session' => $session,
            'request' => $requestInfo,
        ];
        $tabs = is_array($this->config['tabs'] ?? null) ? $this->config['tabs'] : [];
        foreach ($tabs as $name => $title) {
            if (! is_string($name) || ! is_string($title)) {
                continue;
            }
            $name = strtolower($name);
            $sourceData = $dataMap[$name] ?? [];
            $result = [];
            if (is_array($sourceData)) {
                foreach ($sourceData as $subTitle => $item) {
                    $result[$subTitle] = $item;
                }
            }
            $showTips = in_array($name, ['messages', 'sql', 'models']) && ! empty($result) ? ' (' . count($result) . ')' : '';
            $showTips = in_array($name, ['exception']) && ! empty($result) ? ' 🔴' : $showTips;

            $trace[$title . $showTips] = ! empty($result) ? $result : $this->getEmptyTips($name);
        }

        // 释放请求级采集数据：每个请求渲染完成后清空，
        // 既降低内存占用，也避免常驻进程（Octane/Swoole）下数据跨请求累积。
        $this->sqlList = [];
        $this->messages = [];
        unset(self::$modelList[$this->requestId]);
        unset(self::$modelEventTypes[$this->requestId]);
        unset(self::$viewDataCollector[$this->requestId]);

        try {
            $this->traceEndHandle($trace);
        } catch (Throwable $e) {
            if (config('app.debug', false)) {
                error_log('[Trace] traceEndHandle failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            }
            return '';
        }

        $httpRequest = $this->request instanceof Request ? $this->request : null;
        if ($httpRequest !== null && $httpRequest->isMethod('get') && ! $httpRequest->expectsJson() && ! ($response instanceof \Illuminate\Http\JsonResponse) && ! $this->isProductionEnvironment()) {
            return $this->randerPage($trace);
        }

        return '';
    }

    /**
     * 安全判断当前是否为生产环境（应用未完成引导时按生产环境处理，避免泄露调试信息）
     */
    protected function isProductionEnvironment(): bool
    {
        try {
            if ($this->app && method_exists($this->app, 'environment')) {
                $environment = $this->app->environment();
                if (is_string($environment) && $environment !== '') {
                    return strtolower($environment) === 'production';
                }
                return (bool) $this->app->environment('production');
            }
        } catch (\Throwable) {
        }

        return true;
    }

    /**
     * 获取空状态下的tab提示信息
     */
    private function getEmptyTips(?string $tabName = ''): array
    {
        [$message, $tips] = match (strtolower($tabName)) {
            'messages' => ['暂无调试内容', '可使用 trace(mixed ...$args) 函数进行调试'],
            'sql' => ['暂无 SQL 查询', '执行数据库操作后将在此显示'],
            'view' => ['没有加载视图', '加载 Blade 视图后将在此显示'],
            'exception' => ['暂无异常信息', ''],
            'models' => ['暂无模型操作记录', 'Eloquent 模型操作将在此显示'],
            'route' => ['暂无路由信息', ''],
            'base' => ['暂无基础信息', ''],
            'session' => ['暂无会话信息', ''],
            default => ['暂无内容', ''],
        };

        return [
            [
                'is_empty_tips' => true,
                'message' => $message,
                'tips' => $tips,
            ],
        ];
    }

    /**
     * 添加调试信息
     */
    public function addMessage(mixed $var1, string $type = 'trace'): void
    {
        if (! is_enable_trace() || $this->isMemoryCritical()) {
            return;
        }

        // 消息数量上限保护，防止循环内 trace() 导致内存无限增长
        if (count($this->messages) >= $this->maxSqlListSize) {
            array_shift($this->messages);
        }

        $stacktrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);
        $stackItem = $stacktrace[0] ?? [];

        foreach ($stacktrace as $traceItem) {
            if (! isset($traceItem['file']) || str_contains($traceItem['file'], '/vendor/')
                || str_contains($traceItem['file'], '\\vendor\\')
                || str_contains($traceItem['file'], '/zxf/trace/')
            ) {
                continue;
            }

            $stackItem = $traceItem;
            break;
        }

        if (empty($stackItem) || ! isset($stackItem['file'])) {
            return;
        }

        $baseFilePath = $this->getFilePath($stackItem['file']);
        $this->messages[] = [
            'var' => $var1,
            'local' => basename($baseFilePath) . '#' . ($stackItem['line'] ?? 0),
            'type' => 'trace',
            'right' => strtoupper($type),
            'file_path' => $stackItem['file'],
            'base_path' => $baseFilePath,
            'line' => $stackItem['line'] ?? 1,
        ];
    }

    /**
     * 获取相对项目根目录的文件路径
     */
    public function getFilePath($file = ''): string
    {
        if (empty($file) || ! is_string($file)) {
            return '';
        }

        $basePath = function_exists('base_path') ? (string) (base_path() ?: '') : '';

        // 防御：base_path 为空时无法做相对化，直接原样返回
        if ($basePath === '') {
            return $file;
        }

        $realBase = realpath($basePath);
        $realFile = realpath($file);
        if ($realBase !== false && $realFile !== false && str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
            return ltrim(substr($realFile, strlen($realBase)), DIRECTORY_SEPARATOR);
        }

        $normalizedBase = rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR;
        if (str_starts_with($file, $normalizedBase)) {
            return substr($file, strlen($normalizedBase));
        }

        return $file;
    }

    /**
     * 校验编辑器协议名，防止恶意配置注入到 href 属性
     */
    protected function safeEditorProtocol(string $editor): string
    {
        $editor = trim($editor);
        if ($editor === '' || ! preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*$/', $editor)) {
            return 'phpstorm';
        }

        return $editor;
    }
}
