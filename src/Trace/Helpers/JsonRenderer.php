<?php

namespace zxf\Trace\Helpers;

/**
 * JSON 渲染辅助类
 *
 * 将 JSON 数据渲染为带语法高亮的 HTML 片段。
 * 原本在 json-display.blade.php 中定义为全局函数，
 * 现已提取为静态方法避免全局命名空间污染。
 */
class JsonRenderer
{
    /**
     * 安全 JSON 编码（统一入口）
     *
     * 始终附加 UNESCAPED_UNICODE | INVALID_UTF8_SUBSTITUTE | PARTIAL_OUTPUT_ON_ERROR 标志，
     * 编码失败（理论上不会）回退为 `'[]'`，保证返回值永远是合法 JSON 字符串。
     */
    public static function encode(mixed $value, int $flags = 0): string
    {
        $encoded = json_encode(
            $value,
            $flags | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );

        return $encoded === false ? '[]' : $encoded;
    }

    /**
     * 渲染 JSON 节点
     *
     * @param mixed $data JSON 数据
     * @param int $level 缩进级别
     * @return string HTML
     */
    public static function renderNode($data, int $level = 0): string
    {
        if (is_array($data)) {
            if (empty($data)) {
                return '<span class="trace-json-bracket">[]</span>';
            }

            $isAssoc = array_keys($data) !== range(0, count($data) - 1);

            if (!$isAssoc && count($data) <= 3) {
                $items = array_map([self::class, 'renderValue'], $data);
                return '<span class="trace-json-bracket">[</span>'
                    . implode('<span class="trace-json-comma">, </span>', $items)
                    . '<span class="trace-json-bracket">]</span>';
            }

            $html = '<span class="trace-json-bracket">' . ($isAssoc ? '{' : '[') . '</span>';
            $html .= '<div class="trace-json-children">';

            foreach ($data as $key => $value) {
                $html .= '<div class="trace-json-item">';
                if ($isAssoc) {
                    $html .= '<span class="trace-json-key">"'
                        . htmlspecialchars((string) $key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                        . '"</span><span class="trace-json-colon">: </span>';
                }
                $html .= self::renderNode($value, $level + 1);
                $html .= '</div>';
            }

            $html .= '</div>';
            $html .= '<span class="trace-json-bracket">' . ($isAssoc ? '}' : ']') . '</span>';

            return $html;
        }

        return self::renderValue($data);
    }

    /**
     * 渲染 JSON 值
     *
     * @param mixed $value
     * @return string HTML
     */
    public static function renderValue($value): string
    {
        if (is_null($value)) {
            return '<span class="trace-json-null">null</span>';
        }
        if (is_bool($value)) {
            return '<span class="trace-json-boolean">' . ($value ? 'true' : 'false') . '</span>';
        }
        if (is_int($value) || is_float($value)) {
            return '<span class="trace-json-number">' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
        }
        if (is_string($value)) {
            // 带引号的字符串（防止数字字符串被误染为数字样式，同时做 HTML 转义防 XSS）
            return '<span class="trace-json-string">"'
                . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '"</span>';
        }

        return '<span>' . htmlspecialchars(is_object($value) ? get_class($value) : (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
    }
}
