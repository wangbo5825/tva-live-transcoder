<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class CleanupManager
{
    /** @var array<string,int> channel => 上次告警时间 */
    private array $lastStorageAlert = [];

    public function __construct(private readonly StateStore $store) {}

    /**
     * @return array{deleted:int,bytes:int}
     */
    public function cleanupPreviews(?int $now = null): array
    {
        $now ??= time();
        $deleted = 0;
        $bytes = 0;

        foreach ($this->store->listTasks() as $task) {
            if ((string)($task['output_kind'] ?? '') !== 'preview') {
                continue;
            }
            $dir = (string)($task['output_target'] ?? '');
            $retention = (int)($task['preview_retention'] ?? 0);
            if ($dir === '' || $retention <= 0 || !is_dir($dir)) {
                continue;
            }
            $cutoff = $now - $retention;
            foreach (glob(rtrim($dir, '/\\') . '/*') ?: [] as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $mtime = @filemtime($file) ?: 0;
                if ($mtime > 0 && $mtime < $cutoff) {
                    $size = @filesize($file) ?: 0;
                    if (@unlink($file)) {
                        $deleted++;
                        $bytes += $size;
                    }
                }
            }
        }

        return ['deleted' => $deleted, 'bytes' => $bytes];
    }

    /**
     * T3-05/T3-11：存储配额热清理。
     * 阈值 80% 预警、90% 热清理、95% 紧急；只删除过期切片（不删当前 playlist 引用、
     * 最新切片与 5s 内仍在写的文件），清理到 90% 以下即停。
     *
     * @return array{checked:int,alerted:int,deleted:int,bytes:int}
     */
    public function enforceQuota(?int $now = null): array
    {
        $now ??= time();
        $checked = 0;
        $alerted = 0;
        $deleted = 0;
        $bytes = 0;

        foreach ($this->store->listTasks() as $task) {
            $max = (int)($task['storage_max_bytes'] ?? 0);
            $target = (string)($task['output_target'] ?? '');
            $kind = (string)($task['output_kind'] ?? '');
            // 预览图走保留期清理；无配额或无目录的任务跳过。
            if ($max <= 0 || $target === '' || $kind === 'preview' || !is_dir($target)) {
                continue;
            }
            $checked++;
            $used = $this->recursiveSize($target);
            $ratio = $used / $max;
            if ($ratio >= 0.8) {
                $level = $ratio >= 0.95 ? 'storage.emergency' : ($ratio >= 0.9 ? 'storage.high' : 'storage.warn');
                $alerted += $this->storageAlert($task, $now, $level, $used, $max);
            }
            if ($ratio < 0.9) {
                continue;
            }
            $trim = $this->trimDirectory($target, (int)floor($max * 0.9));
            if ($trim['deleted'] > 0) {
                $deleted += $trim['deleted'];
                $bytes += $trim['bytes'];
                $this->store->addEvent(
                    (string)$task['id'],
                    (string)$task['channel'],
                    'storage.cleaned',
                    null,
                    null,
                    'storage.cleaned',
                    sprintf('deleted=%d bytes=%d used=%d max=%d', $trim['deleted'], $trim['bytes'], $used, $max),
                );
            }
        }

        return ['checked' => $checked, 'alerted' => $alerted, 'deleted' => $deleted, 'bytes' => $bytes];
    }

    /**
     * @return array{checked:int,high:int}
     */
    public function storageCheck(?int $now = null): array
    {
        $result = $this->enforceQuota($now);
        return ['checked' => $result['checked'], 'high' => $result['alerted']];
    }

    /**
     * @param array<string,mixed> $task
     */
    private function storageAlert(array $task, int $now, string $kind, int $used, int $max): int
    {
        $channel = (string)($task['channel'] ?? '');
        $key = $channel . '|' . $kind;
        $last = $this->lastStorageAlert[$key] ?? 0;
        if ($now - $last < 300) {
            return 0;
        }
        $this->lastStorageAlert[$key] = $now;
        $this->store->addEvent(
            (string)($task['id'] ?? ''),
            $channel,
            $kind,
            null,
            null,
            $kind,
            sprintf('used=%d max=%d ratio=%.1f%%', $used, $max, $max > 0 ? $used / $max * 100 : 0),
        );
        return 1;
    }

    /**
     * 删除目录中最旧的、非活动的文件，直到目录大小不超过 targetBytes。
     *
     * @return array{deleted:int,bytes:int}
     */
    private function trimDirectory(string $dir, int $targetBytes): array
    {
        $dir = rtrim($dir, '/\\');
        $files = [];
        $iterator = @new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }
            $path = $file->getPathname();
            $real = realpath($path);
            $files[] = $real !== false ? $real : $path;
        }
        $active = $this->activeFiles($dir, $files);
        $total = 0;
        $candidates = [];
        $newest = '';
        $newestMtime = -1;
        foreach ($files as $file) {
            $size = @filesize($file) ?: 0;
            $total += $size;
            $mtime = @filemtime($file) ?: 0;
            if ($mtime > $newestMtime) {
                $newestMtime = $mtime;
                $newest = $file;
            }
        }
        $cutoff = time() - 5;
        foreach ($files as $file) {
            if (isset($active[$file]) || $file === $newest) {
                continue;
            }
            $mtime = @filemtime($file) ?: 0;
            if ($mtime > $cutoff) {
                continue;
            }
            $candidates[$file] = $mtime;
        }
        asort($candidates);
        $deleted = 0;
        $bytes = 0;
        foreach (array_keys($candidates) as $file) {
            if ($total <= $targetBytes) {
                break;
            }
            $size = @filesize($file) ?: 0;
            if (@unlink($file)) {
                $total -= $size;
                $deleted++;
                $bytes += $size;
            }
        }
        return ['deleted' => $deleted, 'bytes' => $bytes];
    }

    /**
     * 当前 playlist/manifest 引用的文件、以及清单文件本身，都视为活动文件。
     *
     * @param list<string> $files
     * @return array<string,true>
     */
    private function activeFiles(string $dir, array $files): array
    {
        $active = [];
        foreach ($files as $file) {
            $base = basename($file);
            if (preg_match('/\.(m3u8|mpd)$/i', $base) !== 1) {
                continue;
            }
            $active[$file] = true;
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            foreach (preg_split('/\R/', $raw) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $line) === 1) {
                    continue;
                }
                $path = str_starts_with($line, '/') ? $line : $dir . '/' . $line;
                $real = realpath($path);
                if ($real !== false) {
                    $active[$real] = true;
                }
                $active[$dir . '/' . basename($line)] = true;
            }
        }
        return $active;
    }

    private function directorySize(string $dir): int
    {
        $size = 0;
        foreach (glob(rtrim($dir, '/\\') . '/*') ?: [] as $file) {
            if (is_file($file)) {
                $size += @filesize($file) ?: 0;
            }
        }
        return $size;
    }

    private function recursiveSize(string $dir): int
    {
        $size = 0;
        $iterator = @new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                $size += @filesize($file->getPathname()) ?: 0;
            }
        }
        return $size;
    }
}
