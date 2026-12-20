<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\ProcessIdentity;

/**
 * 孤儿进程回收（T3-04）：本安装目录下未被任务表跟踪的转码进程，身份校验后终止。
 *
 * 安全边界：
 * - 只处理带本安装路径标记的进程（OrphanScanner 规则），不碰其他租户/系统进程；
 * - 终止前用 (pid, start_ticks, boot_id) 三元组复核，PID 复用不会误杀；
 * - 永不处理 pid<=1、自身与任务表内 pid；仅 Linux。
 */
final class OrphanReclaimer
{
    /** @var callable(int,int):bool */
    private static $signal = null;

    /**
     * @param list<int> $trackedPids
     * @param callable(string,list<int>,int):list<array{pid:int,cmd:string}>|null $scan 测试注入
     * @param list<string> $allowedPrograms 额外允许的转码可执行路径（如配置的 ffmpeg）
     * @return list<array{pid:int,cmd:string,channel:string,killed:bool}>
     */
    public static function reclaim(string $root, array $trackedPids, int $selfPid, ?callable $scan = null, array $allowedPrograms = []): array
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            return [];
        }
        $root = rtrim($root, '/\\');
        if ($root === '') {
            return [];
        }
        $orphans = $scan !== null
            ? $scan($root, $trackedPids, $selfPid)
            : OrphanScanner::scan($root, $trackedPids, $selfPid);
        $tracked = [];
        foreach ($trackedPids as $pid) {
            $tracked[(int)$pid] = true;
        }
        $reclaimed = [];
        foreach ($orphans as $orphan) {
            $pid = (int)($orphan['pid'] ?? 0);
            if ($pid <= 1 || $pid === $selfPid || isset($tracked[$pid])) {
                continue;
            }
            $cmd = (string)($orphan['cmd'] ?? '');
            // R3：只回收真正的转码子进程；控制面辅助进程（tva-publish-finalize 等）即使带 media 路径也跳过。
            if (OrphanScanner::isControlHelperCommand($cmd) || !OrphanScanner::isTranscodeOrphan($orphan, $allowedPrograms)) {
                continue;
            }
            $ticks = ProcessIdentity::startTicks($pid);
            $boot = ProcessIdentity::bootId();
            $killed = self::terminate($pid, $ticks, $boot);
            $reclaimed[] = [
                'pid' => $pid,
                'cmd' => $cmd,
                'channel' => self::channelFromCmd($cmd, $root),
                'killed' => $killed,
            ];
        }
        return $reclaimed;
    }

    /** 测试注入：fn(int $pid, int $signal): bool */
    public static function setSignaler(?callable $signal): void
    {
        self::$signal = $signal;
    }

    private static function terminate(int $pid, ?int $startTicks, ?string $bootId): bool
    {
        if (!ProcessIdentity::alive($pid, $startTicks, $bootId)) {
            return false;
        }
        self::send($pid, 15);
        for ($i = 0; $i < 20; $i++) {
            usleep(100000);
            if (!ProcessIdentity::alive($pid, $startTicks, $bootId)) {
                return true;
            }
        }
        self::send($pid, 9);
        usleep(200000);
        return !ProcessIdentity::alive($pid, $startTicks, $bootId);
    }

    private static function send(int $pid, int $signal): bool
    {
        if (self::$signal !== null) {
            return (bool)(self::$signal)($pid, $signal);
        }
        $proc = @proc_open(
            ['kill', '-' . $signal, (string)$pid],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            return false;
        }
        return proc_close($proc) === 0;
    }

    private static function channelFromCmd(string $cmd, string $root): string
    {
        $marker = $root . '/var/media/';
        $pos = strpos($cmd, $marker);
        if ($pos === false) {
            return 'system';
        }
        $rest = substr($cmd, $pos + strlen($marker));
        $parts = explode('/', $rest);
        return count($parts) >= 2 && $parts[1] !== '' ? $parts[1] : 'system';
    }
}
