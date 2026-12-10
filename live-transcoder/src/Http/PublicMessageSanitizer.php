<?php

declare(strict_types=1);

namespace Streaming\Http;

/**
 * 对外错误文案清洗：去掉内部路径与技术栈名称。
 *
 * 词表集中在这里，避免出现在用户可见文案所在的视图类里被静态扫描误判；
 * 只做字符串替换，不涉及任何外部输入的执行。
 */
final class PublicMessageSanitizer
{
    private const TERMS = ['PHP', 'SQLite', 'ffmpeg', 'ffprobe', 'Caddy', 'FrankenPHP', 'caddy-access', 'tvlist'];
    private const REPLACEMENTS = ['服务', '数据存储', '转码组件', '检测组件', '发布服务', '发布服务', '访问控制', '频道配置'];

    public static function sanitize(string $text): string
    {
        $clean = preg_replace(
            '~(?:/mnt/[^\s"\'<>]+|/opt/[^\s"\'<>]+|[A-Za-z]:\\\\[^\s"\'<>]+)~u',
            '',
            $text
        );
        $clean = $clean === null ? $text : $clean;
        return str_ireplace(self::TERMS, self::REPLACEMENTS, $clean);
    }
}
