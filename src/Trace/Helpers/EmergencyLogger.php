<?php

namespace zxf\Trace\Helpers;

/**
 * 紧急日志记录器
 *
 * 承担 EmergencyRenderer::logError() 的日志逻辑：
 * - 写入系统 error_log
 * - 按优先级写入 storage/logs/emergency 等目录（带路径安全校验与保留天数清理）
 */
class EmergencyLogger
{
    public static function logError(\Throwable|string $error, string $context = ''): void
    {
        try {
            $message = $error instanceof \Throwable ? $error->getMessage() : (string) $error;

            // 转义特殊字符，防止日志注入
            $safeMessage = str_replace(["\r", "\n"], ['', ' '], $message);
            $safeMessage = mb_strcut($safeMessage, 0, 2000, 'UTF-8');
            $safeContext = str_replace(["\r", "\n"], ['', ' '], $context);

            // 1. 优先走 Laravel 日志系统（Laravel 优先 / 不造轮子）：
            //    宿主日志通道已具备轮转、集中采集、级别过滤等能力，无需本包重复落盘。
            if (function_exists('app') && app()->bound('log')) {
                app('log')->emergency('[Trace] ' . $safeMessage, ['context' => $safeContext]);
                return;
            }

            $logMessage = sprintf(
                "[%s] [EMERGENCY] %s | Context: %s\n",
                date('Y-m-d H:i:s'),
                $safeMessage,
                $safeContext
            );

            // 2. 框架不可用时（致命错误 / 引导阶段 / CLI），再落盘 + error_log
            @error_log($logMessage);
            self::writeToLogFile($logMessage);
        } catch (\Throwable $e) {
            // 忽略所有日志记录错误，防止递归
        }
    }

    /**
     * 尝试将日志写入文件（多种路径）
     *
     * 优先级：
     * 1. Laravel storage_path() 函数（如果可用）
     * 2. 通过 vendor 路径反推项目根目录
     * 3. 通过 $_SERVER/环境变量/当前工作目录检测
     * 4. 系统临时目录（兜底）
     *
     * @param string $logMessage
     * @return void
     */
    private static function writeToLogFile(string $logMessage): void
    {
        // 读取 config/trace.php 的 fallback_handler.emergency_log 配置（统一经 EnvHelper::config）。
        // 若显式关闭紧急日志，则直接跳过文件写入（error_log 仍在 logError 中执行）。
        $emergencyEnabled = (bool) EnvHelper::config('fallback_handler.emergency_log.enabled', true);
        $configuredPath = (string) EnvHelper::config('fallback_handler.emergency_log.path', '');

        if (! $emergencyEnabled) {
            return;
        }

        $possibleLogDirs = [];

        // 1. 优先使用配置的日志路径（相对于 storage_path，未提供 storage_path 时按绝对路径处理）
        if ($configuredPath !== '') {
            try {
                $configuredDir = self::resolveConfiguredLogDir($configuredPath);
                if ($configuredDir !== null) {
                    $possibleLogDirs[] = $configuredDir;
                }
            } catch (\Throwable) {
                // 配置路径解析失败，回退到默认探测
            }
        }

        // 2. 尝试使用 Laravel 的 storage_path() 函数
        try {
            if (function_exists('storage_path')) {
                $storageLogs = storage_path('logs');
                if ($storageLogs) {
                    $possibleLogDirs[] = $storageLogs;
                }
            }
        } catch (\Throwable $e) {
            // storage_path() 不可用
        }

        // 2. 通过 Composer vendor 路径反推项目根目录（最可靠的方式）
        $projectBasePath = self::detectProjectBasePath();
        if ($projectBasePath) {
            $possibleLogDirs[] = $projectBasePath . '/storage/logs';
        }

        // 3. 标准 vendor 相对路径尝试（仅当确实安装在 vendor/zxf/trace 下才使用，避免写入包自身目录）
        $packageRoot = dirname(__DIR__, 2);
        if (str_contains(str_replace('\\', '/', $packageRoot), '/vendor/zxf/trace')) {
            $possibleLogDirs[] = dirname(__DIR__, 3) . '/storage/logs';
            $possibleLogDirs[] = dirname(__DIR__, 4) . '/storage/logs';
        }

        // 5. 系统临时目录（兜底）
        $possibleLogDirs[] = sys_get_temp_dir() . '/trace-logs';

        // 去重
        $possibleLogDirs = array_unique($possibleLogDirs);

        foreach ($possibleLogDirs as $logDir) {
            try {
                // 验证路径合法性
                if (empty($logDir) || strlen($logDir) < 3) {
                    continue;
                }

                if (!is_dir($logDir)) {
                    @mkdir($logDir, 0755, true);
                }

                if (is_dir($logDir) && is_writable($logDir)) {
                    $logFile = $logDir . '/emergency-' . date('Y-m-d') . '.log';
                    $result = @file_put_contents($logFile, $logMessage, FILE_APPEND | LOCK_EX);
                    if ($result !== false) {
                        self::cleanupExpiredLogs($logDir);
                        return; // 成功写入，退出
                    }
                }
            } catch (\Throwable $e) {
                // 继续尝试下一个目录
                continue;
            }
        }
    }

    /**
     * 按 retention_days 清理过期的紧急日志文件
     */
    private static function cleanupExpiredLogs(string $logDir): void
    {
        try {
            $retentionDays = 7;
            if (function_exists('config')) {
                $configured = \zxf\Trace\Helpers\EnvHelper::config('fallback_handler.emergency_log.retention_days', 7);
                if (is_numeric($configured) && (int) $configured > 0) {
                    $retentionDays = (int) $configured;
                }
            }
            $expireBefore = time() - $retentionDays * 86400;
            $files = @glob($logDir . '/emergency-*.log');
            if (! is_array($files)) {
                return;
            }
            foreach ($files as $file) {
                $mtime = @filemtime($file);
                if ($mtime !== false && $mtime < $expireBefore && is_file($file)) {
                    @unlink($file);
                }
            }
        } catch (\Throwable) {
            // 清理失败不影响日志写入
        }
    }

    /**
     * 解析并校验配置的日志目录
     *
     * 仅允许落在 storage/logs 之下（或绝对路径且包含 logs 目录），
     * 防止配置被污染后 mkdir 任意目录。
     */
    private static function resolveConfiguredLogDir(string $configuredPath): ?string
    {
        $configuredPath = trim($configuredPath);
        if ($configuredPath === '' || str_contains($configuredPath, "\0")) {
            return null;
        }

        $storageLogs = null;
        try {
            if (function_exists('storage_path')) {
                $storageLogs = realpath(storage_path('logs')) ?: storage_path('logs');
            }
        } catch (\Throwable) {
            $storageLogs = null;
        }

        // 相对路径按 storage 解析，且必须落在 storage/logs 内
        if (! str_starts_with($configuredPath, '/')) {
            $candidates = [];
            if (function_exists('storage_path')) {
                $candidates[] = storage_path($configuredPath);
            }
            if ($storageLogs !== null) {
                $candidates[] = $storageLogs . '/' . ltrim($configuredPath, '/');
            }
            foreach ($candidates as $candidate) {
                $resolved = self::normalizeSafePath($candidate);
                if ($resolved === null) {
                    continue;
                }
                if ($storageLogs === null || self::isPathWithin($resolved, $storageLogs)) {
                    return $resolved;
                }
            }

            return null;
        }

        // 绝对路径：仅允许包含 logs 段，避免误写系统目录
        $resolved = self::normalizeSafePath($configuredPath);
        if ($resolved === null) {
            return null;
        }
        $normalized = str_replace('\\', '/', $resolved);
        if (! str_contains($normalized, '/logs/') && ! str_ends_with($normalized, '/logs') && ! str_contains(strtolower($normalized), '/log/')) {
            return null;
        }

        return $resolved;
    }

    /**
     * 规范化路径并拒绝 .. 目录穿越
     */
    private static function normalizeSafePath(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return null;
        }
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        // 目标可能还未创建：对父目录做 realpath
        $parent = dirname($path);
        $base = basename($path);
        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }
        $realParent = realpath($parent);
        if ($realParent === false) {
            return rtrim($path, '/');
        }

        return rtrim($realParent, '/') . '/' . $base;
    }

    /**
     * 判断路径是否位于指定目录内
     */
    private static function isPathWithin(string $path, string $base): bool
    {
        $path = str_replace('\\', '/', $path);
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if ($base === '') {
            return false;
        }

        return $path === $base || str_starts_with($path, $base . '/');
    }

    /**
     * 检测 Laravel 项目根目录
     *
     * 通过多种方式智能检测项目根目录：
     * 1. 环境变量 APP_BASE_PATH
     * 2. $_SERVER 变量
     * 3. 通过 vendor 目录路径反推
     * 4. 查找 artisan 文件
     *
     * @return string|null 项目根目录路径，或 null 表示未找到
     */
    private static function detectProjectBasePath(): ?string
    {
        // 1. 检查 APP_BASE_PATH 环境变量
        $basePath = $_ENV['APP_BASE_PATH'] ?? $_SERVER['APP_BASE_PATH'] ?? getenv('APP_BASE_PATH');
        if ($basePath && is_string($basePath) && is_dir($basePath)) {
            return rtrim($basePath, '/');
        }

        // 2. 检查 LARAVEL_BASE_PATH 常量或环境变量
        $laravelBase = $_ENV['LARAVEL_BASE_PATH'] ?? $_SERVER['LARAVEL_BASE_PATH'] ?? getenv('LARAVEL_BASE_PATH') ?? null;
        if ($laravelBase && is_string($laravelBase) && is_dir($laravelBase)) {
            return rtrim($laravelBase, '/');
        }

        // 3. 搜索项目根目录（通过查找 artisan 文件）
        // 从当前包目录向上最多 10 层查找
        $currentDir = dirname(__DIR__);
        $maxDepth = 10;
        for ($i = 0; $i < $maxDepth; $i++) {
            if (file_exists($currentDir . '/artisan') && file_exists($currentDir . '/composer.json')) {
                return $currentDir;
            }
            $parentDir = dirname($currentDir);
            if ($parentDir === $currentDir) {
                break; // 已到达文件系统根目录
            }
            $currentDir = $parentDir;
        }

        // 4. 尝试从 $_SERVER 获取
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        if ($docRoot && is_string($docRoot)) {
            // 检查 DOCUMENT_ROOT 的父目录（常见于 Laravel 的 public/ 子目录部署）
            $parentDocRoot = dirname($docRoot);
            if (file_exists($parentDocRoot . '/artisan')) {
                return $parentDocRoot;
            }
        }

        // 5. 尝试 getcwd()（当前工作目录）
        try {
            $cwd = getcwd();
            if ($cwd) {
                // 检查当前目录
                if (file_exists($cwd . '/artisan')) {
                    return $cwd;
                }
                // 检查父目录（如从 public/ 子目录启动）
                $parentCwd = dirname($cwd);
                if (file_exists($parentCwd . '/artisan')) {
                    return $parentCwd;
                }
            }
        } catch (\Throwable $e) {
            // getcwd() 可能在某些环境下失败
        }

        return null;
    }
}
