<?php

namespace zxf\Trace\Traits;

use Illuminate\Http\Request;

/**
 * 异常调试 HTML 输出 Trait
 *
 * 负责：
 * 1. 生成友好的异常调试页面
 * 2. 支持多种数据类型展示（字符串、代码、文件链接）
 * 3. 响应式布局，适配移动端
 * 4. 可选集成 Trace 调试工具
 */
trait ExceptionShowDebugHtmlTrait
{
    /**
     * 输出调试 HTML 页面
     *
     * @param  array  $list       调试信息列表（键值对）
     * @param  string  $title      页面标题
     * @param  int     $statusCode HTTP 状态码（默认 500）
     * @param  bool    $showTrace  是否显示 Trace 调试工具（默认 true）
     *
     * @return \Illuminate\Http\Response
     */
    public function outputDebugHtml(array $list = [], string $title = '', int $statusCode = 500, bool $showTrace = true)
    {
        // 死循环防护
        if (!\zxf\Trace\InfiniteLoopGuard::enter('outputDebugHtml')) {
            return response('系统错误', 500);
        }

        try {
            return $this->doOutputDebugHtml($list, $title, $statusCode, $showTrace);
        } finally {
            \zxf\Trace\InfiniteLoopGuard::exit();
        }
    }

    /**
     * 实际输出调试 HTML 页面
     *
     * @param  array  $list       调试信息列表（键值对）
     * @param  string  $title      页面标题
     * @param  int     $statusCode HTTP 状态码（默认 500）
     * @param  bool    $showTrace  是否显示 Trace 调试工具（默认 true）
     *
     * @return \Illuminate\Http\Response
     */
    private function doOutputDebugHtml(array $list = [], string $title = '', int $statusCode = 500, bool $showTrace = true)
    {
        // 规范化 HTTP 状态码，避免把业务码 / 越界值当作 HTTP 状态发出
        $statusCode = $this->normalizeHttpCode($statusCode);

        // 处理标题，为空时使用默认标题
        $title = ! empty($title) ? $title : '系统错误/调试';

        // 标准化数据列表格式
        $newList = $this->normalizeDebugList($list);

        // 标题过长时截断
        $title = mb_strlen($title, 'utf-8') > 20 ? mb_substr($title, 0, 20, 'utf-8').'...' : $title;

        // 尝试使用 Blade 视图
        try {
            if (function_exists('view') && app()->bound('view')) {
                $view = app('view');
                
                // 检查 debug 视图是否存在
                if ($view->exists('trace::debug')) {
                    $html = $view->make('trace::debug', [
                        'title' => $title,
                        'list' => $newList,
                        'editor' => config('trace.editor') ?? 'phpstorm',
                    ])->render();
                    
                    $resp = response($html, $statusCode)->header('Content-Type', 'text/html');
                    
                    // 如果不显示 Trace 调试工具，直接返回响应
                    if (! $showTrace) {
                        return $resp;
                    }

                    // 否则，集成 Trace 调试工具
                    return $this->attachTraceToResponse($resp);
                }
            }
        } catch (\Throwable $e) {
            // 视图渲染失败，降级到内置模板
        }

        // 降级：使用 error 视图
        return $this->renderErrorView($title, $newList, $statusCode, $showTrace);
    }

    /**
     * 标准化调试数据列表
     *
     * @param array $list 原始数据列表
     * @return array 标准化后的列表
     */
    private function normalizeDebugList(array $list): array
    {
        $newList = [];
        
        if (! $this->isValidMultiDimensionalArray($list)) {
            // 将数据转换为标准格式：['type', 'label', 'value']
            foreach ($list as $key => $value) {
                $type = is_array($value) ? 'code' : 'string';
                $newList[] = [
                    'type' => $type,
                    'label' => (string) $key,
                    'value' => $type == 'code'
                        ? (string) json_encode($value, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)
                        : (is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)),
                ];
            }
        } else {
            // 已经是标准格式，处理 debug_file 类型
            foreach ($list as $item) {
                if ($item['type'] === 'debug_file') {
                    $item['editor'] = config('trace.editor') ?? 'phpstorm';
                }
                $newList[] = $item;
            }
        }
        
        return $newList;
    }

    /**
     * 附加 Trace 调试工具到响应
     *
     * @param \Illuminate\Http\Response $resp
     * @return \Illuminate\Http\Response
     */
    private function attachTraceToResponse($resp)
    {
        // 如果 trace 未启用，直接返回响应，不注入调试信息
        if (! is_enable_trace()) {
            return $resp;
        }

        try {
            if (! app()->bound('trace')) {
                return $resp;
            }
            /** @var \zxf\Trace\Handle $trace */
            $trace = app('trace');
            $request = app()->bound('request') ? app('request') : app(Request::class);
            if (! $request instanceof Request) {
                return $resp;
            }
            return $trace->renderTraceStyleAndScript($request, $resp);
        } catch (\Throwable $e) {
            return $resp;
        }
    }

    /**
     * 渲染错误视图（当 Blade 视图不可用时）
     *
     * @param string $title
     * @param array $list
     * @param int $statusCode
     * @param bool $showTrace
     * @return \Illuminate\Http\Response
     */
    private function renderErrorView(string $title, array $list, int $statusCode, bool $showTrace)
    {
        // 尝试使用 error 视图
        try {
            if (function_exists('view') && app()->bound('view')) {
                $view = app('view');
                if ($view->exists('trace::error')) {
                    $html = $view->make('trace::error', [
                        'code' => $statusCode,
                        'title' => $title,
                        'message' => '系统调试信息已收集，请查看详细内容',
                        'list' => $list,
                        'isDebug' => true,
                        'requestId' => $this->generateRequestId(),
                        'timestamp' => date('Y-m-d H:i:s'),
                        'editor' => config('trace.editor') ?? 'phpstorm',
                    ])->render();
                    
                    $resp = response($html, $statusCode)->header('Content-Type', 'text/html');
                    
                    if (! $showTrace) {
                        return $resp;
                    }

                    return $this->attachTraceToResponse($resp);
                }
            }
        } catch (\Throwable $e) {
            // 降级到最简响应
        }
        
        return response('系统错误', $statusCode);
    }

    /**
     * 生成请求 ID
     *
     * @return string
     */
    private function generateRequestId(): string
    {
        try {
            if (function_exists('request') && request()) {
                $header = (string) request()->header('X-Request-ID', '');
                if ($header !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $header)) {
                    return $header;
                }
            }
        } catch (\Throwable $e) {
            // 忽略请求获取错误
        }
        return substr(bin2hex(random_bytes(6)), 0, 12);
    }

    /**
     * 验证是否为有效的多维数组
     *
     * 有效的格式：每个元素必须是数组且包含 'type'、'label'、'value' 键
     *
     * @param  array  $array 待验证的数组
     *
     * @return bool true 表示有效，false 表示无效
     */
    private function isValidMultiDimensionalArray(array $array): bool
    {
        foreach ($array as $item) {
            if (! is_array($item) || ! isset($item['type'], $item['label'], $item['value'])) {
                return false;
            }
        }

        // 数组不能为空
        return ! empty($array);
    }
}
