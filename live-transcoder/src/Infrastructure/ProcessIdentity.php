<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class ProcessIdentity
{
    public static function bootId(): ?string
    {
        $file = '/proc/sys/kernel/random/boot_id';
        if (!is_file($file)) {
            return null;
        }
        $value = trim((string)@file_get_contents($file));
        return $value === '' ? null : $value;
    }

    public static function startTicks(int $pid): ?int
    {
        $stat = self::stat($pid);
        return $stat['start_ticks'] ?? null;
    }

    /**
     * @return array{state:string,start_ticks:int}|null
     */
    public static function stat(int $pid): ?array
    {
        $file = '/proc/' . $pid . '/stat';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $close = strrpos($raw, ')');
        if ($close === false) {
            return null;
        }
        $rest = trim(substr($raw, $close + 2));
        $fields = preg_split('/\s+/', $rest) ?: [];
        // 字段从第 3 列（state）开始，starttime 是第 22 列 → 索引 19。
        if (count($fields) < 20) {
            return null;
        }
        return [
            'state' => (string)$fields[0],
            'start_ticks' => (int)$fields[19],
        ];
    }

    public static function alive(int $pid, ?int $startTicks, ?string $bootId): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if ($bootId !== null && self::bootId() !== null && $bootId !== self::bootId()) {
            return false;
        }
        $stat = self::stat($pid);
        if ($stat === null) {
            return false;
        }
        if (in_array($stat['state'], ['Z', 'X'], true)) {
            return false;
        }
        if ($startTicks !== null && $stat['start_ticks'] !== $startTicks) {
            return false;
        }
        return true;
    }
}
