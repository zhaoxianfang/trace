<?php

namespace zxf\Trace\Traits;

/**
 * 异常处理状态码 Trait
 */
trait ExceptionCodeTrait
{
    /**
     * 状态码映射（兼容旧版本公开属性）
     *
     * @deprecated 请使用 ErrorCatalog::title()；此处仅保留属性兼容旧代码访问
     */
    public static array $codeMap = [];

    /**
     * 获取状态码对应的中文说明
     *
     * @param int $code HTTP 状态码
     * @return string
     */
    public function getCodeMeg(int $code): string
    {
        return \zxf\Trace\ErrorCatalog::title($code);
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
        return \zxf\Trace\ErrorCatalog::normalizeHttpStatus($code);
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

            // 统一视图数据（所有视图共用，避免 3 处重复构造）
            $viewData = [
                'code' => $code,
                'message' => $message,
                'title' => $this->getCodeMeg($code),
                'isDebug' => \zxf\Trace\Helpers\EnvHelper::isDebug(),
                'requestId' => $this->generateRequestId(),
                'timestamp' => $this->formatCurrentTime(),
            ];

            // 视图查找优先级：
            // 1. 用户自定义错误视图（trace.fallback_handler.custom_error_view）
            // 2. 应用标准错误视图 resources/views/errors/{code}.blade.php 与 {N}xx.blade.php
            // 3. Trace 包统一错误视图 trace::error
            // 4. 内置模板兜底（renderInlineFallbackResponse → 深蓝科技风模板）
            $customView = \zxf\Trace\Helpers\EnvHelper::config('fallback_handler.custom_error_view');
            $generalCode = substr((string) $code, 0, 1) . 'xx';
            $candidates = [];
            if (is_string($customView) && $customView !== '') {
                $candidates[] = $customView;
            }
            $candidates[] = "errors/{$code}";
            $candidates[] = "errors/{$generalCode}";
            $candidates[] = 'trace::error';

            foreach ($candidates as $viewName) {
                if ($view->exists($viewName)) {
                    return response()->view($viewName, $viewData, $code);
                }
            }

            // 4. 使用内置的错误页面模板（最终兜底）
            return $this->renderInlineFallbackResponse($message, $code);
        } catch (\Throwable $e) {
            // 任何视图渲染错误都降级到内置模板
            return $this->renderInlineFallbackResponse($message, $code);
        }
    }

    /**
     * 内联兜底响应（不依赖视图系统；响应工厂不可用时用 Symfony Response 兜底）
     *
     * 视觉风格与 yoc/resources/views/errors/error.html 保持一致：
     * 深蓝科技底色、流动光斑、缓慢旋转网格、四角描边卡片、柔光脉冲标题。
     */
    private function renderInlineFallbackResponse(string $message, int $code): \Symfony\Component\HttpFoundation\Response
    {
        $title = $this->getCodeMeg($code);
        $html = $this->buildDeepBlueFallbackHtml(
            $message,
            $code,
            $title,
            $this->resolveHomeUrl(),
            \zxf\Trace\Helpers\EnvHelper::isDebug()
        );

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
     * 构建深蓝科技风兜底错误页（与 error.html 同风格，零外部依赖）
     *
     * 唯一模板实现位于 EmergencyRenderer::buildDeepBlueFallbackHtml()，
     * 此处仅做转发，确保所有兜底路径（内联响应、紧急渲染、bootstrap、Fallback）视觉完全一致。
     */
    public function buildDeepBlueFallbackHtml(
        string $message,
        int $code = 500,
        string $title = '',
        string $homeUrl = '/',
        bool $isDebug = false
    ): string {
        if (class_exists(\zxf\Trace\EmergencyRenderer::class)) {
            return \zxf\Trace\EmergencyRenderer::buildDeepBlueFallbackHtml($message, $code, $title, $homeUrl, $isDebug);
        }

        // 类不可用时的极简内联等价输出（理论上不会到达）
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTitle = htmlspecialchars($title !== '' ? $title : '系统错误', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>' . $safeTitle . ' - ' . $code
            . '</title></head><body style="background:#0b1a2b;color:#e0f0ff;text-align:center;padding:60px;font-family:system-ui,sans-serif">'
            . '<h1>' . $code . '</h1><p>' . $safeTitle . '</p><p>' . $safeMessage . '</p></body></html>';
    }

    /**
     * 解析安全的首页链接（仅允许站内路径或 http(s) URL，避免配置注入外部跳转）
     *
     * 优先级：trace.home_url 配置 → Laravel url('/') → '/' 兜底。
     * 旧实现先读配置随后无条件被 url('/') 覆盖，导致 trace.home_url 永远不生效，此处修正。
     */
    protected function resolveHomeUrl(): string
    {
        return \zxf\Trace\Helpers\EnvHelper::homeUrl();
    }

    /**
     * 生成请求 ID（委托 EnvHelper::requestId 单一实现）
     */
    private function generateRequestId(): string
    {
        return \zxf\Trace\Helpers\EnvHelper::requestId();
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
        $isDebug = \zxf\Trace\Helpers\EnvHelper::isDebug();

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
