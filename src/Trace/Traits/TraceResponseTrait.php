<?php

namespace zxf\Trace\Traits;

use Exception;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Trace响应渲染Trait
 *
 * 提供Trace调试数据的HTML渲染功能，包括：
 * - 渲染调试面板到响应页面
 * - 处理SQL分组展示
 * - 注入CSS和JS资源
 * - 支持AJAX和JSON响应
 *
 * @package zxf\Trace\Traits
 */
trait TraceResponseTrait
{
    // 编辑器配置缓存
    protected static ?string $editorConfig = null;

    /**
     * 获取编辑器配置（带缓存）
     *
     * @return string 编辑器协议名称
     */
    protected function getEditorConfig(): string
    {
        if (self::$editorConfig === null) {
            $editor = (string) (config('trace.editor') ?? 'phpstorm');
            $editor = trim($editor);
            self::$editorConfig = preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*$/', $editor) ? $editor : 'phpstorm';
        }
        return self::$editorConfig;
    }

    /**
     * 生成编辑器链接
     *
     * @param string $file 文件路径
     * @param int $line 行号
     * @param string|null $displayText 显示文本（可选）
     * @return string HTML链接
     */
    protected function generateEditorLink(string $file, int $line, ?string $displayText = null): string
    {
        $editor = $this->getEditorConfig();
        $basePath = function_exists('base_path') ? (string) (base_path() ?: '') : '';
        $relative = $basePath !== '' ? str_replace($basePath, '', $file) : $file;
        $fileName = $this->escapeHtml($displayText ?? $relative);
        $safeEditor = $this->escapeHtml($editor);
        $safeUrl = $this->escapeHtml($editor . '://open?file=' . rawurlencode($file) . '&line=' . $line);

        return '<a href="'.$safeUrl.'" class="phpdebugbar-link">'.$fileName.'#'.$line.'</a>';
    }

    /**
     * 返回在页面只渲染调试页面
     *
     * 优先使用 Blade 视图，失败时回退到动态渲染
     *
     * @param array $trace 跟踪数据
     * @return string HTML内容
     */
    public function randerPage($trace): string
    {
        // 尝试使用 Blade 视图
        if ($this->canUseBladeViews()) {
            try {
                return $this->renderBladePanel($trace);
            } catch (\Throwable $e) {
                $this->logTraceError('Blade panel render failed', $e);
            }
        }

        // 回退方案：动态渲染
        return $this->renderDynamicPanel($trace);
    }

    /**
     * 检查是否可以使用 Blade 视图
     *
     * @return bool
     */
    protected function canUseBladeViews(): bool
    {
        try {
            if (! function_exists('view') || ! function_exists('app')) {
                return false;
            }

            $app = app();
            if (! $app->bound('view')) {
                return false;
            }

            // 检查 trace 命名空间是否可用（实际视图文件为 trace::panel）
            $view = $app->make('view');
            return $view->exists('trace::panel');
        } catch (\Throwable $e) {
            $this->logTraceError('Blade views check failed', $e);
            return false;
        }
    }

    /**
     * 使用 Blade 视图渲染调试面板
     *
     * 将 $trace 原始数据转换为 blade 面板所需的结构化数据：
     * - tabs: [tab_key => tab_label] 标签列表
     * - contents: [tab_key => pre-rendered HTML] 预渲染的标签内容
     * - badges: [tab_key => count] 标签上的数字角标
     * - performance: ['time' => ..., 'memory' => ...] 性能数据
     *
     * @param array $trace 跟踪数据（keyed by tab name）
     * @return string HTML内容
     */
    protected function renderBladePanel(array $trace): string
    {
        $editor = $this->getEditorConfig();

        $tabs = [];
        $contents = [];
        $badges = [];
        $performance = $this->extractPerformanceFromTrace($trace);

        $tabIndex = 0;
        foreach ($trace as $tabLabel => $items) {
            $tabKey = 'tab' . ($tabIndex + 1);
            $tabs[$tabKey] = $tabLabel;

            // 检查是否为纯空状态提示（只有一个 is_empty_tips 条目）
            $isEmptyTips = is_array($items) && count($items) === 1
                && isset($items[array_key_first($items)]['is_empty_tips'])
                && $items[array_key_first($items)]['is_empty_tips'];

            if ($isEmptyTips) {
                // 空状态：直接渲染居中提示，不包裹 <ul>
                $tipsItem = $items[array_key_first($items)];
                $contents[$tabKey] = $this->renderDynamicPanelItem(0, $tipsItem, $editor);
            } else {
                // 渲染该标签下的所有数据项为 HTML
                $contentHtml = '<ul class="trace-list">';
                $itemCount = 0;
                foreach ($items as $key => $item) {
                    // 跳过可能的 is_empty_tips 残余
                    if (is_array($item) && isset($item['is_empty_tips']) && $item['is_empty_tips']) {
                        continue;
                    }
                    $itemHtml = $this->renderDynamicPanelItem($key, $item, $editor);
                    $contentHtml .= '<li class="trace-list-item">' . $itemHtml . '</li>';
                    $itemCount++;
                }
                $contentHtml .= '</ul>';
                $contents[$tabKey] = $contentHtml;

                // 统计数量作为角标
                if ($itemCount > 0) {
                    $badges[$tabKey] = $itemCount;
                }
            }

            $tabIndex++;
        }

        // 使用新的 panel 视图（仅限内部使用）
        $view = view('trace::panel', [
            'trace' => $trace,
            'tabs' => $tabs,
            'badges' => $badges,
            'contents' => $contents,
            'performance' => $performance,
        ]);

        return $view->render();
    }

    /**
     * 从 Trace 数据中提取性能指标
     *
     * 扫描 Base 标签页中的数据，提取运行时间和内存消耗，
     * 用于面板工具栏的实时显示
     *
     * @param array $trace
     * @return array ['time' => string, 'memory' => string]
     */
    protected function extractPerformanceFromTrace(array $trace): array
    {
        $performance = ['time' => '0ms', 'memory' => '0MB'];

        foreach ($trace as $tabLabel => $items) {
            // 查找 Base 标签页（匹配 "Base" 或 "Base (X)" 格式）
            if (!is_array($items) || !str_contains($tabLabel, 'Base')) {
                continue;
            }

            foreach ($items as $key => $value) {
                $label = is_string($key) ? $key : (is_array($value) ? ($value['label'] ?? '') : '');

                if ($label === '运行时间') {
                    // 运行时间值可能为字符串（如 "0.123秒"）或结构化数组
                    if (is_string($value)) {
                        $performance['time'] = $value;
                    } elseif (is_array($value) && isset($value['value']) && is_string($value['value'])) {
                        $performance['time'] = $value['value'];
                    }
                }

                if ($label === '内存消耗') {
                    if (is_string($value)) {
                        $performance['memory'] = $value;
                    } elseif (is_array($value) && isset($value['value']) && is_string($value['value'])) {
                        $performance['memory'] = $value['value'];
                    }
                }
            }
            break; // 找到 Base 后退出
        }

        return $performance;
    }

    /**
     * 动态渲染调试面板（Blade 不可用时的回退方案）
     *
     * @param array $trace 跟踪数据
     * @return string HTML内容
     */
    protected function renderDynamicPanel(array $trace): string
    {
        $editor = $this->getEditorConfig();

        // 构建 Tab 头部
        $tabHeaders = '';
        $tabNames = array_keys($trace);
        foreach ($tabNames as $key => $name) {
            $tabKey = $key + 1;
            $activeClass = $key < 1 ? 'active' : '';
            $isSelected = $key < 1 ? 'true' : 'false';
            $safeName = $this->escapeHtml($name);
            $tabHeaders .= "<div class='tabs-item {$activeClass}' data-tab='tab{$tabKey}' tabindex='0' role='tab' aria-selected='{$isSelected}'>{$safeName}</div>";
        }

        // 构建 Tab 内容
        $tabContents = '';
        $tabIndex = 0;
        foreach ($trace as $key => $tabs) {
            $tabKey = ++$tabIndex;
            $active = $tabIndex < 2 ? 'active' : '';
            $contentItems = '';

            // 检查是否为纯空状态提示
            $isEmptyTips = is_array($tabs) && count($tabs) === 1
                && isset($tabs[array_key_first($tabs)]['is_empty_tips'])
                && $tabs[array_key_first($tabs)]['is_empty_tips'];

            if ($isEmptyTips) {
                $tipsItem = $tabs[array_key_first($tabs)];
                $contentItems = $this->renderDynamicPanelItem(0, $tipsItem, $editor);
            } else {
                foreach ($tabs as $k => $item) {
                    if (is_array($item) && isset($item['is_empty_tips']) && $item['is_empty_tips']) {
                        continue;
                    }
                    $itemHtml = $this->renderDynamicPanelItem($k, $item, $editor);
                    $contentItems .= "<li>{$itemHtml}</li>";
                }
                $contentItems = "<ul>{$contentItems}</ul>";
            }

            $tabContents .= "<div id=\"tab{$tabKey}\" class=\"tabs-content {$active}\" role=\"tabpanel\" aria-labelledby=\"tab{$tabKey}\">{$contentItems}</div>";
        }

        // Logo base64 图片
        $logoBase64 = 'iVBORw0KGgoAAAANSUhEUgAAABQAAAAUCAYAAACNiR0NAAAAAXNSR0IArs4c6QAAAcBJREFUOE/F1MtKAlEYB/DvaI1OlJIuhBYKFbSzi9lKcIJadnkIoQeoTYvw0mu0laBlPYAOQUG2cFGEQdioQXbTUcsy9cQZm+HkXBRcdEAGjt/8zn/OzHcQ9DEwH4qQMhQ8kK5GAxn9iRMhDsw4DBi4Th2K9kI1QTXUvaw+rAI7j4fDvR5NL7ECSqlMOKEJ2WcAxIz2GgiSgBEvb4UE5g8DHGsdizgdE8Huu7B3B4CAZOROAAnHf0rE50pauCnA7N75vLTLMohwJ52VtfEExp51APeadqpfOHuV40vFshTCF0tJlgokkzb/dnF0atOlt49NsdDIHu3mag+303KNIch6t8BsnwTLECNaXIt2+aZW6b7+ep2sm0fGHU9ncfh8EZQ1+wLlaqb9VawIwjCB5LmBwGb1sY4/zCy9Bf8LMp5VYNwrSqCBExKJvBQCkysNiplTIL/uYfhS6GICmpxLb9W7rEMLkr49DMmF/dSy8h3KQD4eiCCk7uNGrZ0uFZpzOr0X9cUulGNNdTiQNoQ2cDSsBdKp6IV0z0M6LQ0SqGXCUX/0MqmV2PCAlfo8Hoh8v7c2yvlm2QiS8Z6gXj/rzf8AmFQQJJO/2LAAAAAASUVORK5CYII=';

        return <<<HTML
<div id="trace-tools-box">
    <div class="trace-logo">
        <img src="data:image/png;base64,{$logoBase64}" alt="Logo" style="height: 18px;" class="logo">
        <span class="title">Trace</span>
    </div>
    <div class="tabs-container">
        <div class="tabs-header">
            <img src="data:image/png;base64,{$logoBase64}" alt="Logo" class="tabs-logo-small">
            <div class="tabs-menu">{$tabHeaders}</div>
            <div class="tabs-close" title="关闭调试面板 (ESC)">×</div>
        </div>
        {$tabContents}
    </div>
</div>
HTML;
    }

    /**
     * 渲染动态面板单项
     *
     * @param string|int $key 键名
     * @param mixed $item 数据项
     * @param string $editor 编辑器
     * @return string HTML内容
     */
    protected function renderDynamicPanelItem($key, $item, string $editor): string
    {
        // SQL 分组处理
        if (is_array($item) && isset($item['type']) && $item['type'] == 'sql_group') {
            return $this->renderDynamicSqlGroup($item);
        }

        // 模型数据项处理（结构化展示模型操作详情）
        if (is_array($item) && isset($item['type']) && $item['type'] == 'model_item') {
            return $this->renderDynamicModelItem($item);
        }

        // 视图数据项处理（可展开查看视图传递的所有参数）
        if (is_array($item) && isset($item['type']) && $item['type'] == 'view_item') {
            return $this->renderDynamicViewItem($item);
        }

        // 文件链接类型（显示 key 标签 + IDE 链接）
        if (is_array($item) && isset($item['type']) && $item['type'] == 'file_link') {
            // 优先使用 item 中的 label，其次使用 key（做友好化处理）
            $label = '';
            if (isset($item['label_override'])) {
                $label = $this->escapeHtml($item['label_override']);
            } elseif (is_string($key)) {
                // key 友好化映射
                $labelMap = [
                    'file' => 'Controller File',
                    'route_file' => 'Route File',
                    'route_definition' => 'Route Definition',
                ];
                $label = $this->escapeHtml($labelMap[$key] ?? $key);
            }
            $displayText = $item['display'] ?? '';
            $filePath = $item['file_path'] ?? '';
            $line = (int)($item['line'] ?? 1);
            $labelClass = isset($item['label_class']) ? ' ' . $item['label_class'] : '';
            $html = '';
            if ($label) {
                $html .= "<span class='json-label{$labelClass}'>{$label}</span>";
            }
            $html .= "<span class='json-string-content' style='font-size:13px;'>";
            $html .= $this->generateEditorLink($filePath, $line, $displayText);
            $html .= "</span>";
            return $html;
        }

        // 空状态提示（如 Messages 标签无内容时）
        // 注意：返回值不包含 <li>，由外层统一包裹
        if (is_array($item) && isset($item['is_empty_tips']) && $item['is_empty_tips']) {
            $message = $this->escapeHtml($item['message'] ?? '');
            $tips = $this->escapeHtml($item['tips'] ?? '');
            $tipsHtml = $tips ? "<div style='color: #718096; font-size: 12px; margin-top: 6px;'>{$tips}</div>" : '';
            return "<div style='text-align: center; padding: 40px 20px;'><div style='color: #a0aec0; font-size: 14px; margin-bottom: 4px;'>{$message}</div>{$tipsHtml}</div>";
        }

        // 带有原始 HTML 的内容（如异常文件链接或代码块）
        // 注意：返回值不包含 <li>，由外层统一包裹
        if (is_array($item) && isset($item['raw_html']) && $item['raw_html']) {
            // 显示 key 标签
            $html = '';
            if (is_string($key) && $key !== '0') {
                $safeKey = $this->escapeHtml($key);
                $html .= "<span class='json-label'>{$safeKey}</span>";
            }
            $content = $item['content'];
            // 如果包含错误行代码高亮，添加样式
            if (is_string($content) && str_contains($content, 'error-line-code')) {
                $html .= "<pre style='background:#1e1e2e;color:#cdd6f4;padding:15px;border-radius:6px;overflow-x:auto;font-family:Consolas,Monaco,Courier New,monospace;font-size:13px;line-height:1.6;margin:5px 0;'>{$content}</pre>";
                return $html;
            }
            $html .= $content;
            return $html;
        }

        // Trace 数据类型
        if (is_array($item) && !empty($item['type']) && $item['type'] == 'trace') {
            return $this->renderDynamicTraceItem($item, $editor);
        }

        $html = '';

        // 左侧 label
        if (is_array($item) && !empty($item['label'])) {
            $label = $this->escapeHtml($item['label']);
            $html .= "<span class='json-label'>{$label}</span>";
        } elseif (is_string($key)) {
            $safeKey = $this->escapeHtml($key);
            $html .= "<span class='json-label'>{$safeKey}</span>";
        }

        // 中间内容
        if (!is_array($item)) {
            $class = is_numeric($key) ? 'json-label' : 'json-string-content';
            if (is_scalar($item) || is_null($item)) {
                $value = $this->escapeHtml(format_param($item));
                $html .= "<div class='{$class}'>{$value}</div>";
            } else {
                $typeName = ucfirst(gettype($item));
                $className = is_object($item) ? get_class($item) : $typeName;
                $safeClassName = $this->escapeHtml($typeName . ':' . $className);
                $html .= "<div class='{$class}'>{$safeClassName}</div>";
            }
        } else {
            $diffKeys = array_diff(array_keys($item), ['label', 'right', 'has_html', 'message', 'tips', 'raw_html', 'content', 'is_empty_tips']);
            if (!empty($diffKeys)) {
                $jsonString = $this->escapeHtml(json_encode($item, JSON_UNESCAPED_UNICODE));
                $html .= "<div class=\"json-arrow-pre-wrapper\"><span class=\"json-arrow\" onclick=\"toggleJson(this)\" role=\"button\" tabindex=\"0\" aria-expanded=\"false\">▶</span><pre class=\"json\">{$jsonString}</pre></div>";
            } elseif (empty($item)) {
                $html .= "<span class='json-string-content'>[]</span>";
            }
        }

        // 右侧 right
        if (is_array($item) && !empty($item['right'])) {
            $right = $this->escapeHtml((string)$item['right']);
            $html .= "<span class='json-right'>{$right}</span>";
        }

        // 统一包入弹性行容器：保证 label + right（无 json-string-content 中间列的通用项，
        // 如未分组的 SQL 条目）在任意渲染模式下右侧徽标都能贴右（margin-left:auto 依赖弹性父容器）。
        return '<div class="trace-item-row">' . $html . '</div>';
    }

    /**
     * 渲染动态视图数据项
     *
     * 每个视图项显示视图名称、可点击的 IDE 文件链接和参数数量，
     * 点击展开后可查看传递到该视图的所有参数/变量明细
     *
     * @param array $item 视图数据项
     * @param string $editor 编辑器协议
     * @return string HTML
     */
    protected function renderDynamicViewItem(array $item): string
    {
        $label = $this->escapeHtml($item['label'] ?? '');
        $viewPath = $item['view_path'] ?? '';
        $viewPathRel = $this->escapeHtml($item['view_path_rel'] ?? '');
        $viewParams = $item['view_params'] ?? [];
        $paramCount = (int) ($item['param_count'] ?? 0);

        // 视图名称标签
        $html = "<span class='json-label'>{$label}</span>";

        // 内容区域：文件路径 IDE 链接 + 参数展开箭头（同一行）
        $contentHtml = '';

        if (!empty($viewPath)) {
            $contentHtml .= $this->generateEditorLink($viewPath, 1, $viewPathRel ?: basename($viewPath));
        }

        // 参数展开箭头内嵌在内容区域内，与文件路径保持同一行
        if ($paramCount > 0 && !empty($viewParams)) {
            $jsonString = $this->escapeHtml($this->safeJsonEncode($viewParams, JSON_PRETTY_PRINT));
            $contentHtml .= '<span class="json-arrow-pre-wrapper json-arrow-pre-wrapper-inline">';
            $contentHtml .= '<span class="json-arrow" onclick="toggleJson(this)" role="button" tabindex="0" aria-expanded="false" title="展开查看视图参数">▶</span>';
            $contentHtml .= '<pre class="json">' . $jsonString . '</pre>';
            $contentHtml .= '</span>';
        } elseif ($paramCount > 0) {
            $contentHtml .= '<span class="json-arrow-pre-wrapper json-arrow-pre-wrapper-inline">';
            $contentHtml .= '<span class="json-arrow" onclick="toggleJson(this)" role="button" tabindex="0" aria-expanded="false" title="展开查看视图参数">▶</span>';
            $contentHtml .= '<pre class="json">[]</pre>';
            $contentHtml .= '</span>';
        }

        $html .= "<span class='json-string-content' style='font-size:12px;display:flex;align-items:flex-start;gap:6px;flex-wrap:wrap;'>" . $contentHtml . "</span>";

        // 参数数量标签
        if ($paramCount > 0) {
            $html .= "<span class='json-right'>" . $paramCount . " vars</span>";
        }

        return $html;
    }

    /**
     * 渲染动态模型数据项
     *
     * 显示模型类名（可点击 IDE 链接）、模型 ID、操作次数和操作类型标记
     *
     * @param array $item 模型数据项
     * @param string $editor 编辑器协议
     * @return string HTML
     */
    protected function renderDynamicModelItem(array $item): string
    {
        $modelClass = $this->escapeHtml((string) ($item['model_class'] ?? ''));
        $modelId = $this->escapeHtml((string) ($item['model_id'] ?? ''));
        $eventCount = (int)($item['event_count'] ?? 0);
        $hasQueries = !empty($item['has_db_queries']);
        $hasWrites = !empty($item['has_db_writes']);
        $referenceOnly = !empty($item['reference_only']);
        $filePath = (string) ($item['file_path'] ?? '');
        $events = is_array($item['events'] ?? null) ? $item['events'] : [];

        // 左侧：模型类名标签
        $html = "<span class='json-label'>" . $modelClass . "</span>";

        // 中间：文件路径 IDE 链接 + 模型 ID
        $centerHtml = '';
        if (!empty($filePath)) {
            $relativePath = trim(str_replace(base_path() ?: '', '', $filePath), '/');
            $centerHtml .= $this->generateEditorLink($filePath, 1, $relativePath);
        }
        $centerHtml .= ' <span style="color:#8b949e;font-size:11px;">#' . $modelId . '</span>';
        $html .= "<span class='json-string-content' style='font-size:12px;'>" . $centerHtml . "</span>";

        // 右侧：操作标记
        $badges = [];
        if ($hasQueries && $hasWrites) {
            $badges[] = '<span class="model-badge model-badge-mixed">查询+写入</span>';
        } elseif ($hasQueries) {
            $badges[] = '<span class="model-badge model-badge-query">查询</span>';
        } elseif ($hasWrites) {
            $badges[] = '<span class="model-badge model-badge-write">写入</span>';
        } elseif ($referenceOnly) {
            $badges[] = '<span class="model-badge model-badge-ref">关联</span>';
        }

        // 事件列表简写
        $eventLabels = array_map(function($e) {
            return match($e) {
                'retrieved' => 'R',
                'creating' => 'C+',
                'created' => 'C',
                'updating' => 'U+',
                'updated' => 'U',
                'deleting' => 'D+',
                'deleted' => 'D',
                'saving' => 'S+',
                'saved' => 'S',
                default => substr($e, 0, 1),
            };
        }, array_unique($events));
        $eventStr = implode('', $eventLabels);

        $rightHtml = implode(' ', $badges);
        $rightHtml .= ' <span style="color:#8b949e;font-size:11px;">「' . $eventCount . '次」</span>';
        if ($eventStr) {
            $rightHtml .= ' <span style="color:#58a6ff;font-size:10px;">[' . $eventStr . ']</span>';
        }
        $html .= "<span class='json-right'>" . $rightHtml . "</span>";

        return $html;
    }

    /**
     * 渲染动态 SQL 分组
     *
     * @param array $group 分组数据
     * @return string HTML内容
     */
    protected function renderDynamicSqlGroup(array $group): string
    {
        $groupName = $this->escapeHtml($group['name'] ?? '');
        $groupClass = $this->escapeHtml($group['class'] ?? 'sql-group');
        $sqlCount = (int) ($group['count'] ?? 0);
        $collapsed = ($group['collapsed'] ?? false) ? 'collapsed' : '';

        $sqlItems = '';
        $sqls = is_array($group['sqls'] ?? null) ? $group['sqls'] : [];
        foreach ($sqls as $sqlItem) {
            $sql = $this->escapeHtml($sqlItem['label'] ?? '');
            $time = $this->escapeHtml($sqlItem['right'] ?? '-');
            $sqlItems .= "<li><span class=\"json-label\">{$sql}</span><span class=\"json-right\">{$time}</span></li>";
        }

        return <<<SQL
<div class="sql-group {$groupClass} {$collapsed}">
    <div class="sql-group-header">
        <div class="sql-group-title">
            <span>{$groupName}</span>
            <span class="sql-group-count">{$sqlCount}条</span>
        </div>
        <span class="sql-group-toggle">▼</span>
    </div>
    <ul class="sql-group-content">{$sqlItems}</ul>
</div>
SQL;
    }

    /**
     * 渲染动态 Trace 数据项
     *
     * @param array $data Trace数据
     * @param string $editor 编辑器
     * @return string HTML内容
     */
    protected function renderDynamicTraceItem(array $data, string $editor): string
    {
        $filePath = $data['file_path'] ?? '';
        $line = (int) ($data['line'] ?? 1);
        $local = $this->escapeHtml($data['local'] ?? '');
        $var = $data['var'] ?? null;

        $safeEditor = $this->escapeHtml($editor);
        $html = '<span class="json-label">' . $local . '</span>';
        $html .= '<span class="json-string-content" style="font-size:13px;">';
        $html .= '<a href="' . $safeEditor . '://open?file=' . urlencode($filePath) . '&amp;line=' . $line . '" class="phpdebugbar-link">' . $this->escapeHtml($data['base_path'] ?? $filePath) . '#' . $line . '</a>';
        $html .= '</span>';

        if (is_array($var) && !empty($var)) {
            $jsonString = $this->escapeHtml($this->safeJsonEncode($var));
            $html .= '<span class="json-arrow-pre-wrapper json-arrow-pre-wrapper-inline">';
            $html .= '<span class="json-arrow" onclick="toggleJson(this)">▶</span>';
            $html .= '<pre class="json">' . $jsonString . '</pre>';
            $html .= '</span>';
        } elseif (is_array($var)) {
            $html .= "<span class='json-string-content'>[]</span>";
        } else {
            if (is_scalar($var) || is_null($var)) {
                $value = $this->escapeHtml(format_param($var));
                $html .= "<span class='json-string-content'>{$value}</span>";
            } else {
                $value = $this->escapeHtml(is_object($var) && method_exists($var, '__toString') ? (string) $var : get_debug_type($var));
                $html .= "<span class='json-string-content'>{$value}</span>";
            }
        }

        // 右侧类型标记
        $rightType = $data['right'] ?? '';
        if ($rightType) {
            $html .= "<span class='json-right'>" . $this->escapeHtml($rightType) . "</span>";
        }

        return $html;
    }

    /**
     * 渲染SQL分组（向后兼容，优先使用视图组件）
     *
     * @param  array  $group 分组数据
     * @return string HTML字符串
     */
    protected function renderSqlGroup(array $group): string
    {
        // 优先尝试使用 Blade 组件
        if ($this->canUseBladeViews()) {
            try {
                return view('trace::components.sql-group', [
                    'name' => $group['name'] ?? 'SQL Group',
                    'class' => $group['class'] ?? 'sql-group',
                    'collapsed' => $group['collapsed'] ?? false,
                    'count' => $group['count'] ?? 0,
                    'sqls' => $group['sqls'] ?? [],
                ])->render();
            } catch (\Throwable $e) {
                $this->logTraceError('Blade SQL group render failed', $e);
            }
        }

        return $this->renderDynamicSqlGroup($group);
    }

    /**
     * HTML 实体编码
     *
     * @param string $text
     * @return string
     */
    protected function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 安全 JSON 编码（非法 UTF-8 替换，编码失败时回退）
     */
    protected function safeJsonEncode(mixed $value, int $flags = 0): string
    {
        $encoded = json_encode($value, $flags | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $encoded === false ? '[]' : $encoded;
    }

    /**
     * 处理 Trace 数据（向后兼容，优先使用视图组件）
     *
     * @param array $data Trace数据
     * @return string HTML字符串
     */
    protected function handleTraceData($data = []): string
    {
        $editor = $this->getEditorConfig();

        // 优先尝试使用 Blade 组件
        if ($this->canUseBladeViews()) {
            try {
                return view('trace::components.trace-item', [
                    'data' => array_merge($data, ['editor' => $editor]),
                ])->render();
            } catch (\Throwable $e) {
                $this->logTraceError('Blade trace item render failed', $e);
            }
        }

        return $this->renderDynamicTraceItem($data, $editor);
    }

    /**
     * 把trace数据渲染到响应的html中
     *
     * 使用 iframe + srcdoc 实现完全的浏览器级 CSS/JS 隔离，
     * 外部样式无法穿透 iframe 边界，从根本上杜绝样式污染。
     *
     * @param  Request  $request  HTTP 请求对象
     * @param  SymfonyResponse  $response  HTTP 响应对象（支持多种响应类型）
     * @return SymfonyResponse 返回处理后的响应对象
     */
    public function renderTraceStyleAndScript(Request $request, SymfonyResponse $response): SymfonyResponse
    {
        if (! is_enable_trace()) {
            return $response;
        }

        // 响应体必须可读且为字符串：BinaryFileResponse / StreamedResponse 不处理
        if (! method_exists($response, 'getContent') || $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            return $response;
        }
        if ($response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return $response;
        }

        // 只处理 HTML 响应（JSON / 文件 / 纯文本等一律不注入）
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        if ($contentType !== '' && ! str_contains($contentType, 'text/html')) {
            return $response;
        }
        if ($contentType === '') {
            return $response;
        }

        $traceContent = $this->output($response);

        if (empty($traceContent)) {
            return $response;
        }

        try {
            $content = $response->getContent();
        } catch (\Throwable) {
            return $response;
        }

        // 检查内容是否为空
        if (! is_string($content) || $content === '') {
            return $response;
        }

        // 仅 GET 请求的 HTML 响应注入面板
        if (! $request->isMethod('get') || $request->expectsJson()) {
            return $response;
        }

        // 使用 iframe + srcdoc 实现完全隔离
        $iframeHtml = $this->buildIsolatedIframe($traceContent);

        // 注入到 </body> 之前
        $posBody = strripos($content, '</body>');

        if ($posBody !== false) {
            $content = substr($content, 0, $posBody) . $iframeHtml . substr($content, $posBody);
        } else {
            // 回退：尝试在 <body> 标签后插入
            $posBodyStart = stripos($content, '<body');
            if ($posBodyStart !== false) {
                $posBodyEnd = stripos($content, '>', $posBodyStart);
                if ($posBodyEnd !== false) {
                    $content = substr($content, 0, $posBodyEnd + 1) . $iframeHtml . substr($content, $posBodyEnd + 1);
                } else {
                    $content .= $iframeHtml;
                }
            } else {
                // 最终回退：追加到末尾
                $content .= $iframeHtml;
            }
        }

        $response->setContent($content);
        $response->headers->remove('Content-Length');

        return $response;
    }

    /**
     * 构建带 srcdoc 的隔离 iframe
     *
     * 将调试面板内容包装为完整的 HTML 文档，通过 iframe 的 srcdoc 属性注入，
     * 利用浏览器原生的跨文档隔离机制，彻底阻断外部 CSS/JS 的干扰。
     *
     * @param  string  $panelContent  面板 HTML 内容
     * @return string  完整的 iframe HTML 标签 + 父页面管理脚本
     */
    protected function buildIsolatedIframe(string $panelContent): string
    {
        $iframeId = 'tfrm' . bin2hex(random_bytes(4));
        $isBlade = $this->isBladePanel($panelContent);

        if (! $isBlade) {
            // Heredoc 面板 (trace-tools-box)：需读取并内联 CSS/JS 资源文件
            $css = $this->getAssetContent('trace.css');
            $js = $this->getAssetContent('trace.js');
            $css = str_ireplace('</style', '<\\/style', $css);
            $js = str_ireplace('</script', '<\\/script', $js);
            $panelContent = str_ireplace('</script', '<\\/script', $panelContent);
            $bodyContent = "<style>{$css}</style>\n{$panelContent}\n<script>{$js}</script>";
        } else {
            // Blade 面板 (trace-debug-panel)：样式与脚本已内联在模板输出中
            $bodyContent = $panelContent;
        }

        $docHtml = $this->buildIframeDocument($bodyContent);
        $srcdoc = htmlspecialchars($docHtml, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');

        $style = $this->getParentIframeStyle($iframeId);
        $script = $this->getParentIframeScript($iframeId);

        return $style . "\n"
            . '<iframe id="' . $iframeId . '" srcdoc="' . $srcdoc . '" '
            . 'style="position:fixed;bottom:0;right:0;left:auto;width:80px;z-index:2147483646;border:none;background:transparent;transition:width .25s ease,height .25s ease;height:20px;max-height:100vh;" '
            . 'title="Trace Debug Panel" scrolling="no" frameborder="0" allowtransparency="true">'
            . '</iframe>' . "\n"
            . $script;
    }

    /**
     * 判断面板内容是否为 Blade 渲染的 trace-debug-panel
     *
     * @param  string  $content
     * @return bool
     */
    protected function isBladePanel(string $content): bool
    {
        return str_contains($content, 'trace-debug-panel');
    }

    /**
     * 构建 iframe 内完整的 HTML5 文档
     *
     * @param  string  $bodyContent  body 内容（含内联 CSS/JS）
     * @return string  完整 HTML 文档
     */
    protected function buildIframeDocument(string $bodyContent): string
    {
        $heightReporter = $this->getIframeHeightReporter();

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="zh-CN">' . "\n"
            . '<head>' . "\n"
            . '<meta charset="UTF-8">' . "\n"
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n"
            . '<style>html,body{margin:0;padding:0;overflow:hidden;background:transparent;}</style>' . "\n"
            . '</head>' . "\n"
            . '<body>' . "\n"
            . $bodyContent . "\n"
            . $heightReporter . "\n"
            . '</body>' . "\n"
            . '</html>';
    }

    /**
     * 获取 iframe 高度上报脚本
     *
     * 通过 MutationObserver 监控面板 DOM 变化，自动向父页面报告当前高度，
     * 确保 iframe 始终匹配面板内容的实际尺寸，避免遮挡页面或出现多余空白。
     *
     * @return string JS 脚本
     */
    protected function getIframeHeightReporter(): string
    {
        $script = <<<'JS'
<script>
(function() {
    'use strict';
    function reportHeight() {
        var h = Math.max(
            document.body.scrollHeight || 0,
            document.documentElement.scrollHeight || 0,
            document.body.offsetHeight || 0,
            document.documentElement.offsetHeight || 0
        );
        if (h < 1) h = 1;
        try { window.parent.postMessage({_trh:h}, '*'); } catch(e) {}
    }
    // 延迟多次报告，确保内容完全渲染
    setTimeout(reportHeight, 30);
    setTimeout(reportHeight, 150);
    setTimeout(reportHeight, 500);
    // 监听 DOM 变化自动上报
    var observer = new MutationObserver(function() { setTimeout(reportHeight, 30); });
    observer.observe(document.body, {
        childList: true, subtree: true, attributes: true,
        attributeFilter: ['class', 'style', 'hidden']
    });
    // 监听父页面命令
    window.addEventListener('message', function(e) {
        if (!e.data || typeof e.data._trc !== 'string') return;
        var d = document;
        var panel = d.getElementById('trace-debug-panel');
        var container = d.querySelector('#trace-tools-box .tabs-container');
        var logo = d.querySelector('#trace-tools-box .trace-logo');
        switch(e.data._trc) {
            case 'esc':
                // trace-debug-panel: 隐藏面板
                if (panel) { panel.style.display = 'none'; }
                // trace-tools-box: 收起 tabs，显示 logo
                if (container) { container.classList.remove('visible'); }
                if (logo) { logo.classList.remove('hidden'); }
                setTimeout(reportHeight, 200);
                break;
            case 'show':
                // trace-debug-panel: 显示面板
                if (panel) { panel.style.display = 'block'; }
                // trace-tools-box: 展开 tabs，隐藏 logo
                if (container) { container.classList.add('visible'); }
                if (logo) { logo.classList.add('hidden'); }
                setTimeout(reportHeight, 200);
                break;
        }
    });
})();
</script>
JS;

        return str_ireplace('</script', '<\\/script', $script);
    }

    /**
     * 生成父页面 iframe 容器样式
     *
     * @param  string  $iframeId
     * @return string <style> 标签
     */
    protected function getParentIframeStyle(string $iframeId): string
    {
        return <<<CSS
<style>
#{$iframeId} {
    position: fixed !important;
    bottom: 0 !important;
    /* left/right/width/height 由 JS 动态控制，禁止 !important 以免覆盖 JS 内联样式 */
    right: 0;
    left: auto;
    width: 80px;
    height: 20px;
    z-index: 2147483646 !important;
    border: none !important;
    background: transparent !important;
    /* 禁用 CSS transition：transition 会导致 iframe 尺寸变化延迟 250ms，
       与 iframe 内 MutationObserver 的 reportHeight() 产生竞态条件，
       使得 _trh 消息在过渡中拿到旧尺寸，错误地触发 re-expand。 */
    transition: none !important;
    max-height: 100vh !important;
    display: block !important;
    margin: 0 !important;
    padding: 0 !important;
}
</style>
CSS;
    }

    /**
     * 生成父页面管理脚本
     *
     * 负责：
     * - 接收 iframe 高度上报并动态调整 iframe 尺寸
     * - 全局 ESC 键隐藏面板、Ctrl+Shift+D 重新打开
     * - 面板隐藏后显示浮动重开按钮
     *
     * @param  string  $iframeId
     * @return string <script> 标签
     */
    protected function getParentIframeScript(string $iframeId): string
    {
        $escapedId = preg_replace('/[^a-zA-Z0-9_-]/', '', $iframeId) ?? '';
        $script = <<<JS
<script>
(function() {
    'use strict';
    var iframe = document.getElementById('{$escapedId}');
    if (!iframe) return;

    // 展开态尺寸常量
    var EXPANDED_WIDTH = '100vw';
    var EXPANDED_HEIGHT = 320; // px，固定高度，内容区自行滚动
    var COLLAPSED_WIDTH = '80px';
    var COLLAPSED_HEIGHT = 20;

    // 冷却期状态：折叠后短时间内 _trh 消息不可靠（iframe 视口还在收缩），
    // 阻止 _trh 误触 re-expand，并在冷却结束后根据最后收到的 _trh 值决定是否需要展开
    var collapseCooldown = false;
    var cooldownTimer = null;
    var pendingTrh = null; // 冷却期内最后收到的 _trh 高度值

    // 设置 iframe 为展开态（全宽面板，固定 320px 高度）
    function setExpanded() {
        iframe.style.left = '0';
        iframe.style.right = 'auto';
        iframe.style.width = EXPANDED_WIDTH;
        iframe.style.height = EXPANDED_HEIGHT + 'px';
        iframe.style.pointerEvents = 'auto';
        iframe.style.display = 'block';
    }

    // 设置 iframe 为折叠态（右下角 logo），完整恢复初始样式
    function setCollapsed() {
        iframe.style.left = 'auto';
        iframe.style.right = '0';
        iframe.style.width = COLLAPSED_WIDTH;
        iframe.style.height = COLLAPSED_HEIGHT + 'px';
        iframe.style.pointerEvents = 'auto';
        // 将 display 重置为空字符串，让 CSS 中 display: block !important 生效，
        // 避免 Ctrl+Shift+D 等历史操作遗留的 inline display 值干扰布局
        iframe.style.display = '';
    }

    // 启动折叠冷却期
    function startCollapseCooldown() {
        collapseCooldown = true;
        pendingTrh = null;
        if (cooldownTimer) clearTimeout(cooldownTimer);
        cooldownTimer = setTimeout(function() {
            collapseCooldown = false;
            cooldownTimer = null;
            // 冷却结束：若期间收到展开高度请求（h > 50），则执行展开
            if (pendingTrh !== null && pendingTrh > 50) {
                setExpanded();
            }
            pendingTrh = null;
        }, 400);
    }

    // 接收 iframe 消息（高度上报 + 命令）
    window.addEventListener('message', function(e) {
        if (!e.data) return;
        // 高度上报：仅用于判断折叠/展开状态切换，不动态调整尺寸
        if (typeof e.data._trh === 'number') {
            if (!iframe || !document.body.contains(iframe)) return;
            var h = Math.max(e.data._trh, 1);
            if (collapseCooldown) {
                // 冷却期内只记录最新高度，不执行任何尺寸操作
                pendingTrh = h;
                return;
            }
            if (iframe.style.display !== 'none') {
                if (h > 50) {
                    setExpanded();
                } else {
                    setCollapsed();
                }
            }
        }
        // iframe 内的 ESC 命令 → 隐藏 iframe
        if (e.data._trc === 'esc' && iframe.style.display !== 'none') {
            iframe.style.display = 'none';
            iframe.style.height = '0px';
            iframe.style.pointerEvents = 'none';
            showReopenBtn();
        }
        // iframe 内的折叠命令（trace-tools-box 关闭按钮/ESC）→ 折叠 iframe 到右下角
        if (e.data._trc === 'collapsed' && iframe.style.display !== 'none') {
            setCollapsed();
            startCollapseCooldown();
        }
    });

    // 全局键盘快捷键
    function handleKeydown(e) {
        if (!iframe || !document.body.contains(iframe)) {
            document.removeEventListener('keydown', handleKeydown);
            return;
        }
        // ESC: 隐藏面板
        if (e.key === 'Escape') {
            if (iframe.style.display !== 'none') {
                iframe.style.display = 'none';
                iframe.style.height = '0px';
                iframe.style.pointerEvents = 'none';
                showReopenBtn();
                try { iframe.contentWindow.postMessage({_trc:'esc'}, '*'); } catch(ex) {}
            }
        }
        // Ctrl+Shift+D: 重新打开（展开态）
        if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd')) {
            e.preventDefault();
            iframe.style.display = 'block';
            setExpanded();
            hideReopenBtn();
            try { iframe.contentWindow.postMessage({_trc:'show'}, '*'); } catch(ex) {}
        }
    }
    document.addEventListener('keydown', handleKeydown);

    // 浮动重开按钮
    var reopenBtn = null;
    function showReopenBtn() {
        if (reopenBtn) return;
        reopenBtn = document.createElement('div');
        reopenBtn.id = 'trace-reopen-btn';
        reopenBtn.innerHTML = '&#x1F4CA;';
        reopenBtn.title = '打开 Trace 调试面板 (Ctrl+Shift+D)';
        var s = reopenBtn.style;
        s.position = 'fixed';
        s.bottom = '10px';
        s.right = '10px';
        s.zIndex = '2147483647';
        s.width = '40px';
        s.height = '40px';
        s.borderRadius = '20px';
        s.background = 'linear-gradient(135deg, #667eea, #764ba2)';
        s.color = '#fff';
        s.fontSize = '20px';
        s.display = 'flex';
        s.alignItems = 'center';
        s.justifyContent = 'center';
        s.cursor = 'pointer';
        s.boxShadow = '0 4px 15px rgba(102,126,234,.3)';
        s.border = 'none';
        s.userSelect = 'none';
        s.transition = 'transform .2s';
        reopenBtn.addEventListener('click', function() {
            iframe.style.display = 'block';
            setExpanded();
            hideReopenBtn();
            try { iframe.contentWindow.postMessage({_trc:'show'}, '*'); } catch(ex) {}
        });
        reopenBtn.addEventListener('mouseenter', function() { this.style.transform = 'scale(1.1)'; });
        reopenBtn.addEventListener('mouseleave', function() { this.style.transform = 'scale(1)'; });
        document.body.appendChild(reopenBtn);
    }
    function hideReopenBtn() {
        if (reopenBtn) { reopenBtn.remove(); reopenBtn = null; }
    }
})();
</script>
JS;

        // 防止脚本内容中出现 </script> 提前截断 HTML 文档
        return str_ireplace('</script', '<\\/script', $script);
    }

    /**
     * 读取扩展包静态资源文件内容
     *
     * @param  string  $filename  文件名（如 'trace.css', 'trace.js'）
     * @return string  文件内容，读取失败时返回空字符串
     */
    protected function getAssetContent(string $filename): string
    {
        // 基于当前文件位置推导包根目录
        // __DIR__ = src/Trace/Traits/ → 上溯三级到包根
        if ($filename === '' || basename($filename) !== $filename || str_contains($filename, '..')) {
            return '';
        }

        $basePath = dirname(__DIR__, 3);
        $subDir = pathinfo($filename, PATHINFO_EXTENSION); // 'css' or 'js'
        $filePath = $basePath . '/src/Resources/' . $subDir . '/' . $filename;

        if (file_exists($filePath) && is_file($filePath)) {
            $content = @file_get_contents($filePath);
            return $content !== false ? $content : '';
        }

        // 备选：直接在 Resources 根目录查找
        $altPath = $basePath . '/src/Resources/' . ltrim($filename, '/');
        if (file_exists($altPath) && is_file($altPath)) {
            $content = @file_get_contents($altPath);
            return $content !== false ? $content : '';
        }

        return '';
    }

    /**
     * 记录 Trace 内部错误到日志
     *
     * 仅在调试模式下记录，避免在生产环境产生噪点。
     * 这些错误通常意味着 Blade 视图不可用等降级路径，
     * 不影响实际功能，但有助于开发排查。
     *
     * @param string $message 错误描述
     * @param \Throwable|null $e 异常对象
     */
    protected function logTraceError(string $message, ?\Throwable $e = null): void
    {
        if (!config('app.debug', false)) {
            return;
        }
        try {
            $logMsg = '[Trace] ' . $message;
            if ($e !== null) {
                $logMsg .= ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
            }
            error_log($logMsg);
        } catch (\Throwable) {
            // 日志记录本身失败，无法再降级
        }
    }
}
