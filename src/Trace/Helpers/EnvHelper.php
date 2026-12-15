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
