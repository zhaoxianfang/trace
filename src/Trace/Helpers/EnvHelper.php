<?php

namespace zxf\Trace\Helpers;

/**
 * 运行环境与调试开关辅助（单一实现）
 *
 * 统一 `app.debug` / `APP_ENV=production` 的判断逻辑，
 * 避免 TraceExceptionHandler、CustomExceptionHandler、EmergencyRenderer、
 * FallbackExceptionHandler、ExceptionTrait 各自实现导致口径不一致。
 *
 * 设计原则：
 * - 配置系统不可用 / 容器未启动 / 任何异常 → 安全默认值（debug=false，production=true），避免泄露调试信息
 * - 优先读取 Laravel config('app.debug')（支持 config:cache 与运行时覆盖）
 * - 回退读取环境变量 APP_DEBUG / APP_ENV
 *
 * @package zxf\Trace\Helpers
 */
class EnvHelper
{
    /**
     * 是否开启调试模式（配置不可用时视为关闭）
     */
    public static function isDebug(): bool
    {
        try {
            if (function_exists('config')) {
                $configured = config('app.debug');
                if (is_bool($configured)) {
                    return $configured;
                }
                // config:cache / env() 被序列化后可能为字符串 "1"/"0"
                if (is_string($configured) || is_int($configured)) {
                    return in_array(strtolower(trim((string) $configured)), ['true', '1', 'yes', 'on'], true);
                }
            }
        } catch (\Throwable) {
        }

        $debug = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? getenv('APP_DEBUG');
        if ($debug === false || $debug === null) {
            return false;
        }
        if (is_string($debug)) {
            return in_array(strtolower($debug), ['true', '1', 'yes', 'on'], true);
        }

        return (bool) $debug;
    }

    /**
     * 读取 trace 配置项（带默认值，配置系统不可用时返回默认值）
     *
     * 单一读取入口，避免各处重复写 `config('trace.xxx', default)` 及 try/catch。
     *
     * @param  string  $key  点分路径，如 'editor' / 'limits.max_sql_count'
     * @param  mixed   $default  默认值
     */
    public static function config(string $key, mixed $default = null): mixed
    {
        try {
            if (function_exists('config')) {
                $value = config('trace.' . ltrim($key, '.'));
                if ($value !== null) {
                    return $value;
                }
            }
        } catch (\Throwable) {
            // 配置系统不可用，返回默认值
        }

        return $default;
    }


    /**
     * 在静默错误报告的状态下执行回调，结束后恢复原 error_reporting 级别
     *
     * 避免像旧版那样在整个进程生命周期内调用 error_reporting(0) 导致后续诊断信息丢失。
     *
     * @template T
     * @param  callable():T  $callback
     * @return T
     */
    public static function muteErrors(callable $callback)
    {
        $previousDisplay = ini_get('display_errors');
        $previousReporting = error_reporting();
        @ini_set('display_errors', '0');
        error_reporting(0);

        try {
            return $callback();
        } finally {
            @ini_set('display_errors', $previousDisplay === false ? '0' : $previousDisplay);
            error_reporting($previousReporting);
        }
    }

    /**
     * 解析安全的首页链接（仅允许站内路径或 http(s) URL，避免配置注入外部跳转）
     *
     * 优先级：trace.home_url 配置 → Laravel url('/') → '/' 兜底。
     * 单一实现，供 ExceptionCodeTrait 与 EmergencyRenderer 复用。
     */
    public static function homeUrl(): string
    {
        try {
            $configured = self::config('home_url');
            if (is_string($configured) && $configured !== ''
                && (str_starts_with($configured, '/') || preg_match('#^https?://#i', $configured))
            ) {
                return $configured;
            }
        } catch (\Throwable) {
        }

        try {
            if (function_exists('url')) {
                $url = (string) url('/');
                if ($url !== '') {
                    return $url;
                }
            }
        } catch (\Throwable) {
        }

        return '/';
    }

    /**
     * 将绝对路径转换为相对项目根目录的路径（单一实现）
     *
     * - 空路径 / base_path 不可用时原样返回
     * - 优先 realpath 归一化（处理符号链接与 ../ 归一）
     * - 仅前缀相同（/app 与 /app2）不视为项目内路径，避免误截断
     * - 堆栈字符串（多行）逐行替换项目内路径
     */
    public static function relativePath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        try {
            $basePath = function_exists('base_path') ? (string) (base_path() ?: '') : '';
        } catch (\Throwable) {
            // 容器未就绪（如测试/引导阶段）时 base_path() 不可用，原样返回
            return $path;
        }
        if ($basePath === '') {
            return $path;
        }

        $realBase = realpath($basePath);
        $realFile = realpath($path);
        if ($realBase !== false && $realFile !== false
            && str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)
        ) {
            return ltrim(substr($realFile, strlen($realBase)), DIRECTORY_SEPARATOR);
        }

        $normalizedBase = rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR;
        if (str_contains($path, "\n")) {
            // 堆栈字符串：将项目内路径逐行替换为相对路径
            return str_replace($normalizedBase, '', $path);
        }
        if (str_starts_with($path, $normalizedBase)) {
            return substr($path, strlen($normalizedBase));
        }

        return $path;
    }

    /**
     * 解析 memory_limit 配置为字节数（单一实现）
     *
     * @param  bool  $fromIni  为 true（默认）时读取 ini_get('memory_limit')；
     *                         否则把 $raw 视为 memory_limit 字符串进行解析
     * @param  string  $raw  memory_limit 字符串（$fromIni 为 false 时使用）
     * @return int 字节数；无限制/无法解析返回 -1
     */
    public static function memoryLimitBytes(bool $fromIni = true, string $raw = ''): int
    {
        $limit = trim($fromIni ? (string) ini_get('memory_limit') : $raw);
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
     * 解析错误页视图（单一白名单入口）
     *
     * 错误页只允许渲染以下来源，杜绝 Symfony ErrorHandler / 第三方异常页 / 任意自定义视图：
     * 1. 本包内置错误视图 `trace::error`（及宿主通过 vendor:publish --tag=trace-views 发布的
     *    `trace::errors.*` 覆盖视图）
     * 2. Laravel 自带错误视图 `errors::{code}` / `errors::{N}xx`——仅限宿主通过
     *    `php artisan vendor:publish --tag=laravel-errors` 发布到 `resources/views/errors/` 的页面；
     *    框架内置兜底目录（vendor/laravel/.../Exceptions/views）不纳入，避免绕开本包统一样式。
     *
     * 说明：
     * - `{N}xx` 仅匹配 3 位状态码百位段兜底（如 404 → 4xx），与 Laravel Handler 的规则一致
     * - 其余一切视图名（含 trace.fallback_handler.custom_error_view 中的任意外部视图）均不渲染
     *
     * 优先级：trace::errors.*（宿主覆盖）→ 宿主发布的 errors::{code} → errors::{N}xx → trace::error
     *
     * @param  int  $code  HTTP 状态码
     * @param  string  $customView  宿主配置的自定义错误视图（仅允许 trace::errors.* 形式）
     * @return string|null  可渲染的视图名；无匹配时返回 null，由调用方走内置兜底模板
     */
    public static function resolveErrorView(int $code, string $customView = ''): ?string
    {
        $candidates = [];
        if ($customView !== '') {
            $customView = ltrim($customView, ':');
            // 仅允许本包错误视图命名空间（防范任意视图注入 / 第三方错误页）
            if (str_starts_with($customView, 'trace::errors.')) {
                $candidates[] = $customView;
            }
        }

        // Laravel 发布错误视图（publish --tag=laravel-errors 后存在于 resources/views/errors/）
        $candidates[] = 'errors::' . $code;
        $generalCode = substr((string) $code, 0, 1) . 'xx';
        $candidates[] = 'errors::' . $generalCode;

        // 本包统一错误视图（最终候选，保证一定有本包页面可用）
        $candidates[] = 'trace::error';

        try {
            if (! function_exists('view')) {
                return null;
            }
            self::ensureTraceViewNamespace();
            // Laravel 的 errors 命名空间只在 Handler::renderHttpException() 里通过
            // RegisterErrorViewPaths 注册；Trace 接管异常渲染时不会走到那里，
            // 这里复用框架原生类补注册（不重复造轮子），确保宿主发布的 errors::{code} 可被发现。
            self::ensureLaravelErrorViewNamespace();

            $view = view();

            if (! is_object($view) || ! method_exists($view, 'exists')) {
                return null;
            }

            foreach ($candidates as $viewName) {
                if ($view->exists($viewName) && self::isErrorViewAllowed($viewName)) {
                    return $viewName;
                }
            }
        } catch (\Throwable) {
            // 视图系统不可用，返回 null 让调用方走内置兜底模板
        }

        return null;
    }

    /**
     * 判断候选错误视图是否在白名单内（防框架内置兜底目录 / 外部视图混入）
     *
     * - trace::error / trace::errors.* → 白名单（本包视图）
     * - errors::{code} / errors::{N}xx → 仅当实际解析到的文件位于宿主 resources/views/errors/
     *   （即通过 vendor:publish --tag=laravel-errors 发布）时才允许；
     *   Laravel 框架内置的 vendor/laravel/.../Exceptions/views 不算“宿主发布”，要回退到本包 trace::error。
     */
    private static function isErrorViewAllowed(string $viewName): bool
    {
        if ($viewName === 'trace::error' || str_starts_with($viewName, 'trace::errors.')) {
            return true;
        }

        if (! str_starts_with($viewName, 'errors::')) {
            return false;
        }

        $resolved = self::resolveViewFilePath($viewName);
        if ($resolved === null || $resolved === '') {
            return false;
        }

        return self::isHostPublishedErrorView($resolved);
    }

    /**
     * 取视图名对应的真实文件路径（不依赖内部缓存）
     */
    private static function resolveViewFilePath(string $viewName): ?string
    {
        try {
            $view = view();
            if (! is_object($view) || ! method_exists($view, 'getFinder')) {
                return null;
            }
            $finder = $view->getFinder();
            if (! is_object($finder) || ! method_exists($finder, 'find')) {
                return null;
            }
            $path = $finder->find($viewName);
            return is_string($path) ? $path : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 判断文件是否属于“宿主发布的 Laravel 错误视图”（resources/views/errors/）
     *
     * 目录规则：位于某个 `<view.paths>/errors/` 目录之内，且不在框架 vendor 内置目录中。
     */
    private static function isHostPublishedErrorView(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        // 框架内置错误视图目录（不可作为“宿主发布”使用）
        $frameworkErrorDir = '/vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/';
        if (str_contains($normalized, $frameworkErrorDir)) {
            return false;
        }

        // 宿主资源目录：config('view.paths') 中每个 path 下的 errors 子目录
        try {
            $paths = config('view.paths');
            if (! is_array($paths)) {
                $paths = [];
            }
            // 未配置 view.paths 时按资源路径安全推导
            if ($paths === []) {
                $resourceBase = function_exists('resource_path') ? (string) resource_path() : '';
                if ($resourceBase !== '') {
                    $paths[] = $resourceBase . '/views';
                }
            }
            foreach ($paths as $base) {
                if (! is_string($base) || $base === '') {
                    continue;
                }
                $errorDir = rtrim(str_replace('\\', '/', $base), '/') . '/errors/';
                if (str_starts_with($normalized, $errorDir)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            // 配置不可用时保守返回 false（安全回退到本包 trace::error）
        }

        return false;
    }

    /**
     * 确保 Laravel 原生 errors 命名空间已注册（复用框架 RegisterErrorViewPaths）
     *
     * 等价于 `Handler::renderHttpException()` 内的调用：
     * `errors::` 指向 config('view.paths') 各目录下的 errors 子目录 + 框架内置错误视图目录。
     * 仅在尚未注册时补注册，避免覆盖宿主已自定义的 hints。
     */
    public static function ensureLaravelErrorViewNamespace(): void
    {
        try {
            if (! function_exists('view')) {
                return;
            }
            $view = view();
            if (! is_object($view) || ! method_exists($view, 'getFinder')) {
                return;
            }
            $finder = $view->getFinder();
            if (! is_object($finder) || ! method_exists($finder, 'getHints')) {
                return;
            }
            $hints = $finder->getHints();
            if (isset($hints['errors'])) {
                return;
            }

            $class = '\\Illuminate\\Foundation\\Exceptions\\RegisterErrorViewPaths';
            if (class_exists($class)) {
                // 该类的逻辑写在 __invoke() 中（与 Handler::registerErrorViewPaths 等价）：
                // `(new RegisterErrorViewPaths)()` —— 仅 new 不会执行，必须函数式调用。
                (new $class)();
            }
        } catch (\Throwable) {
            // 注册失败不影响主流程（后续候选 trace::error 仍可用）
        }
    }

    /**
     * 确保 trace 视图命名空间已注册到 Laravel 视图工厂（单一实现）
     *
     * 正常路径由 TraceServiceProvider::loadViewsFrom() 完成；仅当服务提供者尚未 boot
     * （引导阶段异常 / 致命错误）时才需要兜底补注册。重复实现曾在
     * EmergencyRenderer / FallbackExceptionHandler 中分散出现，统一收口到此处。
     *
     * @return bool 视图工厂可用时返回 true
     */
    public static function ensureTraceViewNamespace(): bool
    {
        try {
            if (! function_exists('app')) {
                return false;
            }
            $app = app();
            if (! is_object($app) || ! method_exists($app, 'bound') || ! $app->bound('view')) {
                return false;
            }

            $view = $app->make('view');
            if (! is_object($view) || ! method_exists($view, 'addNamespace')) {
                return false;
            }

            $hints = [];
            try {
                if (method_exists($view, 'getFinder') && is_object($view->getFinder())) {
                    $hints = $view->getFinder()->getHints();
                }
            } catch (\Throwable) {
                // 无法读取 hints，直接尝试补注册（重复 addNamespace 是无害的）
            }
            if (isset($hints['trace'])) {
                return true;
            }

            $viewPath = dirname(__DIR__, 2) . '/Resources/views';
            if (is_dir($viewPath)) {
                $view->addNamespace('trace', $viewPath);
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 生成请求 ID（单一实现）
     *
     * 优先复用请求头 `X-Request-ID`（仅允许安全字符，避免注入），
     * 否则生成 12 位随机十六进制串。各 Trait / 处理器统一委托本方法。
     */
    public static function requestId(): string
    {
        try {
            if (function_exists('request') && request()) {
                $header = (string) request()->header('X-Request-ID', '');
                if ($header !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $header)) {
                    return $header;
                }
            }
        } catch (\Throwable) {
            // 忽略请求获取错误
        }

        try {
            return substr(bin2hex(random_bytes(6)), 0, 12);
        } catch (\Throwable) {
            return substr(md5(uniqid('', true)), 0, 12);
        }
    }

    /**
     * 是否为生产环境
     *
     * 应用不可用 / 配置读取失败时按生产环境处理，避免泄露内部细节。
     */
    public static function isProduction(): bool
    {
        try {
            if (function_exists('app')) {
                $app = app();
                if (is_object($app) && method_exists($app, 'environment')) {
                    $environment = $app->environment();
                    if (is_string($environment) && $environment !== '') {
                        return strtolower($environment) === 'production';
                    }
                    return (bool) $app->environment('production');
                }
            }
        } catch (\Throwable) {
        }

        $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
        if (is_string($env) && $env !== '') {
            return strtolower($env) === 'production';
        }

        return true;
    }
}
