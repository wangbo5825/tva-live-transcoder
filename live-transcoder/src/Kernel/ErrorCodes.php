<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * T4-80~T4-83：从计划/校验错误消息中提取结构化错误码。
 *
 * 约定：带业务错误码的错误消息以 "<code>: <message>" 开头（或被 "；" 拼接在消息里），
 * 解码时取第一个已知错误码作为响应 code，便于调用方/界面精确处理（如改用磁盘、列出可用 HLS 选项）。
 */
final class ErrorCodes
{
    public const KNOWN = [
        'storage.tmpfs.unavailable',
        'storage.tmpfs.insufficient',
        'storage.tmpfs.invalid',
        'preview.retention.too_long_for_tmpfs',
        'hls.flag.unsupported',
    ];

    public static function fromMessage(string $message): string
    {
        foreach (self::KNOWN as $code) {
            if (str_contains($message, $code)) {
                return $code;
            }
        }
        if (preg_match('/^([a-z][a-z0-9_.]+):\s/', $message, $m) === 1) {
            return $m[1];
        }
        return 'config.invalid';
    }
}
