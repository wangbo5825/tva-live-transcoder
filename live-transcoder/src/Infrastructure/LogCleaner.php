<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class LogCleaner
{
    /**
     * 清理实例日志（沿用 log_keep_days / log_max_bytes_per_channel）。
     *
     * T4-77：
     *  - 最旧优先清理；运行中实例的日志绝不删除；
     *  - 最新一次完成运行与最近一次异常运行的日志在保留天数内优先保留（容量清理时跳过）；
     *  - 实例日志旁的 `<日志文件>.cmd` 随日志一起删除；
     *  - 容量上限过小、受保护日志仍超出上限时返回 overQuota + hint（不静默截断当前文件）。
     *
     * @return array{deleted:int,bytes:int,overQuota:bool,hint:string,protected:int}
     */
    public function cleanup(string $logRoot, int $keepDays = 7, int $maxBytesPerChannel = 524288000, ?StateStore $store = null): array
    {
        $deleted = 0;
        $bytes = 0;
        $overQuota = false;
        $protectedCount = 0;
        $hints = [];
        $cutoff = time() - max(1, $keepDays) * 86400;
        $recentGuard = time() - 3600;

        $running = [];
        $protectedByChannel = [];
        if ($store !== null) {
            foreach ($store->runningLogPaths() as $path) {
                $running[$this->normalizePath($path)] = true;
            }
            foreach ($store->listChannels() as $channel) {
                $name = (string)($channel['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $protectedByChannel[$name] = array_map(
                    fn (string $path): string => $this->normalizePath($path),
                    $store->protectedRunLogPaths($name)
                );
            }
        }

        $instances = rtrim($logRoot, '/\\') . '/instances';
        foreach (glob($instances . '/*', GLOB_ONLYDIR) ?: [] as $channelDir) {
            $channel = basename($channelDir);
            $protected = $protectedByChannel[$channel] ?? [];
            // 把 `<log>` 与 `<log>.cmd` 归为一组一起处理，避免只删其一。
            $files = glob($channelDir . '/*') ?: [];
            $groups = [];
            foreach ($files as $file) {
                if (!is_file($file) && !is_link($file)) {
                    continue;
                }
                $key = $file;
                if (str_ends_with($file, '.cmd')) {
                    $base = substr($file, 0, -4);
                    if (is_file($base)) {
                        $key = $base;
                    }
                }
                $groups[$key][] = $file;
            }

            $keptGroups = [];
            foreach ($groups as $key => $members) {
                $anchors = [];
                foreach ($members as $member) {
                    $anchors[] = $this->normalizePath($member);
                }
                $isRunning = false;
                foreach ($anchors as $anchor) {
                    if (isset($running[$anchor])) {
                        $isRunning = true;
                        break;
                    }
                }
                $mtime = 0;
                foreach ($members as $member) {
                    $mtime = max($mtime, (int)(@filemtime($member) ?: 0));
                }
                if (!$isRunning && $mtime < $cutoff && $mtime < $recentGuard) {
                    foreach ($members as $member) {
                        $size = (int)(@filesize($member) ?: 0);
                        if (@unlink($member)) {
                            $deleted++;
                            $bytes += $size;
                        }
                    }
                    continue;
                }
                $groupBytes = 0;
                foreach ($members as $member) {
                    $groupBytes += (int)(@filesize($member) ?: 0);
                }
                $isProtected = $isRunning || in_array($this->normalizePath($key), $protected, true);
                $keptGroups[] = [
                    'members' => $members,
                    'mtime' => $mtime,
                    'bytes' => $groupBytes,
                    'protected' => $isProtected,
                    'running' => $isRunning,
                ];
            }

            // 容量清理：最旧优先；跳过的受保护日志计入 overQuota 判断。
            $total = 0;
            foreach ($keptGroups as $group) {
                $total += $group['bytes'];
            }
            usort($keptGroups, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
            foreach ($keptGroups as $group) {
                if ($total <= $maxBytesPerChannel) {
                    break;
                }
                if ($group['protected']) {
                    continue;
                }
                foreach ($group['members'] as $member) {
                    $size = (int)(@filesize($member) ?: 0);
                    if (@unlink($member)) {
                        $total -= $size;
                        $deleted++;
                        $bytes += $size;
                    }
                }
            }
            if ($total > $maxBytesPerChannel) {
                $overQuota = true;
                $protectedCount++;
                $hints[] = $channel . ': 剩余 ' . $total . ' 字节（上限 ' . $maxBytesPerChannel . ' 字节），受保护日志不删除';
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

        return [
            'deleted' => $deleted,
            'bytes' => $bytes,
            'overQuota' => $overQuota,
            'hint' => $overQuota
                ? '每频道日志上限过小，受保护的运行中/最近完成/最近异常日志未删除；请调大 log_max_bytes_per_channel（' . implode('；', $hints) . '）'
                : '',
            'protected' => $protectedCount,
        ];
    }

    private function normalizePath(string $path): string
    {
        $real = @realpath($path);
        return $real !== false ? $real : rtrim($path, '/\\');
    }
}
