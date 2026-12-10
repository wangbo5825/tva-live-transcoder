<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class LogCleaner
{
    /**
     * @return array{deleted:int,bytes:int}
     */
    public function cleanup(string $logRoot, int $keepDays = 7, int $maxBytesPerChannel = 524288000): array
    {
        $deleted = 0;
        $bytes = 0;
        $cutoff = time() - max(1, $keepDays) * 86400;
        $recentGuard = time() - 3600;

        $instances = rtrim($logRoot, '/\\') . '/instances';
        foreach (glob($instances . '/*', GLOB_ONLYDIR) ?: [] as $channelDir) {
            $files = glob($channelDir . '/*') ?: [];
            usort($files, static fn (string $a, string $b): int => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0));

            $kept = [];
            foreach ($files as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $mtime = @filemtime($file) ?: 0;
                if ($mtime < $cutoff && $mtime < $recentGuard) {
                    $size = @filesize($file) ?: 0;
                    if (@unlink($file)) {
                        $deleted++;
                        $bytes += $size;
                    }
                } else {
                    $kept[] = $file;
                }
            }

            $total = 0;
            foreach ($kept as $file) {
                $total += @filesize($file) ?: 0;
            }
            foreach ($kept as $file) {
                if ($total <= $maxBytesPerChannel) {
                    break;
                }
                $size = @filesize($file) ?: 0;
                if (@unlink($file)) {
                    $total -= $size;
                    $deleted++;
                    $bytes += $size;
                }
            }
        }

        $kernel = rtrim($logRoot, '/\\') . '/kernel';
        foreach (glob($kernel . '/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mtime = @filemtime($file) ?: 0;
            if ($mtime < $cutoff) {
                $size = @filesize($file) ?: 0;
                if (@unlink($file)) {
                    $deleted++;
                    $bytes += $size;
                }
            }
        }

        return ['deleted' => $deleted, 'bytes' => $bytes];
    }
}
