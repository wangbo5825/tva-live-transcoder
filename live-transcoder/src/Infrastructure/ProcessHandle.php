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

    public function isAlive(): bool
    {
        if (is_resource($this->resource)) {
            $status = proc_get_status($this->resource);
            if (is_array($status) && isset($status['running']) && !$status['running']) {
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
        if (!is_resource($this->resource)) {
            return ['exit_code' => null, 'exit_signal' => null];
        }
        $status = proc_get_status($this->resource);
        if (!is_array($status) || $status['running']) {
            return ['exit_code' => null, 'exit_signal' => null];
        }
        return [
            'exit_code' => isset($status['exitcode']) && $status['exitcode'] >= 0 ? (int)$status['exitcode'] : null,
            'exit_signal' => isset($status['termsig']) && $status['termsig'] > 0 ? (int)$status['termsig'] : null,
        ];
    }

    public function close(): void
    {
        if (is_resource($this->resource)) {
            @proc_close($this->resource);
        }
    }
}
