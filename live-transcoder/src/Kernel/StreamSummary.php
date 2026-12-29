<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StorageGuard;

/**
 * T4-90：频道详情「服务基本视图」数据（切片情况 / 缓存大小 / 更新情况）。
 *
 * 全部来自真实输出目录与任务状态：缺失数据返回 null / unknown / stopped 等明确值，不编造。
 * 口径：
 * - 切片：播放列表（playlist.m3u8，旧目录回落 master.m3u8）的条目数、EXTINF 平均时长、最新序号与时间；
 * - 缓存：输出目录（不含 preview 子目录）占用字节、配额 storage.maxBytes 与占比；内存盘输出另含挂载点/总容量/可用/保护状态；
 * - 更新：最近一次更新（播放列表或最新切片的 mtime）距今，倍数 = 距今 / 实际切片时长（与质量分级一致：≥1× 偏慢、≥2× 异常、≥3× 严重点）；
 *   停止/暂停/按需待机给明确状态，不编造。
 */
final class StreamSummary
{
    public const SLOW_FACTOR = 1.0;
    public const BAD_FACTOR = 2.0;
    public const STALLED_FACTOR = 3.0;

    /**
     * 解析频道主输出目录：优先主任务行的 output_target，其次配置里第一个 hls/dash 输出的 path。
     *
     * @param array<string,mixed> $configData
     * @param array<string,mixed>|null $task
     * @return array{dir:?string,kind:?string}
     */
    public static function outputDir(array $configData, ?array $task = null): array
    {
        if (is_array($task)) {
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            $target = trim((string)($task['output_target'] ?? ''));
            if (in_array($kind, ['hls', 'dash'], true) && $target !== '') {
                return ['dir' => rtrim($target, '/\\'), 'kind' => $kind];
            }
        }
        foreach ((array)($configData['outputs'] ?? []) as $output) {
            if (!is_array($output)) {
                continue;
            }
            $type = strtolower((string)($output['type'] ?? ''));
            if (!in_array($type, ['hls', 'dash'], true)) {
                continue;
            }
            $path = trim((string)($output['path'] ?? ''));
            if ($path === '') {
                continue;
            }
            return ['dir' => rtrim($path, '/\\'), 'kind' => $type];
        }
        return ['dir' => null, 'kind' => null];
    }

    /**
     * @param array<string,mixed> $configData 频道配置数据（outputs/storage）
     * @param array<string,mixed>|null $mainTask 主任务行
     * @param string $observed 频道观测状态（RUNNING/STOPPED/PAUSED/IDLE/...）
     * @param bool $paused 是否处于内存盘保护暂停
     * @return array{status:string,slices:array<string,mixed>|null,cache:array<string,mixed>|null,update:array<string,mixed>}
     */
    public static function build(array $configData, ?array $mainTask, string $observed, bool $paused = false, ?int $now = null): array
    {
        $now ??= time();
        $observed = strtoupper($observed !== '' ? $observed : 'STOPPED');
        $resolved = self::outputDir($configData, $mainTask);
        $dir = $resolved['dir'];
        $kind = $resolved['kind'];
        $segmentTarget = self::configuredSegment($configData);
        $active = in_array($observed, ['RUNNING', 'STARTING', 'DEGRADED'], true);

        $slices = null;
        $lastUpdateAt = null;
        if ($dir !== null && is_dir($dir)) {
            $slices = $kind === 'dash' ? self::dashSlices($dir, $segmentTarget) : self::hlsSlices($dir, $segmentTarget);
            if (($slices['available'] ?? false) === true) {
                $last = max((int)($slices['playlist_updated_at'] ?? 0), (int)($slices['latest_at'] ?? 0));
                $lastUpdateAt = $last > 0 ? $last : null;
            }
        }
        $cache = $dir !== null && is_dir($dir) ? self::cacheInfo($dir, $configData, $mainTask, $paused) : null;
        $update = self::updateInfo($observed, $active, $paused, $lastUpdateAt, $slices, $now);

        return [
            'status' => $observed,
            'slices' => $slices,
            'cache' => $cache,
            'update' => $update,
        ];
    }

    /**
     * @param array<string,mixed> $configData
     */
    private static function configuredSegment(array $configData): float
    {
        foreach ((array)($configData['outputs'] ?? []) as $output) {
            if (!is_array($output)) {
                continue;
            }
            if (!in_array(strtolower((string)($output['type'] ?? '')), ['hls', 'dash'], true)) {
                continue;
            }
            $segment = (float)($output['segment'] ?? 10);
            return $segment > 0 ? $segment : 10.0;
        }
        return 10.0;
    }

    /**
     * @return array<string,mixed>
     */
    private static function hlsSlices(string $dir, float $segmentTarget): array
    {
        $playlist = $dir . '/playlist.m3u8';
        if (!is_file($playlist)) {
            $master = $dir . '/master.m3u8';
            if (is_file($master)) {
                $rawMaster = (string)@file_get_contents($master);
                if (preg_match('/#EXT-X-STREAM-INF/', $rawMaster) === 1) {
                    $playlist = '';
                    foreach (preg_split('/\R/', $rawMaster) ?: [] as $line) {
                        $line = trim($line);
                        if ($line !== '' && $line[0] !== '#') {
                            $candidate = $dir . '/' . ltrim(preg_replace('/[?#].*$/', '', $line) ?? $line, '/');
                            if (is_file($candidate)) {
                                $playlist = $candidate;
                                break;
                            }
                        }
                    }
                } else {
                    $playlist = $master;
                }
            }
        }
        $empty = [
            'available' => false, 'kind' => 'hls', 'playlist' => null, 'entries' => null,
            'target_duration' => null, 'actual_duration' => null, 'latest_seq' => null,
            'media_sequence' => null, 'latest_at' => null, 'window_seconds' => null,
            'playlist_updated_at' => null,
        ];
        if ($playlist === '' || !is_file($playlist)) {
            return $empty;
        }
        $raw = (string)@file_get_contents($playlist);
        $mediaSequence = null;
        $targetDuration = null;
        $entries = 0;
        $durations = [];
        $lastSeg = '';
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^#EXT-X-MEDIA-SEQUENCE:(\d+)/', $line, $m) === 1) {
                $mediaSequence = (int)$m[1];
                continue;
            }
            if (preg_match('/^#EXT-X-TARGETDURATION:([0-9.]+)/', $line, $m) === 1) {
                $targetDuration = (float)$m[1];
                continue;
            }
            if (preg_match('/^#EXTINF:([0-9.]+)/', $line, $m) === 1) {
                $durations[] = (float)$m[1];
                continue;
            }
            if ($line[0] === '#') {
                continue;
            }
            $entries++;
            $lastSeg = $line;
        }
        $actual = $durations !== [] ? round(array_sum($durations) / count($durations), 3) : null;
        $latestSeq = ($mediaSequence !== null && $entries > 0) ? $mediaSequence + $entries - 1 : null;
        $latestAt = null;
        if ($lastSeg !== '') {
            $clean = preg_replace('/[?#].*$/', '', $lastSeg) ?? $lastSeg;
            $segPath = str_starts_with($clean, '/') ? $clean : dirname($playlist) . '/' . $clean;
            if (is_file($segPath)) {
                $latestAt = (int)@filemtime($segPath);
            }
        }
        $playlistAt = (int)@filemtime($playlist);
        $effective = $actual ?? $targetDuration ?? $segmentTarget;
        return [
            'available' => true,
            'kind' => 'hls',
            'playlist' => basename($playlist),
            'entries' => $entries,
            'target_duration' => $targetDuration ?? $segmentTarget,
            'actual_duration' => $actual,
            'latest_seq' => $latestSeq,
            'media_sequence' => $mediaSequence,
            'latest_at' => $latestAt,
            'window_seconds' => $entries > 0 ? round($entries * ((float)$effective), 2) : null,
            'playlist_updated_at' => $playlistAt > 0 ? $playlistAt : null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function dashSlices(string $dir, float $segmentTarget): array
    {
        $manifest = $dir . '/manifest.mpd';
        $empty = [
            'available' => false, 'kind' => 'dash', 'playlist' => null, 'entries' => null,
            'target_duration' => null, 'actual_duration' => null, 'latest_seq' => null,
            'media_sequence' => null, 'latest_at' => null, 'window_seconds' => null,
            'playlist_updated_at' => null,
        ];
        if (!is_file($manifest)) {
            return $empty;
        }
        $entries = 0;
        $latestAt = 0;
        $files = [];
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, ['m4s', 'mp4'], true) || strtolower($file->getFilename()) === 'init.mp4') {
                    continue;
                }
                $files[] = $file->getPathname();
                $mtime = (int)@filemtime($file->getPathname());
                if ($mtime > $latestAt) {
                    $latestAt = $mtime;
                }
            }
        } catch (\Throwable $e) {
            $files = [];
        }
        $entries = count($files);
        $manifestAt = (int)@filemtime($manifest);
        return [
            'available' => $entries > 0,
            'kind' => 'dash',
            'playlist' => 'manifest.mpd',
            'entries' => $entries,
            'target_duration' => $segmentTarget,
            'actual_duration' => null,
            'latest_seq' => null,
            'media_sequence' => null,
            'latest_at' => $latestAt > 0 ? $latestAt : null,
            'window_seconds' => $entries > 0 ? round($entries * $segmentTarget, 2) : null,
            'playlist_updated_at' => $manifestAt > 0 ? $manifestAt : null,
        ];
    }

    /**
     * @param array<string,mixed> $configData
     * @param array<string,mixed>|null $mainTask
     * @return array<string,mixed>
     */
    private static function cacheInfo(string $dir, array $configData, ?array $mainTask, bool $paused): array
    {
        $bytes = self::dirBytes($dir);
        $quota = (int)($mainTask['storage_max_bytes'] ?? 0);
        if ($quota <= 0) {
            $quota = (int)($configData['storage']['maxBytes'] ?? 0);
        }
        $storageType = strtolower((string)($mainTask['storage_type'] ?? ($configData['storage']['type'] ?? 'disk')));
        $isMemory = $storageType === 'tmpfs' || StorageGuard::isTmpfs($dir) === true;
        $out = [
            'bytes' => $bytes,
            'quota' => $quota > 0 ? $quota : null,
            'ratio' => $quota > 0 ? round($bytes / $quota, 4) : null,
            'kind' => $isMemory ? 'memory' : 'disk',
        ];
        if ($isMemory) {
            $usage = StorageGuard::usage($dir);
            $out['mount'] = StorageGuard::mountPoint($dir);
            $out['total'] = $usage['total'] ?? null;
            $out['free'] = $usage['free'] ?? null;
            $out['used'] = $usage['used'] ?? null;
            $out['usage_ratio'] = $usage !== null ? round($usage['ratio'], 4) : null;
            $out['protection'] = $usage !== null ? StorageGuard::level($usage['ratio']) : 'unknown';
            $out['paused'] = $paused;
        }
        return $out;
    }

    /** 输出目录占用（递归，不统计 preview 子目录与符号链接）。 */
    private static function dirBytes(string $dir): int
    {
        $bytes = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->isLink()) {
                    continue;
                }
                if ($file->isDir()) {
                    if (strtolower($file->getFilename()) === 'preview') {
                        $iterator->next();
                    }
                    continue;
                }
                if ($file->isFile()) {
                    $bytes += (int)@filesize($file->getPathname());
                }
            }
        } catch (\Throwable $e) {
            return $bytes;
        }
        return $bytes;
    }

    /**
     * @param array<string,mixed>|null $slices
     * @return array{last_update_at:?int,age_ms:?int,expected_interval_ms:?int,state:string,factor:?float}
     */
    private static function updateInfo(string $observed, bool $active, bool $paused, ?int $lastUpdateAt, ?array $slices, int $now): array
    {
        $expected = null;
        if (is_array($slices)) {
            $actual = $slices['actual_duration'] ?? null;
            $target = $slices['target_duration'] ?? null;
            if ($actual !== null && (float)$actual > 0) {
                $expected = (float)$actual;
            } elseif ($target !== null && (float)$target > 0) {
                $expected = (float)$target;
            }
        }
        $out = [
            'last_update_at' => $lastUpdateAt,
            'age_ms' => $lastUpdateAt !== null ? max(0, ($now - $lastUpdateAt) * 1000) : null,
            'expected_interval_ms' => $expected !== null ? (int)round($expected * 1000) : null,
            'state' => 'unknown',
            'factor' => null,
        ];
        if ($paused || $observed === 'PAUSED') {
            $out['state'] = 'paused';
            return $out;
        }
        if ($observed === 'IDLE') {
            $out['state'] = 'idle';
            return $out;
        }
        if (!$active) {
            $out['state'] = 'stopped';
            return $out;
        }
        if ($lastUpdateAt === null || $expected === null || $expected <= 0) {
            $out['state'] = 'unknown';
            return $out;
        }
        $factor = (float)$out['age_ms'] / ($expected * 1000.0);
        $out['factor'] = round($factor, 2);
        $out['state'] = $factor >= self::STALLED_FACTOR
            ? 'stalled'
            : ($factor >= self::BAD_FACTOR ? 'bad' : ($factor >= self::SLOW_FACTOR ? 'slow' : 'normal'));
        return $out;
    }
}
