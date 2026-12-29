<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 频道名统一规则（2026-12-24）：仅允许字母、数字、点、下划线、短横线，
 * 以字母或数字开头，最长 128 字符；不支持中文、空格及其他符号。
 * 频道名会用于 tvlist 文件名、归档名、实例日志目录与页面路由，所有路径/文件读取先过这里。
 */
final class ChannelName
{
    public const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

    /** @var array<string,bool> 非法文件名只记一次错误，避免对账周期刷日志。 */
    private static array $warned = [];

    public static function isValid(string $name): bool
    {
        return $name !== '' && preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * 列出目录下频道名合法的 tvlist 文件；非法文件名不加载、不返回，并写一次明确错误日志。
     *
     * @return list<string>
     */
    public static function tvlistFiles(string $dir): array
    {
        $dir = rtrim($dir, '/\\');
        if ($dir === '') {
            return [];
        }
        $files = [];
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.tvlist') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = basename($file, '.tvlist');
            if (!self::isValid($name)) {
                if (!isset(self::$warned[$file])) {
                    self::$warned[$file] = true;
                    error_log('[tvlist] 跳过非法频道名文件（仅允许字母、数字、点、下划线、短横线，以字母或数字开头，最长 128 字符）: ' . basename($file));
                }
                continue;
            }
            $files[] = $file;
        }
        return $files;
    }
}
