<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

/**
 * T4-46 / W70：磁盘与内存文件系统（tmpfs）存储保护。
 *
 * - 使用率：disk_total_space()/disk_free_space()（底层为 statvfs 语义）；
 * - 挂载点与文件系统类型：解析 /proc/mounts（Linux）；其它平台返回 null（跳过 tmpfs 专属判断）；
 * - 阈值：80% 预警（storage.warn）、90% 清理（storage.high）、95% 保护（storage.emergency）；
 * - 准入估算：capacity = floor(总量 × 90% / 每频道配额 storage.maxBytes)；
 *   同挂载已有 tmpfs 频道数达到上限，或使用率 ≥95% 时拒绝准入。
 */
final class StorageGuard
{
    public const WARN_RATIO = 0.80;
    public const HIGH_RATIO = 0.90;
    public const EMERGENCY_RATIO = 0.95;
    /** 准入与容量估算留 10% 余量给保护清理和临时文件。 */
    public const CAPACITY_RATIO = 0.90;

    /**
     * 读取目录所在文件系统的容量与使用率（取最近的已存在祖先目录）。
     *
     * @return array{path:string,total:int,free:int,used:int,ratio:float}|null
     */
    public static function usage(string $path): ?array
    {
        $dir = self::existingAncestor($path);
        if ($dir === null) {
            return null;
        }
        $total = @disk_total_space($dir);
        $free = @disk_free_space($dir);
        if (!is_numeric($total) || !is_numeric($free) || (float)$total <= 0.0) {
            return null;
        }
        $totalBytes = (int)$total;
        $freeBytes = max(0, min($totalBytes, (int)$free));
        $used = max(0, $totalBytes - $freeBytes);
        return [
            'path' => $dir,
            'total' => $totalBytes,
            'free' => $freeBytes,
            'used' => $used,
            'ratio' => $used / $totalBytes,
        ];
    }

    /** 返回路径本身或最近的已存在祖先目录。 */
    public static function existingAncestor(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        $current = rtrim($path, '/\\');
        if ($current === '') {
            $current = DIRECTORY_SEPARATOR;
        }
        while (true) {
            if (is_dir($current)) {
                return $current;
            }
            $parent = dirname($current);
            if ($parent === $current || $parent === '.' || $parent === '') {
                return null;
            }
            $current = $parent;
        }
    }

    /**
     * 解析 /proc/mounts 找到路径所在挂载点与文件系统类型；非 Linux/不可读时返回 null。
     *
     * @return array{mount:string,fstype:string}|null
     */
    public static function mountInfo(string $path): ?array
    {
        $real = realpath($path);
        if ($real === false) {
            $ancestor = self::existingAncestor($path);
            $real = $ancestor !== null ? realpath($ancestor) : false;
        }
        if ($real === false) {
            return null;
        }
        $raw = @file_get_contents('/proc/mounts');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $best = null;
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (!is_array($parts) || count($parts) < 3) {
                continue;
            }
            $mount = self::unescape((string)$parts[1]);
            $root = rtrim($mount, '/');
            if ($root === '') {
                $root = '/';
            }
            $matches = $real === $mount || $real === $root
                || ($root !== '' && str_starts_with($real, $root . '/'));
            if ($matches && ($best === null || strlen($mount) > strlen($best['mount']))) {
                $best = ['mount' => $mount, 'fstype' => (string)$parts[2]];
            }
        }
        return $best;
    }

    /** 文件系统类型（如 tmpfs/ext4）；无法判断返回 null。 */
    public static function fsType(string $path): ?string
    {
        $info = self::mountInfo($path);
        return $info !== null ? $info['fstype'] : null;
    }

    /** 是否 tmpfs：true/false；无法判断（非 Linux）返回 null。 */
    public static function isTmpfs(string $path): ?bool
    {
        $fs = self::fsType($path);
        return $fs === null ? null : ($fs === 'tmpfs');
    }

    /** 挂载点（用于把同一内存盘的多个频道归组）；无法判断时退化为真实路径/原路径。 */
    public static function mountPoint(string $path): string
    {
        $info = self::mountInfo($path);
        if ($info !== null) {
            return $info['mount'];
        }
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        $ancestor = self::existingAncestor($path);
        return $ancestor !== null ? $ancestor : rtrim($path, '/\\');
    }

    public static function level(float $ratio): string
    {
        if ($ratio >= self::EMERGENCY_RATIO) {
            return 'emergency';
        }
        if ($ratio >= self::HIGH_RATIO) {
            return 'high';
        }
        if ($ratio >= self::WARN_RATIO) {
            return 'warn';
        }
        return 'ok';
    }

    /** 按每频道配额估算可容纳频道数：floor(总量 × 90% / 每频道配额)。 */
    public static function capacity(int $totalBytes, int $perChannelBytes): int
    {
        if ($totalBytes <= 0 || $perChannelBytes <= 0) {
            return 0;
        }
        return (int)floor($totalBytes * self::CAPACITY_RATIO / $perChannelBytes);
    }

    /**
     * 准入判定：使用率不得达到 95% 保护线；同挂载已有 tmpfs 频道数不得达到估算上限。
     *
     * @return array{ok:bool,ratio:float,capacity:int,existing:int,reason:string}
     */
    public static function admit(int $totalBytes, int $usedBytes, int $perChannelBytes, int $existingChannels): array
    {
        $ratio = $totalBytes > 0 ? $usedBytes / $totalBytes : 1.0;
        $capacity = self::capacity($totalBytes, $perChannelBytes);
        $existing = max(0, $existingChannels);
        $reason = '';
        if ($totalBytes <= 0) {
            $reason = '无法读取存储容量';
        } elseif ($perChannelBytes <= 0) {
            $reason = '未设置存储配额（storage.maxBytes 必须大于 0）';
        } elseif ($ratio >= self::EMERGENCY_RATIO) {
            $reason = sprintf('内存盘使用率 %.1f%% 已达保护阈值（95%%），拒绝准入', $ratio * 100);
        } elseif ($existing >= $capacity) {
            $reason = sprintf(
                '内存盘容量不足：按每频道配额 %s、总量 %s 估算上限 %d 个频道（90%% 可用），当前已有 %d 个 tmpfs 频道',
                self::formatBytes($perChannelBytes),
                self::formatBytes($totalBytes),
                $capacity,
                $existing
            );
        }
        return [
            'ok' => $reason === '',
            'ratio' => $ratio,
            'capacity' => $capacity,
            'existing' => $existing,
            'reason' => $reason,
        ];
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float)max(0, $bytes);
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }
        return $unit === 0 ? sprintf('%d %s', (int)$value, $units[$unit]) : sprintf('%.1f %s', $value, $units[$unit]);
    }

    private static function unescape(string $value): string
    {
        return str_replace(['\\040', '\\011', '\\012', '\\134'], [' ', "\t", "\n", '\\'], $value);
    }
}
