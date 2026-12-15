<?php

namespace zxf\Trace\Helpers;

/**
 * 错误页面渲染器（模板驱动，零外部依赖）
 *
 * 统一渲染 src/Resources/views/errors/ 下的兜底错误页面，
 * 所有 HTML 位于独立模板文件中，不在 PHP 内嵌任何 HTML/CSS/JS。
 *
 * 模板目录：
 * - errors/fallback.html         完整深蓝科技风错误页（默认/紧急/最终兜底）
 * - errors/fallback-minimal.html 低内存极简版（无动画/模糊）
 * - errors/loop-guard.html       死循环防护极简版（无动画）
 *
 * @package zxf\Trace\Helpers
 */
class ErrorPageRenderer
{
    private const TEMPLATE_FALLBACK = 'views/errors/fallback.html';
    private const TEMPLATE_MINIMAL = 'views/errors/fallback-minimal.html';
    private const TEMPLATE_LOOP_GUARD = 'views/errors/loop-guard.html';

    /**
     * 渲染完整兜底错误页（深蓝科技风）
     *
     * @param  array<string, mixed>  $vars  safeTitle/safeMessage/safeHomeUrl/code/isDebugFlag 等
     * @param  array<string, string>  $rawVars  suggestion/detail/contact/traceId/timestamp 等已转义片段
     * @return string|null 模板不可读时返回 null（调用方需回退内联兜底）；渲染成功返回 HTML 字符串
     */
    public static function fallback(array $vars = [], array $rawVars = []): ?string
    {
        $source = TemplateRenderer::load(self::TEMPLATE_FALLBACK);

        return $source === null ? null : TemplateRenderer::renderSource($source, $vars, $rawVars);
    }

    /**
     * 渲染低内存极简错误页（深蓝风格，无动画/模糊）
     *
     * @return string|null 模板不可读时返回 null
     */
    public static function minimal(array $vars = []): ?string
    {
        $source = TemplateRenderer::load(self::TEMPLATE_MINIMAL);

        return $source === null ? null : TemplateRenderer::renderSource($source, $vars);
    }

    /**
     * 渲染死循环防护极简错误页（深蓝风格，无动画）
     *
     * @return string|null 模板不可读时返回 null
     */
    public static function loopGuard(array $vars = []): ?string
    {
        $source = TemplateRenderer::load(self::TEMPLATE_LOOP_GUARD);

        return $source === null ? null : TemplateRenderer::renderSource($source, $vars);
    }

    /**
     * 模板文件是否全部可用
     */
    public static function templatesAvailable(): bool
    {
        return TemplateRenderer::exists(self::TEMPLATE_FALLBACK)
            && TemplateRenderer::exists(self::TEMPLATE_MINIMAL)
            && TemplateRenderer::exists(self::TEMPLATE_LOOP_GUARD);
    }
}
