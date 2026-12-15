<?php

namespace zxf\Trace;

use zxf\Trace\Helpers\EnvHelper;

/**
 * BootErrorHandler — 引导阶段错误拦截补充类
 *
 * 核心拦截逻辑在 bootstrap.php 的内联处理器中完成（零外部依赖）。
 * 本类仅作为补充：当 Laravel 视图系统可用时，使用 Blade 视图渲染更漂亮的错误页。
 */
class BootErrorHandler
{
    /**
     * 是否已完成初始化（已注册 shutdown 兜底）
     */
    private static bool $initialized = false;

    /**
     * 是否已实际渲染过错误页（防止与 bootstrap / FallbackExceptionHandler 重复输出）
     */
    private static bool $rendered = false;

    /**
     * 从 bootstrap.php 接收拦截状态
     */
    public static function initFromBootstrap(string $executionId, ?array &$lastError, bool &$criticalDetected, bool &$isChild): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        // 注册兜底 shutdown（在 bootstrap 的 shutdown 之后执行）
        register_shutdown_function(function () use ($executionId, &$lastError, &$criticalDetected, &$isChild) {
            if (headers_sent() || self::$rendered) {
                return;
            }
            $error = error_get_last();
            if ($error !== null && _trace_is_fatal($error['type'])) {
                self::renderedOrFallback(
                    match ($error['type']) { E_ERROR => 507, default => 500 },
                    _trace_err_name($error['type']),
                    $error['message'] ?? '',
                    $error['file'] ?? '',
                    $error['line'] ?? 0,
                    $executionId
                );
            }
        });
    }

    /**
     * 当前是否已实际渲染过错误页（供其他组件避免重复输出）
     */
    public static function hasIntercepted(): bool
    {
        return self::$rendered;
    }

    /**
     * 尝试用 Blade 视图渲染错误页；无视图可用时回退到深蓝兜底模板
     */
    private static function renderedOrFallback(int $code, string $title, string $message, string $file, int $line, string $executionId): void
    {
        // 临时关闭 PHP 错误显示，防止 Blade 渲染期间的弃用警告污染输出
        $previousDisplay = ini_get('display_errors');
        $previousReporting = error_reporting();
        @ini_set('display_errors', '0');
        error_reporting(0);

        try {
            $html = self::renderBladeView($code, $title, $message, $file, $line, $executionId);
            if ($html === null) {
                $html = EmergencyRenderer::buildDeepBlueFallbackHtml(
                    $message,
                    $code,
                    $title,
                    EnvHelper::homeUrl(),
                    EnvHelper::isDebug()
                );
            }

            _trace_clean_buf();
            echo $html;
            self::$rendered = true;
        } catch (\Throwable) {
            // 极端情况下也无法输出时放弃，交由后续兜底处理器
        } finally {
            @ini_set('display_errors', $previousDisplay === false ? '0' : $previousDisplay);
            error_reporting($previousReporting);
        }
    }

    /**
     * 通过 Laravel 视图工厂渲染 trace::error / trace::debug
     *
     * 使用 Laravel 原生视图体系（服务提供者已通过 loadViewsFrom 注册 trace 命名空间），
     * 不再手工 addNamespace；视图不可用时返回 null 由调用方回退模板。
     */
    private static function renderBladeView(int $code, string $title, string $message, string $file, int $line, string $executionId): ?string
    {
        if (! function_exists('view') || ! function_exists('app')) {
            return null;
        }

        try {
            $app = @app();
            if (! is_object($app) || ! method_exists($app, 'bound') || ! $app->bound('view')) {
                return null;
            }

            $view = $app->make('view');
            if (! is_object($view) || ! method_exists($view, 'exists')) {
                return null;
            }

            $list = [
                ['label' => '错误类型', 'type' => 'string', 'value' => $title],
                ['label' => '错误信息', 'type' => 'string', 'value' => $message],
            ];
            if (! empty($file)) {
                $list[] = ['label' => '错误文件', 'type' => 'debug_file', 'value' => "{$file}:{$line}", 'file' => $file, 'line' => $line];
            }
            $list[] = ['label' => '状态码', 'type' => 'string', 'value' => $code];
            $list[] = ['label' => 'PHP版本', 'type' => 'string', 'value' => PHP_VERSION];

            $data = [
                'code' => $code,
                'title' => $title,
                'message' => $message,
                'requestId' => $executionId,
                'timestamp' => date('Y-m-d H:i:s'),
                'isDebug' => _trace_debug(),
                'list' => $list,
            ];

            // 错误页视图白名单（单一入口 EnvHelper::resolveErrorView）：
            // 仅本包 trace::error / trace::errors.* 与 Laravel 自带错误视图（errors::{code} / errors::{N}xx），
            // 不渲染任意第三方 / Symfony ErrorHandler 错误页。
            if (class_exists(\zxf\Trace\Helpers\EnvHelper::class)) {
                $resolvedView = \zxf\Trace\Helpers\EnvHelper::resolveErrorView($code);
                if ($resolvedView !== null) {
                    return (string) $view->make($resolvedView, $data)->render();
                }
            } elseif ($view->exists('trace::error')) {
                // 类不可用（极端引导阶段）时的最小回退：仅本包视图
                return (string) $view->make('trace::error', $data)->render();
            }
        } catch (\Throwable) {
            // 视图渲染失败时由调用方回退模板
        }

        return null;
    }
}
