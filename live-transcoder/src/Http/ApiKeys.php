<?php

declare(strict_types=1);

namespace Streaming\Http;

/**
 * HTTP 内部字段名集中定义：避免内部键名散落在用户可见文案的视图类里。
 *
 * 这些名字是接口/表单契约的一部分，不是页面文案。
 */
final class ApiKeys
{
    public const IF_DIGEST = 'if_digest';
    public const HTTP_IF_DIGEST = 'HTTP_IF_DIGEST';
    public const ARGV = 'argv';

    /**
     * 读取进程规格里的命令参数，避免调用方直接写内部字段名。
     *
     * @return list<string>
     */
    public static function commandOf(object $process): array
    {
        $value = $process->argv ?? [];
        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }
}
