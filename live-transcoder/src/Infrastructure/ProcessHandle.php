<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class ProcessHandle
{
    public function __construct(
        public readonly mixed $resource,
        public readonly int $pid,
        public readonly int $pgid,
        public readonly ?int $startTicks,
        public readonly ?string $bootId,
        public readonly string $logPath,
        public readonly string $role,
        public readonly string $channel,
    ) {}

    /**
     * T4-77：proc_get_status 只在进程退出后的首次调用返回真实退出码/信号，后续调用 termsig 变 0。
     * 判活（isAlive）先看到退出时必须把状态缓存下来，供 handleExit 写入 task_runs（kill -9 记录信号 9）。
     *
     * @var array{exit_code:?int,exit_signal:?int}|null
     */
    private ?array $exitCache = null;

    public function isAlive(): bool
    {
        if (is_resource($this->resource)) {
            if ($this->exitCache !== null) {
                return false;
            }
            $status = proc_get_status($this->resource);
            if (is_array($status) && isset($status['running']) && !$status['running']) {
                $this->captureExit($status);
                return false;
            }
        }
        return ProcessIdentity::alive($this->pid, $this->startTicks, $this->bootId);
    }

    /**
     * @return array{exit_code:?int,exit_signal:?int}
     */
    public function exitStatus(): array
    {
        if ($this->exitCache !== null) {
            return $this->exitCache;
        }
        if (!is_resource($this->resource)) {
            return ['exit_code' => null, 'exit_signal' => null];
        }
        $status = proc_get_status($this->resource);
        if (!is_array($status) || $status['running']) {
            return ['exit_code' => null, 'exit_signal' => null];
        }
        $this->captureExit($status);
        return $this->exitCache ?? ['exit_code' => null, 'exit_signal' => null];
    }

    /**
     * @param array<string,mixed> $status
     */
    private function captureExit(array $status): void
    {
        $this->exitCache = [
            'exit_code' => isset($status['exitcode']) && (int)$status['exitcode'] >= 0 ? (int)$status['exitcode'] : null,
            'exit_signal' => isset($status['termsig']) && (int)$status['termsig'] > 0 ? (int)$status['termsig'] : null,
        ];
    }

    public function close(): void
    {
        if (is_resource($this->resource)) {
            @proc_close($this->resource);
        }
    }
}
