<?php

namespace zxf\Trace\Traits;

use Throwable;

/**
 * 发送异常通知给管理员等 Trait
 */
trait ExceptionNotifyTrait
{
    public function showExitMessage(Throwable $e): never
    {
        $code = $this->normalizeHttpCode(self::$code ?? 500);
        $rawMessage = self::$isSysErr ? $e->getMessage() : self::$message;
        $message = htmlspecialchars((string) $rawMessage, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $debugInfo = '';

        $isDebug = \zxf\Trace\Helpers\EnvHelper::isDebug();

        if ($isDebug) {
            $errFile = htmlspecialchars(\zxf\Trace\Helpers\EnvHelper::relativePath($e->getFile()).':'.$e->getLine().' (行)', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $debugInfo .= "<p>[异常提示]:</p>";
            $debugInfo .= "<p>➤ [异常文件]:{$errFile}</p>";

            // 匹配：Target class [admin] does not exist.
            if (preg_match('/Target class \[([a-z]+)\] does not exist\./', $rawMessage, $matches)) {
                $className = htmlspecialchars($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $debugInfo .= "<p>[调试提示]:</p>";
                $debugInfo .= "<p>➤ 请检查「{$className}」相关的类、中间件、路由是否存在；</p>";
                $debugInfo .= "<p>➤ 请检查「{$className}」相关的命名空间或字符串大小写等是否正确</p>";
            }
        }

        $title = '系统错误';
        try {
            $title = (string) config('app.name', '系统错误');
        } catch (\Throwable) {
            $title = '系统错误';
        }

        // 尝试使用 Blade 视图
        try {
            if (function_exists('view') && app()->bound('view')) {
                $view = app('view');
                
                // 检查 fatal 视图是否存在
                if ($view->exists('trace::fatal')) {
                    $html = $view->make('trace::fatal', [
                        'code' => $code,
                        'message' => $message,
                        'debugInfo' => $debugInfo,
                        'title' => $title,
                    ])->render();
                    
                    echo $html;
                    exit(1);
                }
            }
        } catch (\Throwable $viewError) {
            // 视图渲染失败，降级到通用视图
        }

        // 尝试使用 emergency 视图
        try {
            if (function_exists('view') && app()->bound('view')) {
                $view = app('view');
                if ($view->exists('trace::emergency')) {
                    $html = $view->make('trace::emergency', [
                        'code' => $code,
                        'title' => $title,
                        'message' => $message,
                        'emoji' => '💥',
                        'showDebug' => $isDebug,
                        'requestId' => $this->generateRequestId(),
                        'timestamp' => date('Y-m-d H:i:s'),
                    ])->render();
                    
                    echo $html;
                    exit(1);
                }
            }
        } catch (\Throwable $viewError) {
            // 视图渲染失败，降级到内置模板
        }

        // 最终兜底：直接输出
        $this->lastResortOutput($code, $message, $title);
    }

    /**
     * 生成请求 ID
     *
     * @return string
     */
    private function generateRequestId(): string
    {
        return \zxf\Trace\Helpers\EnvHelper::requestId();
    }

    /**
     * 最后的输出方案（当所有视图都不可用时）
     *
     * @param int $code
     * @param string $message
     * @param string $title
     */
    private function lastResortOutput(int $code, string $message, string $title): never
    {
        // 统一使用深蓝科技风兜底模板（与 yoc error.html 同风格）
        echo \zxf\Trace\EmergencyRenderer::buildDeepBlueFallbackHtml(
            $message,
            $code,
            $title !== '' ? $title : '系统错误',
            '/',
            false
        );

        exit(1);
    }
}
