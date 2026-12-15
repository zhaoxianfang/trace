<?php

namespace zxf\Trace;

use Throwable;

/**
 * 错误目录（HTTP 状态码元数据的单一来源）
 *
 * 统一维护：状态码 → 中文标题 / 友好提示 / 表情 / 归一化 / 异常→状态码映射，
 * 避免各异常处理器（ExceptionTrait、ExceptionCodeTrait、TraceExceptionHandler、
 * CustomExceptionHandler、FallbackExceptionHandler、EmergencyRenderer、InfiniteLoopGuard）
 * 各自维护重复且不一致的映射表。
 *
 * @package zxf\Trace
 */
final class ErrorCatalog
{
    /**
     * 状态码中文标题（与 HTTP 语义对应）
     *
     * @var array<int, string>
     */
    private const TITLES = [
        400 => '请求错误', 401 => '未授权', 402 => '需要付款', 403 => '禁止访问', 404 => '页面未找到',
        405 => '方法不允许', 406 => '无法接受', 408 => '请求超时', 409 => '请求冲突', 410 => '资源已删除',
        413 => '请求实体过大', 414 => '请求 URI 过长', 415 => '不支持的媒体类型', 422 => '无法处理',
        423 => '资源已锁定', 429 => '请求过多', 431 => '请求头过大',
        500 => '服务器内部错误', 501 => '未实现', 502 => '网关错误', 503 => '服务不可用',
        504 => '网关超时', 505 => 'HTTP 版本不支持', 507 => '存储空间不足', 508 => '检测到循环',
        511 => '需要网络认证', 520 => '未知错误', 521 => 'Web 服务器宕机', 522 => '连接超时',
        523 => '源站不可达', 524 => '超时发生', 525 => 'SSL 握手失败', 526 => '无效 SSL 证书',
    ];

    /**
     * 生产环境友好提示
     *
     * @var array<int, string>
     */
    private const PUBLIC_MESSAGES = [
        400 => '请求参数错误，请检查输入',
        401 => '请先登录后再访问',
        403 => '您没有权限访问此页面',
        404 => '页面不存在或已被移除',
        405 => '请求方法不被允许',
        408 => '请求超时，请稍后重试',
        422 => '提交的数据验证失败',
        429 => '请求过于频繁，请稍后再试',
        500 => '服务器内部错误，请稍后重试',
        502 => '网关错误，请稍后重试',
        503 => '服务暂时不可用，请稍后重试',
        504 => '网关超时，请稍后重试',
        507 => '服务器存储空间不足，请稍后重试',
    ];

    /**
     * 状态码对应表情
     *
     * @var array<int, string>
     */
    private const EMOJIS = [
        400 => '🤔', 401 => '🔒', 403 => '🚫', 404 => '🤷', 405 => '🙅', 408 => '⏱️',
        422 => '📝', 429 => '🐢', 500 => '💥', 502 => '🔌', 503 => '🔧', 504 => '⏳',
    ];

    /**
     * 获取状态码标题（未知状态码统一回退"系统错误"）
     */
    public static function title(int $code): string
    {
        return self::TITLES[$code] ?? '系统错误';
    }

    /**
     * 获取生产环境友好提示
     */
    public static function publicMessage(int $code): string
    {
        return self::PUBLIC_MESSAGES[$code] ?? '系统发生错误，请稍后重试或联系管理员';
    }

    /**
     * 获取状态码表情
     */
    public static function emoji(int $code): string
    {
        return self::EMOJIS[$code] ?? '⚠️';
    }

    /**
     * 状态码归一化到 [100, 599]，非法值回退 500
     */
    public static function normalizeHttpStatus(mixed $code): int
    {
        if (is_string($code)) {
            $code = trim($code);
            $code = preg_match('/^-?\d+$/', $code) ? (int) $code : 0;
        } elseif (is_float($code)) {
            $code = is_finite($code) ? (int) $code : 0;
        } elseif (is_bool($code) || ! is_int($code)) {
            $code = 0;
        }

        return ($code >= 100 && $code <= 599) ? $code : 500;
    }

    /**
     * 根据异常解析 HTTP 状态码（单一映射，消除各处理器重复的 match 表）
     *
     * 优先级：
     * 1. Symfony HttpExceptionInterface（abort()/路由 404/405 等框架 HTTP 异常）
     * 2. Laravel 语义异常（认证/授权/模型不存在/校验失败/唯一键冲突）
     * 3. 异常 code 为合法 HTTP 状态码时采用（业务码 0/1001 等不回退为响应码）
     * 4. 其余：若 config('app.debug') 开启则用 $fallback，否则 500
     *
     * @param  Throwable  $e  异常对象
     * @param  int|null  $fallback  调试模式下的回退值（默认 500）
     */
    public static function statusForException(Throwable $e, ?int $fallback = null): int
    {
        return match (true) {
            $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                => self::normalizeHttpStatus($e->getStatusCode()),
            $e instanceof \Illuminate\Auth\AuthenticationException => 401,
            $e instanceof \Illuminate\Auth\Access\AuthorizationException => 403,
            $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException => 404,
            $e instanceof \Illuminate\Validation\ValidationException => 422,
            $e instanceof \Illuminate\Database\QueryException && str_contains($e->getMessage(), 'Duplicate entry') => 409,
            self::isValidHttpStatus($e->getCode()) => self::normalizeHttpStatus($e->getCode()),
            default => self::resolveFallbackStatus($fallback),
        };
    }

    /**
     * 调试模式下优先使用调用方提供的回退状态码，否则 500
     */
    private static function resolveFallbackStatus(?int $fallback): int
    {
        if ($fallback === null) {
            return 500;
        }

        try {
            if (function_exists('config') && config('app.debug')) {
                return self::normalizeHttpStatus($fallback);
            }
        } catch (Throwable) {
            // 配置不可用时保守返回 500
        }

        return 500;
    }

    /**
     * 判断给定值是否为合法 HTTP 状态码（100-599）
     */
    public static function isValidHttpStatus(mixed $code): bool
    {
        if (is_string($code)) {
            $code = trim($code);
            if (! preg_match('/^\d+$/', $code)) {
                return false;
            }
            $code = (int) $code;
        } elseif (is_float($code)) {
            if (! is_finite($code)) {
                return false;
            }
            $code = (int) $code;
        } elseif (! is_int($code)) {
            return false;
        }

        return $code >= 100 && $code <= 599;
    }
}
