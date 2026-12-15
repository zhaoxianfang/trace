<?php

namespace zxf\Trace\Traits;

/**
 * 视图数据收集 Trait
 *
 * 负责：
 * 1. 监听视图编译事件，收集视图加载数据和传递的参数
 * 2. 获取已加载的视图信息列表
 * 3. 支持视图文件路径 IDE 链接跳转
 */
trait ViewCollectorTrait
{
    /**
     * 监听视图编译事件，收集视图加载数据和传递的参数
     *
     * 捕获每个已加载视图的路径和传递的所有参数/变量，
     * 用于在 View 标签页中展开查看
     *
     * @return void
     */
    protected function listenViewComposing(): void
    {
        // 与 SQL / 模型监听器一致：只注册一次，避免常驻进程下重复挂 listener
        if (self::$viewListenersRegistered) {
            return;
        }

        try {
            if (!class_exists('Illuminate\Support\Facades\Event')) {
                return;
            }

            self::$viewListenersRegistered = true;

            \Illuminate\Support\Facades\Event::listen('composing:*', function (...$args) {
                if (self::$currentRequestId !== $this->requestId) {
                    return;
                }

                try {
                    // Laravel 的 composing 事件：composing: {viewName} / [viewName] 或 (viewName, [view])
                    $view = null;
                    foreach ($args as $arg) {
                        if (is_array($arg)) {
                            foreach ($arg as $candidate) {
                                if ($candidate instanceof \Illuminate\View\View) {
                                    $view = $candidate;
                                    break;
                                }
                            }
                        } elseif ($arg instanceof \Illuminate\View\View) {
                            $view = $arg;
                        }
                        if ($view !== null) {
                            break;
                        }
                    }
                    if (!$view instanceof \Illuminate\View\View) {
                        return;
                    }

                    $viewName = $view->getName();
                    $viewPath = $view->getPath();

                    // 忽略 trace 包自身的视图（避免面板渲染过程中递归采集、暴露面板自身参数）
                    $normalizedPath = str_replace('\\', '/', (string) $viewPath);
                    if (str_contains($normalizedPath, 'zxf/trace') || str_contains($normalizedPath, '/trace/src/Resources/views')
                        || str_starts_with((string) $viewName, 'trace::')
                    ) {
                        return;
                    }

                    $viewData = $view->getData();
                    $filteredData = array_diff_key($viewData, array_flip([
                        '__env', 'app', 'errors',
                    ]));

                    // 对采集数据做安全瘦身：大对象/大数组仅保留摘要标记，
                    // 避免导航菜单、整页 HTML 等 MB 级变量被每个嵌套视图重复采集
                    // （曾导致调试面板体积膨胀到 20MB+，撑爆 128M memory_limit）。
                    $filteredData = $this->sanitizeViewParams($filteredData);

                    $requestId = (string) $this->requestId;

                    // 单请求视图采集上限，防止视图大量嵌套时无限增长
                    if (count(self::$viewDataCollector[$requestId] ?? []) >= 200 && ! isset(self::$viewDataCollector[$requestId][$viewName])) {
                        return;
                    }

                    self::$viewDataCollector[$requestId] ??= [];
                    self::$viewDataCollector[$requestId][$viewName] = [
                        'name' => $viewName,
                        'path' => $viewPath,
                        'data' => $filteredData,
                    ];
                } catch (\Throwable $e) {
                    // 静默处理视图数据收集错误
                }
            });
        } catch (\Throwable $e) {
            // 静默处理监听器注册错误
        }
    }

    /**
     * 对视图参数做安全瘦身
     *
     * 调试面板只需要让开发者「看到参数的存在与摘要」，不需要把 MB 级数据
     * 重复塞进每个嵌套视图的采集记录。规则：
     * - 单个字符串超过 2KB：截断并追加省略标记；
     * - 单个数组/对象序列化超过 8KB：保留键名清单与摘要标记；
     * - 其它保留原样，方便小参数排查。
     *
     * @param  array  $data  视图参数
     * @return array 瘦身后的参数
     */
    protected function sanitizeViewParams(array $data): array
    {
        $maxStringLength = 2048;
        $maxArrayJsonBytes = 8192;

        foreach ($data as $key => $value) {
            if (is_string($value) && strlen($value) > $maxStringLength) {
                $data[$key] = mb_substr($value, 0, $maxStringLength).'… [已截断，共 '.strlen($value).' 字节]';
            } elseif (is_array($value) || is_object($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($encoded !== false && strlen($encoded) > $maxArrayJsonBytes) {
                    $keys = is_array($value) ? array_keys($value) : [];
                    $data[$key] = [
                        '__trace_truncated' => true,
                        '__size_bytes' => strlen($encoded),
                        '__keys' => array_slice(array_map('strval', $keys), 0, 30),
                    ];
                }
            }
        }

        return $data;
    }

    /**
     * 获取已加载的视图信息
     *
     * @return array 视图信息列表
     */
    public function getViewInfo(): array
    {
        $viewFiles = [];
        $requestId = (string) $this->requestId;
        $viewData = self::$viewDataCollector[$requestId] ?? [];

        if (!empty($viewData)) {
            foreach ($viewData as $viewName => $info) {
                $relativePath = \zxf\Trace\Helpers\EnvHelper::relativePath((string) $info['path']);
                $paramCount = count($info['data']);

                $viewFiles[] = [
                    'type' => 'view_item',
                    'label' => $viewName,
                    'right' => $paramCount > 0 ? $paramCount . ' 个参数' : '',
                    'view_path' => $info['path'],
                    'view_path_rel' => $relativePath,
                    'view_params' => $info['data'],
                    'param_count' => $paramCount,
                ];

                if (count($viewFiles) >= 100) {
                    break;
                }
            }

            unset(self::$viewDataCollector[$requestId]);
            return $viewFiles;
        }

        // 回退方案：仅显示视图文件路径（view composer 不可用时）
        try {
            if (! function_exists('app') || ! app()->bound('view')) {
                return [];
            }
            $viewFinder = app('view')->getFinder();
            $views = method_exists($viewFinder, 'getViews') ? $viewFinder->getViews() : [];
            foreach ($views as $alias => $viewPath) {
                $relativePath = \zxf\Trace\Helpers\EnvHelper::relativePath((string) $viewPath);
                $viewFiles[] = [
                    'type' => 'view_item',
                    'label' => $alias,
                    'right' => '',
                    'view_path' => $viewPath,
                    'view_path_rel' => $relativePath,
                    'view_params' => [],
                    'param_count' => 0,
                ];
                if (count($viewFiles) >= 100) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // 视图查找器不可用
        }

        unset(self::$viewDataCollector[$requestId]);

        return $viewFiles;
    }
}
