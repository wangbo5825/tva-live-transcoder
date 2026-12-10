<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class CleanupManager
{
    /** @var array<string,int> */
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
     * @return array{checked:int,high:int}
     */
    public function storageCheck(?int $now = null): array
    {
        $now ??= time();
        $checked = 0;
        $high = 0;

        foreach ($this->store->listTasks() as $task) {
            $max = (int)($task['storage_max_bytes'] ?? 0);
            $target = (string)($task['output_target'] ?? '');
            if ($max <= 0 || $target === '' || !is_dir($target)) {
                continue;
            }
            $checked++;
            $used = $this->directorySize($target);
            if ($used <= $max) {
                continue;
            }

            $channel = (string)$task['channel'];
            $high++;
            $last = $this->lastStorageAlert[$channel] ?? 0;
            if ($now - $last >= 300) {
                $this->lastStorageAlert[$channel] = $now;
                $this->store->addEvent(
                    (string)$task['id'],
                    $channel,
                    'storage.high',
                    null,
                    null,
                    'storage.high',
                    sprintf('used=%d max=%d', $used, $max),
                );
            }
        }

        return ['checked' => $checked, 'high' => $high];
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
}
