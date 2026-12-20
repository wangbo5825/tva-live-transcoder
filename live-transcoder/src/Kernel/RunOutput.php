<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * T4-77：运行输出（完整命令 / 完整输出 / 退出原因）的数据格式化与脱敏。
 *
 * 与故障快照共用同一套脱敏规则（IncidentRecorder::sanitize）：
 * `scheme://user:pass@host` → `scheme://***:***@host`，token/password/secret 等键值掩码。
 * 掩码后保留参数结构；磁盘上的原始实例日志不改写，接口、`.cmd` 与下载统一输出脱敏结果。
 */
final class RunOutput
{
    /**
     * 通用文本脱敏（页面展示等只读场景）：与 argv / 日志 / 快照共用同一套规则
     * （IncidentRecorder::sanitize），避免出现第二套脱敏口径。
     */
    public static function sanitizeText(string $text): string
    {
        return IncidentRecorder::sanitize($text);
    }

    /**
     * @param list<string> $argv
     * @return list<string>
     */
    public static function sanitizeArgv(array $argv): array
    {
        $out = [];
        foreach ($argv as $arg) {
            $out[] = IncidentRecorder::sanitize((string)$arg);
        }
        return $out;
    }

    /**
     * 脱敏后的整行命令文本（每个参数单独掩码后做 shell 转义，可直接复制执行）。
     *
     * @param list<string> $argv
     */
    public static function commandLine(array $argv): string
    {
        $parts = [];
        foreach (self::sanitizeArgv($argv) as $arg) {
            $parts[] = escapeshellarg($arg);
        }
        return implode(' ', $parts);
    }

    /**
     * 机器可读的退出原因码：planned_stop / completed / exit_code / signal / unknown。
     */
    public static function exitReason(?int $exitCode, ?int $exitSignal, string $state): string
    {
        if (strtoupper($state) === 'STOPPED') {
            return 'planned_stop';
        }
        if ($exitSignal !== null && $exitSignal > 0) {
            return 'signal';
        }
        if ($exitCode !== null) {
            return $exitCode === 0 ? 'completed' : 'exit_code';
        }
        return 'unknown';
    }

    /**
     * 面向人的一句话退出说明（诊断视图用）。无记录时明确「无具体原因记录」。
     */
    public static function exitReasonText(string $reason, ?int $exitCode, ?int $exitSignal): string
    {
        return match ($reason) {
            'planned_stop' => '计划内停止',
            'completed' => '进程正常结束（退出码 0）',
            'exit_code' => '进程以退出码 ' . (string)($exitCode ?? '?') . ' 退出',
            'signal' => '进程被信号 ' . (string)($exitSignal ?? '?')
                . (($exitSignal !== null && $exitSignal > 0) ? '（' . self::signalName($exitSignal) . '）' : '') . '终止',
            'health' => '健康检查失败触发重启',
            'spawn' => '进程启动失败',
            default => '无具体原因记录',
        };
    }

    /**
     * 是否异常退出：非计划停止，且不是「退出码 0 / 无信号」的正常结束。
     *
     * @param array<string,mixed> $run
     */
    public static function isAbnormalRun(array $run): bool
    {
        if (strtoupper((string)($run['state'] ?? '')) !== 'EXITED') {
            return false;
        }
        $code = $run['exit_code'] ?? null;
        $signal = $run['exit_signal'] ?? null;
        if ($signal !== null && (int)$signal > 0) {
            return true;
        }
        if ($code !== null && (int)$code === 0) {
            return false;
        }
        // 非 0 退出码，或 EXITED 却没有任何退出码/信号记录：异常（无具体原因记录）。
        return true;
    }

    public static function signalName(int $signal): string
    {
        return match ($signal) {
            1 => 'SIGHUP',
            2 => 'SIGINT',
            3 => 'SIGQUIT',
            4 => 'SIGILL',
            6 => 'SIGABRT',
            9 => 'SIGKILL',
            11 => 'SIGSEGV',
            13 => 'SIGPIPE',
            14 => 'SIGALRM',
            15 => 'SIGTERM',
            default => 'signal ' . $signal,
        };
    }

    /**
     * 流式统计总行数（按块读取，不整文件载入内存）。不可读返回 null。
     */
    public static function countLines(string $path): ?int
    {
        if ($path === '' || !is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            return null;
        }
        $lines = 0;
        $last = '';
        while (!feof($handle)) {
            $chunk = fread($handle, 1048576);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $lines += substr_count($chunk, "\n");
            $last = $chunk;
        }
        fclose($handle);
        // 末尾无换行的最后一行也计入。
        if ($last !== '' && !str_ends_with($last, "\n")) {
            $lines++;
        }
        return $lines;
    }
}
