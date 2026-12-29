<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

use Streaming\Contract\ProcessSpec;
use Streaming\Contract\StopPolicy;

final class ProcessBackend
{
    public function __construct(
        private readonly string $logRoot,
        private readonly string $mediaRoot,
    ) {}

    public function spawn(ProcessSpec $spec, string $channel): ProcessHandle
    {
        if (!\Streaming\Kernel\ChannelName::isValid($channel)) {
            throw new \RuntimeException("频道名不合法（不能用于实例日志目录）: {$channel}");
        }
        $this->prepare($spec);

        $logDir = rtrim($this->logRoot, '/\\') . DIRECTORY_SEPARATOR . 'instances' . DIRECTORY_SEPARATOR . $channel;
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0700, true);
        }
        $logPath = $logDir . DIRECTORY_SEPARATOR . $spec->role . '.' . date('YmdHis') . '.' . getmypid() . '.log';
        // T4-77：同目录写脱敏后的完整命令文本 `<日志文件>.cmd`（0600，随日志一起清理）。
        $this->writeCommandFile($logPath, $spec->argv);

        $argv = $spec->argv;
        if ($this->canSetsid() && ($argv[0] ?? '') !== 'setsid') {
            array_unshift($argv, 'setsid');
        }

        $descriptors = [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $logPath, 'a'],
            2 => ['file', $logPath, 'a'],
        ];

        $process = @proc_open(
            $argv,
            $descriptors,
            $pipes,
            $spec->cwd,
            $spec->env === [] ? null : $spec->env,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException("无法启动进程: {$spec->role}");
        }

        $status = proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        if ($pid <= 0) {
            @proc_close($process);
            throw new \RuntimeException("进程启动后未获得 PID: {$spec->role}");
        }

        $startTicks = ProcessIdentity::startTicks($pid);
        $bootId = ProcessIdentity::bootId();

        return new ProcessHandle(
            resource: $process,
            pid: $pid,
            pgid: $pid,
            startTicks: $startTicks,
            bootId: $bootId,
            logPath: $logPath,
            role: $spec->role,
            channel: $channel,
        );
    }

    /**
     * 停止进程组；返回是否确认已终止（2026-12-24：超时/无权限仍有存活进程时返回 false，
     * 不关闭句柄，供调用方保留任务 PID 与句柄以便重试/核对）。
     */
    public function stop(ProcessHandle $handle, StopPolicy $policy): bool
    {
        if (!$handle->isAlive()) {
            $handle->close();
            return true;
        }

        $this->signal($handle, $policy->signal);
        $deadline = microtime(true) + ($policy->graceMs / 1000);
        while (microtime(true) < $deadline) {
            if (!$handle->isAlive()) {
                $handle->close();
                return true;
            }
            usleep(100000);
        }

        $this->signal($handle, $policy->killSignal);
        $deadline = microtime(true) + ($policy->killGraceMs / 1000);
        while (microtime(true) < $deadline) {
            if (!$handle->isAlive()) {
                break;
            }
            usleep(100000);
        }
        $dead = !$handle->isAlive();
        if ($dead) {
            $handle->close();
        }
        return $dead;
    }

    private function signal(ProcessHandle $handle, int $signal): void
    {
        if (function_exists('posix_kill')) {
            @posix_kill(-$handle->pgid, $signal);
            @posix_kill($handle->pid, $signal);
            return;
        }
        @proc_terminate($handle->resource, $signal);
    }

    /**
     * T4-77：写 `<日志文件>.cmd` 侧写命令文本（脱敏；每个参数掩码后做 shell 转义）。
     *
     * @param list<string> $argv
     */
    private function writeCommandFile(string $logPath, array $argv): void
    {
        $text = \Streaming\Kernel\RunOutput::commandLine($argv) . "\n";
        $cmdPath = $logPath . '.cmd';
        if (@file_put_contents($cmdPath, $text) !== false) {
            @chmod($cmdPath, 0600);
        }
    }

    private function prepare(ProcessSpec $spec): void
    {
        foreach ($spec->prepare as $step) {
            $kind = $step['kind'] ?? '';
            $target = $step['target'] ?? '';
            if ($kind === 'mkdir' && $target !== '' && !is_dir($target)) {
                @mkdir($target, 0755, true);
            }
            // 兼容别名：master.m3u8 → playlist.m3u8（单码率），旧链接不 404。
            // target 是相对同目录的文件名，link 是绝对路径；旧实现留下的真实文件会被替换。
            if ($kind === 'alias' && $target !== '') {
                $link = (string)($step['link'] ?? '');
                if ($link === '') {
                    continue;
                }
                $parent = dirname($link);
                if ($parent !== '' && !is_dir($parent)) {
                    @mkdir($parent, 0755, true);
                }
                if (is_link($link) || is_file($link)) {
                    @unlink($link);
                }
                // 不支持符号链接的环境（如 Windows）只跳过，不写副本：副本会停在创建时的状态，比没有更误导。
                @symlink($target, $link);
            }
        }
    }

    private function canSetsid(): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return false;
        }
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return true;
            }
        }
        return false;
    }
}
