<?php

namespace zxf\Trace\Traits;

/**
 * 基础信息收集 Trait
 *
 * 负责：
 * 1. 获取基础信息（请求信息、运行时间、内存等）
 * 2. 获取会话信息
 * 3. 获取请求/响应信息
 * 4. IP 地址脱敏处理
 */
trait InfoCollectorTrait
{
    /**
     * 获取基础信息
     *
     * @param float $sqlTimes SQL 总耗时（秒）
     * @return array
     */
    private function getBaseInfo($sqlTimes = 0): array
    {
        $startTime = is_float($this->startTime) && $this->startTime > 0 ? $this->startTime : microtime(true);
        $runtime = round(max(0.0, microtime(true) - $startTime), 3);
        $startMemory = $this->startMemory > 0 ? $this->startMemory : memory_get_usage();
        $reqs = $runtime > 0 ? number_format(1 / $runtime, 2) : '∞';
        $requestMethod = '-';
        $requestUrl = '-';
        $request = is_object($this->request) ? $this->request : null;
        if ($request !== null) {
            try {
                $requestMethod = $request->method();
                $requestUrl = $request->fullUrl();
            } catch (\Throwable $e) {
                // 请求对象异常时保留占位
            }
        }

        $base = [
            '请求信息' => $requestMethod . ' ' . $requestUrl,
            '运行时间' => $runtime . '秒',
            '吞吐率' => $reqs . ' req/s',
            '内存消耗' => size_format(max(0, memory_get_usage() - $startMemory)),
            '查询时间' => $sqlTimes . '秒',
        ];

        try {
            if ($request !== null) {
                $session = $request->session();
                if ($session && method_exists($session, 'getId')) {
                    $base['会话信息'] = 'SESSION_ID=' . $session->getId();
                }
            }
        } catch (\Throwable $e) {
            $base['会话信息'] = 'SESSION_ID=';
        }

        $base['PHP Version'] = PHP_VERSION;
        try {
            $base['Laravel Version'] = $this->app ? $this->app->version() : '-';
            $base['Environment'] = $this->app ? $this->app->environment() : '-';
            $base['Locale'] = $this->app ? $this->app->getLocale() : '-';
        } catch (\Throwable $e) {
            $base['Laravel Version'] = $base['Laravel Version'] ?? '-';
            $base['Environment'] = $base['Environment'] ?? '-';
            $base['Locale'] = $base['Locale'] ?? '-';
        }

        // DB 数据库连接信息
        try {
            $dbConfig = \Illuminate\Support\Facades\DB::connection()->getConfig();
            $username = (string) ($dbConfig['username'] ?? '-');

            $host = (string) ($dbConfig['host'] ?? '-');
            $database = (string) ($dbConfig['database'] ?? '-');
            $base['DB Driver'] = ($dbConfig['driver'] ?? '-') . '(' . $this->maskIP($host) . ') ' . ($dbConfig['charset'] ?? '-');
            $base['DB Connect'] = $database . '(' . $this->maskUsername($username) . ')';
        } catch (\Throwable $e) {
            $base['DB Driver'] = '-';
            $base['DB Connect'] = '-';
        }

        // 操作系统名称
        $osName = php_uname('s');
        $friendlyOsName = match (strtoupper($osName)) {
            'DARWIN' => 'macOS',
            'LINUX' => 'Linux',
            'WINDOWS NT' => 'Windows',
            default => $osName,
        };

        $base['OS'] = $friendlyOsName . ' v' . php_uname('r') . ' ' . php_uname('m');

        // 磁盘空间信息（仅非 Windows 系统）
        if (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
            try {
                $directoryPath = '/';
                $totalSpace = disk_total_space($directoryPath);
                $freeSpace = disk_free_space($directoryPath);

                if ($totalSpace && $freeSpace) {
                    $useSpace = $totalSpace - $freeSpace;
                    $usageRate = round(($useSpace / $totalSpace) * 100, 2) . '%';
                    $base['Disk Space'] = 'total:' . size_format($totalSpace) . '; used:' . size_format($useSpace) . '; free:' . size_format($freeSpace) . '; usage:' . $usageRate;
                }
            } catch (\Throwable $e) {
                // 忽略磁盘空间获取错误
            }
        }

        return $base;
    }

    /**
     * 获取会话信息
     *
     * @return array
     */
    private function getSessionInfo(): array
    {
        try {
            if (function_exists('app') && app()->bound('session')) {
                $session = app('session');
                if (is_object($session) && method_exists($session, 'all')) {
                    $data = $session->all();
                    return is_array($data) ? $data : [];
                }
            }
        } catch (\Throwable $e) {
            // 会话不可用（如 CLI / 无状态请求）时按空数组处理
        }

        return is_array($_SESSION ?? null) ? $_SESSION : [];
    }

    /**
     * 获取请求/响应信息
     *
     * @return array
     */
    private function getRequestInfo(): array
    {
        $request = is_object($this->request) ? $this->request : null;
        if ($request === null) {
            return [];
        }
        $response = is_object($this->response) ? $this->response : null;

        try {
            return [
                'path' => $request->path(),
                'status_code' => $response && method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 0,
                'format' => $request->getRequestFormat(),
                'content_type' => $response && isset($response->headers) ? ($response->headers->get('Content-Type') ?: 'text/html') : 'text/html',
                'host' => $request->host(),
                'ip' => $request->ip(),
                'request_query' => $request->query->all(),
                'request_request' => $request->request->all(),
                'request_headers' => $request->headers->all(),
                'response_headers' => $response && isset($response->headers) ? $response->headers->all() : [],
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 用户名脱敏（过短用户名不暴露原文）
     */
    private function maskUsername(string $username): string
    {
        if ($username === '' || $username === '-') {
            return '-';
        }
        $length = strlen($username);
        if ($length <= 2) {
            return '***';
        }
        if ($length <= 4) {
            return substr($username, 0, 1) . '***' . substr($username, -1);
        }

        return substr($username, 0, 2) . '***' . substr($username, -2);
    }

    /**
     * IP 地址掩码处理，隐藏中间部分
     *
     * @param  string  $ip
     * @return string
     */
    private function maskIP(string $ip): string
    {
        if (empty($ip) || strlen($ip) < 5 || $ip === 'localhost' || $ip === '127.0.0.1') {
            return $ip;
        }

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return $this->maskIPv6($ip);
            }
            return $ip;
        }

        $parts = explode('.', $ip);

        if (count($parts) !== 4) {
            return $ip;
        }

        foreach ($parts as $part) {
            if (! is_numeric($part) || (int) $part < 0 || (int) $part > 255) {
                return $ip;
            }
        }

        return $parts[0] . '.***.***.' . $parts[3];
    }

    /**
     * IPv6 地址脱敏
     *
     * @param string $ip
     * @return string
     */
    private function maskIPv6(string $ip): string
    {
        $parts = explode(':', $ip);
        if (count($parts) < 4) {
            return '****:****:****:****';
        }

        $first = array_slice($parts, 0, 2);
        $last = array_slice($parts, -2, 2);

        return implode(':', $first) . ':****:****:' . implode(':', $last);
    }
}
