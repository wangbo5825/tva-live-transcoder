<?php

declare(strict_types=1);

namespace Streaming\Contract;

final class PreflightCheck
{
    public function __construct(
        public readonly string $check,
        public readonly string $target,
        public readonly bool $fatal = true,
        public readonly string $message = '',
    ) {}
}

final class HealthProbe
{
    public function __construct(
        public readonly string $kind,
        public readonly int $intervalMs,
        public readonly int $timeoutMs,
        public readonly int $failureThreshold = 3,
        public readonly array $args = [],
    ) {}
}

final class RestartPolicy
{
    public function __construct(
        public readonly string $mode = 'on-failure',
        public readonly int $initialDelayMs = 1000,
        public readonly int $maxDelayMs = 60000,
        public readonly int $maxAttempts = 5,
        public readonly int $windowMs = 600000,
        public readonly int $circuitOpenMs = 900000,
    ) {}
}

final class StopPolicy
{
    public function __construct(
        public readonly int $signal = 15,
        public readonly int $graceMs = 5000,
        public readonly int $killSignal = 9,
        public readonly int $killGraceMs = 2000,
    ) {}
}

final class ResourceLimits
{
    public function __construct(
        public readonly ?int $cpuWeight = null,
        public readonly ?int $memoryBytes = null,
        public readonly ?int $maxProcesses = null,
        public readonly ?int $nice = null,
        public readonly int $priority = 50,
    ) {}
}

final class LogPolicy
{
    public function __construct(
        public readonly int $rotateBytes = 52428800,
        public readonly int $keepFiles = 8,
        public readonly bool $compress = true,
        public readonly int $keepDays = 7,
    ) {}
}

final class ProcessSpec
{
    /**
     * @param list<string> $argv
     * @param list<array{kind:string,target?:string,link?:string,source?:string}> $prepare
     * @param list<HealthProbe> $health
     * @param list<array{kind:string,target:string}> $outputs
     * @param list<string> $dependsOn
     * @param array<string,string> $labels
     */
    public function __construct(
        public readonly string $role,
        public readonly string $binary,
        public readonly array $argv,
        public readonly ?string $cwd = null,
        public readonly array $env = [],
        public readonly array $prepare = [],
        public readonly array $health = [],
        public readonly RestartPolicy $restart = new RestartPolicy(),
        public readonly StopPolicy $stop = new StopPolicy(),
        public readonly ResourceLimits $resources = new ResourceLimits(),
        public readonly LogPolicy $log = new LogPolicy(),
        public readonly array $outputs = [],
        public readonly ?string $singletonKey = null,
        public readonly array $dependsOn = [],
        public readonly array $labels = [],
    ) {}
}

final class TaskPlan
{
    /**
     * @param list<ProcessSpec> $processes
     * @param list<array{kind:string,target:string}> $cleanup
     * @param list<PreflightCheck> $preflight
     * @param array<string,mixed> $meta
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $processes,
        public readonly array $cleanup = [],
        public readonly array $preflight = [],
        public readonly array $meta = [],
    ) {}

    public function warnings(): array
    {
        return is_array($this->meta['warnings'] ?? null) ? $this->meta['warnings'] : [];
    }

    public function todos(): array
    {
        return is_array($this->meta['todos'] ?? null) ? $this->meta['todos'] : [];
    }
}

final class ChannelConfig
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $path,
        public readonly string $raw,
        public readonly array $data,
        public readonly string $digest,
    ) {}

    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public function enabled(): bool
    {
        return (bool)($this->data['enabled'] ?? false);
    }
}

final class RuntimeContext
{
    /** ffmpeg 转码日志级别白名单（运行设置 log_ffmpeg_level）。 */
    public const FFMPEG_LOG_LEVELS = ['error', 'warning', 'info', 'verbose', 'debug'];
    public const DEFAULT_FFMPEG_LOG_LEVEL = 'warning';

    /**
     * @param array<string,string> $paths
     */
    public function __construct(
        public readonly string $root,
        public readonly array $paths,
        public readonly string $ffmpeg,
        public readonly string $ffprobe,
        public readonly ?\Streaming\Kernel\CapabilityIndex $capabilities = null,
        public readonly string $logFfmpegLevel = self::DEFAULT_FFMPEG_LOG_LEVEL,
        /** 子系统自身的 PHP 解释器（批处理脚本如 bin/tva-sprite 用；空表示未知）。 */
        public readonly string $php = '',
        /** T4-80~T4-82：全局 storage 配置（tmpfs.serviceRoot/preferMount、memorySweepSeconds/memoryHotInterval）。 */
        public readonly array $storage = [],
    ) {}
}

final class PluginManifest
{
    /**
     * @param list<string> $taskKinds
     * @param list<string> $inputs
     * @param list<string> $outputs
     * @param list<string> $videoCodecs
     * @param list<string> $audioCodecs
     * @param list<string> $containers
     * @param list<string> $hwaccel
     * @param list<string> $features
     * @param list<array{name:string,binary?:string,minVersion?:string,optional?:bool}> $requires
     */
    public function __construct(
        public readonly string $key,
        public readonly string $displayName,
        public readonly string $version,
        public readonly string $description,
        public readonly array $taskKinds,
        public readonly array $inputs,
        public readonly array $outputs,
        public readonly array $videoCodecs,
        public readonly array $audioCodecs,
        public readonly array $containers,
        public readonly array $hwaccel,
        public readonly array $features,
        public readonly array $requires = [],
        public readonly array $ui = [],
    ) {}
}
