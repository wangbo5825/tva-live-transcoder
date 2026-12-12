<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;

/**
 * T6-02 按需转码的纯逻辑（不碰 IO，便于单测）。
 *
 * 判定口径：
 * - 活动锚点 = max(最近一次请求时间, 最近一次任务启动时间)；
 * - 有请求且在 idleTimeout 内 → 活动；
 * - 刚启动 30 秒内即使没请求也保持活动（预热窗口，避免启动即被停）；
 * - 两者都不满足 → 空闲，可停到 IDLE。
 */
final class Lifecycle
{
    /** 空闲超时默认值（5m）。 */
    public const DEFAULT_IDLE_TIMEOUT = 300;

    /** 预热窗口：刚启动的 30 秒内即使无请求也不停，避免抖动。 */
    public const WARMUP_SECONDS = 30;

    public static function onDemand(ChannelConfig $config): bool
    {
        $value = $config->get('lifecycle.onDemand', 'off');
        if (is_bool($value)) {
            // 兼容 #lifecycle.onDemand true/false 的旧写法。
            return $value;
        }
        return in_array(strtolower(trim((string)$value)), ['on', 'true', 'yes', '1'], true);
    }

    public static function idleTimeoutSeconds(ChannelConfig $config): int
    {
        return self::normalizeTimeout((string)$config->get('lifecycle.idleTimeout', '5m'));
    }

    public static function normalizeTimeout(string $value): int
    {
        $seconds = self::durationToSeconds($value);
        return $seconds > 0 ? $seconds : self::DEFAULT_IDLE_TIMEOUT;
    }

    public static function durationToSeconds(string $value): int
    {
        if (preg_match('/^\s*(\d+)\s*([smhd])?\s*$/', $value, $m) !== 1) {
            return 0;
        }
        $n = (int)$m[1];
        return match ($m[2] ?? 's') {
            's' => $n,
            'm' => $n * 60,
            'h' => $n * 3600,
            'd' => $n * 86400,
            default => 0,
        };
    }

    /**
     * @return array{active:bool,reason:string,remaining:int,window:int}
     */
    public static function decide(int $lastActivityAt, int $startedAt, int $idleTimeout, int $now): array
    {
        $timeout = $idleTimeout > 0 ? $idleTimeout : self::DEFAULT_IDLE_TIMEOUT;
        $remaining = $lastActivityAt > 0 ? $lastActivityAt + $timeout - $now : 0;
        if ($lastActivityAt > 0 && $remaining > 0) {
            return ['active' => true, 'reason' => 'activity', 'remaining' => $remaining, 'window' => $timeout];
        }
        $warmup = $startedAt > 0 ? $startedAt + self::WARMUP_SECONDS - $now : 0;
        if ($warmup > 0) {
            return ['active' => true, 'reason' => 'warmup', 'remaining' => $warmup, 'window' => self::WARMUP_SECONDS];
        }
        return [
            'active' => false,
            'reason' => $lastActivityAt > 0 ? 'idle' : 'no_request',
            'remaining' => 0,
            'window' => $timeout,
        ];
    }
}
