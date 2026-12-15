<?php

namespace zxf\Trace\Helpers;

/**
 * 轻量纯文本模板渲染器
 *
 * 用于在"框架完全不可用"的兜底场景下渲染 Resources 目录中的独立模板文件，
 * 替代旧版在 PHP 中内嵌 heredoc HTML/CSS/JS 的做法。
 *
 * 特点：
 * 1. 零依赖：仅使用 PHP 原生函数，不依赖 Laravel 容器 / 视图工厂
 * 2. 简单占位符：{{ key }} 替换为 HTML 转义后的值（支持 ENT_QUOTES | ENT_SUBSTITUTE）
 * 3. 显式原始占位符：{{{ key }}} 替换为已由调用方转义好的 HTML 片段
 * 4. 模板路径固定在 src/Resources 下，防止目录遍历
 *
 * @package zxf\Trace\Helpers
 */
class TemplateRenderer
{
    /**
     * 模板根目录
     */
    private static ?string $basePath = null;

    /**
     * 渲染指定模板文件
     *
     * @param  string  $template  相对 src/Resources 的模板路径，如 `views/errors/fallback.html`
     * @param  array<string, mixed>  $vars  占位符变量；普通值会被 HTML 转义
     * @param  array<string, string>  $rawVars  原样插入的 HTML 片段（调用方保证已安全转义）
     * @return string
     */
    public static function render(string $template, array $vars = [], array $rawVars = []): string
    {
        $source = self::load($template);
        if ($source === null) {
            return '';
        }

        return self::renderSource($source, $vars, $rawVars);
    }

    /**
     * 对已取得模板源码的字符串做占位符替换（内部/高级用法）
     */
    public static function renderSource(string $source, array $vars = [], array $rawVars = []): string
    {
        $replacements = [];
        foreach ($vars as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $replacements['{{ ' . $key . ' }}'] = self::escape((string) $value);
            }
        }
        foreach ($rawVars as $key => $value) {
            $replacements['{{{ ' . $key . ' }}}'] = (string) $value;
        }

        $source = strtr($source, $replacements);
        // 剥离 Blade 风格注释 {{-- ... --}}，避免注释内容随纯文本模板输出到页面
        $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        $source = preg_replace('/\{\{\{\s*[A-Za-z0-9_.-]+\s*\}\}\}/', '', $source);
        $source = preg_replace('/\{\{\s*[A-Za-z0-9_.-]+\s*\}\}/', '', $source);

        return (string) $source;
    }

    /**
     * 读取模板原文（未做任何替换）
     *
     * @param  string  $template  相对 src/Resources 的模板路径
     * @return string|null 读取失败返回 null
     */
    public static function load(string $template): ?string
    {
        $path = self::resolve($template);
        if ($path === null) {
            return null;
        }

        $content = @file_get_contents($path);

        return $content === false ? null : $content;
    }

    /**
     * 解析模板为真实文件路径（带目录穿越校验）
     */
    public static function resolve(string $template): ?string
    {
        $template = ltrim(str_replace('\\', '/', $template), '/');
        if ($template === '' || str_contains($template, '..') || str_contains($template, "\0")) {
            return null;
        }

        $base = self::basePath();

        // 兼容：仅传文件名（如 trace.css / iframe-reporter.js）时，
        // 按扩展名到 Resources/{css,js}/ 下查找（静态资源不在 views 下）。
        if (basename($template) === $template) {
            $extension = pathinfo($template, PATHINFO_EXTENSION);
            if ($extension !== '' && preg_match('/^[a-z0-9]+$/i', $extension)) {
                $candidate = $base . '/' . strtolower($extension) . '/' . $template;
                if (is_file($candidate) && is_readable($candidate)) {
                    $realCandidate = realpath($candidate);
                    $realBase = realpath($base);
                    if ($realCandidate !== false && $realBase !== false
                        && str_starts_with($realCandidate, rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
                    ) {
                        return $realCandidate;
                    }
                }
            }
        }

        $fullPath = $base . '/' . $template;
        if (! is_file($fullPath) || ! is_readable($fullPath)) {
            return null;
        }

        $realBase = realpath($base);
        $realFile = realpath($fullPath);
        if ($realBase === false || $realFile === false) {
            return null;
        }
        if (! str_starts_with($realFile, rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $realFile;
    }

    /**
     * 读取模板文件是否可用
     */
    public static function exists(string $template): bool
    {
        return self::resolve($template) !== null;
    }

    /**
     * HTML 转义（统一入口，避免各模块重复实现）
     */
    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 设置模板根目录（默认 src/Resources；测试时可覆盖）
     */
    public static function setBasePath(string $path): void
    {
        self::$basePath = rtrim($path, '/\\');
    }

    /**
     * 获取模板根目录
     */
    public static function basePath(): string
    {
        if (self::$basePath === null) {
            self::$basePath = dirname(__DIR__, 2) . '/Resources';
        }

        return self::$basePath;
    }

    /**
     * 重置为默认根目录
     */
    public static function resetBasePath(): void
    {
        self::$basePath = null;
    }
}
