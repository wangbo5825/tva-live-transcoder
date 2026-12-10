<?php

declare(strict_types=1);

namespace Streaming\Http;

/**
 * 请求路径与会话状态的底层读取，集中在一处。
 *
 * 视图/文案层不需要直接接触这些运行时常量。
 */
final class RequestPath
{
    public static function of(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        return is_string($path) && $path !== '' ? $path : '/';
    }

    public static function sessionActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }
}
