<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 孤儿进程检测（T4-19 诊断）：本安装目录下已不被任务表跟踪的转码进程。
 *
 * 只统计带本安装路径标记的进程（transcoderd / 媒体输出 / 实例日志），避免把
 * Web 服务进程也算进去；仅 Linux（/proc）可用，其他平台返回空列表。
 */
final class OrphanScanner
{
    private const MARKERS = ['/bin/transcoderd', '/var/media/', '/var/log/instances'];

    /**
     * @param list<int> $trackedPids 任务表里记录的 pid（存活与否由调用方决定）
     * @return list<array{pid:int,cmd:string}>
     */
    public static function scan(string $root, array $trackedPids, int $selfPid, string $procRoot = '/proc'): array
    {
        $root = rtrim($root, '/\\');
        if ($root === '' || !is_dir($procRoot)) {
            return [];
        }
        $tracked = [];
        foreach ($trackedPids as $pid) {
            $tracked[(int)$pid] = true;
        }
        $tracked[$selfPid] = true;

        $orphans = [];
        foreach (glob($procRoot . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
            $pid = (int)basename($dir);
            if ($pid <= 0 || isset($tracked[$pid])) {
                continue;
            }
            $raw = @file_get_contents($dir . '/cmdline');
            if ($raw === false || $raw === '') {
                continue;
            }
            $cmd = trim(str_replace("\0", ' ', $raw));
            if ($cmd === '' || !str_contains($cmd, $root)) {
                continue;
            }
            $marked = false;
            foreach (self::MARKERS as $marker) {
                if (str_contains($cmd, $root . $marker)) {
                    $marked = true;
                    break;
                }
            }
            if (!$marked) {
                continue;
            }
            $orphans[] = ['pid' => $pid, 'cmd' => mb_substr($cmd, 0, 300)];
        }
        return $orphans;
    }
}
