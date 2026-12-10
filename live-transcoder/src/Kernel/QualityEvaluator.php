<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 输出质量评估（T4-26）。
 *
 * 按输出类型选指标：
 * - hls：segment-lag = 最新切片/播放列表年龄 / 切片时长
 * - dash：manifest-lag = manifest 年龄 / 切片时长
 * - file / push：growth-lag / progress-lag = 距上次产物增长秒数 / 停滞阈值
 * - preview：artifact-lag = 最新预览图年龄 / 预览间隔
 * - process：进程状态兜底（RUNNING=0，异常给高倍数）
 *
 * 分级：factor ≥1.0 warn、≥2.0 bad、≥3.0 critical；升级连续 3 次越线可跳级，
 * 恢复逐级回落且带滞回：critical 需 <2.25、bad 需 <1.5、warn 需 <0.8，各连续 2 次；
 * 冷启动宽限 max(2×切片, 5s) 内为 unknown，不告警。
 */
final class QualityEvaluator
{
    public const LEVELS = ['ok' => 0, 'warn' => 1, 'bad' => 2, 'critical' => 3];
    public const WARN = 1.0;
    public const BAD = 2.0;
    public const CRITICAL = 3.0;
    public const RECOVER_RATIO = 0.8;
    public const ESCALATE_SAMPLES = 3;
    public const RECOVER_SAMPLES = 2;

    /**
     * @param array<string,mixed> $input
     * @return array{metric:string,value:?float,threshold:?float,factor:?float,state:string,escalated:bool,recovered:bool,high:int,low:int,grace:bool}
     */
    public static function evaluate(array $input): array
    {
        $now = (int)($input['now'] ?? time());
        $kind = strtolower((string)($input['kind'] ?? 'process'));
        $segment = max(1, (int)($input['segment_duration'] ?? 0));
        $stallTimeout = max(1, (int)($input['stall_timeout'] ?? 10));
        $startedAt = (int)($input['started_at'] ?? 0);
        $state = strtoupper((string)($input['task_state'] ?? 'RUNNING'));
        $prev = strtolower((string)($input['previous_state'] ?? 'ok'));
        if (!isset(self::LEVELS[$prev])) {
            $prev = 'ok';
        }
        $high = (int)($input['high'] ?? 0);
        $low = (int)($input['low'] ?? 0);

        $metric = self::metricFor($kind);
        $value = null;
        $threshold = null;
        $factor = null;
        $grace = false;

        $graceWindow = max(2 * $segment, 5);
        if ($startedAt > 0 && $now - $startedAt < $graceWindow) {
            $grace = true;
        }

        $artifact = $input['artifact_mtime'] ?? null;
        switch ($metric) {
            case 'segment-lag':
            case 'manifest-lag':
            case 'artifact-lag':
                if (!is_int($artifact) && !is_float($artifact)) {
                    // 还没有产物：unknown，不进入告警/恢复计数。
                    return self::result($metric, null, null, null, 'unknown', false, false, 0, 0, $grace);
                }
                $value = max(0.0, (float)($now - (int)$artifact));
                $threshold = $metric === 'artifact-lag'
                    ? max(1.0, (float)($input['preview_interval'] ?? 60))
                    : (float)$segment;
                $factor = $value / $threshold;
                break;
            case 'growth-lag':
            case 'progress-lag':
                $last = (int)($input['last_progress_at'] ?? 0);
                if ($last <= 0) {
                    return self::result($metric, null, null, null, 'unknown', false, false, 0, 0, $grace);
                }
                $value = max(0.0, (float)($now - $last));
                $threshold = (float)$stallTimeout;
                $factor = $value / $threshold;
                break;
            default: // process
                $threshold = 1.0;
                $factor = match ($state) {
                    'RUNNING' => 0.0,
                    'DEGRADED' => 2.0,
                    'BACKOFF', 'ORPHANED' => 3.0,
                    default => 4.0,
                };
                $value = $factor;
                $metric = 'process';
                break;
        }

        if ($grace) {
            return self::result($metric, $value, $threshold, $factor, 'unknown', false, false, 0, 0, true);
        }

        $candidate = self::levelFor((float)$factor);
        $current = $prev;
        $candidateRank = self::LEVELS[$candidate];
        $currentRank = self::LEVELS[$current];

        if ($candidateRank > $currentRank) {
            // 升级允许跳级（ok 可直接到 critical）：故障升级要快，连续 3 次越线即采用候选等级。
            $high++;
            $low = 0;
            if ($high >= self::ESCALATE_SAMPLES) {
                return self::result($metric, $value, $threshold, $factor, $candidate, true, false, 0, 0, false);
            }
            // 连续越线但还没升级：保持当前等级，继续累计。
            return self::result($metric, $value, $threshold, $factor, $current, false, false, $high, $low, false);
        }

        if ($candidateRank < $currentRank) {
            // 逐级回落且带滞回（T4-54）：只有 factor 低于当前等级的降级边界才计一次低值，
            // 连续 2 次才降一级；边界内的小抖动保持在当前等级，避免告警风暴。
            $bound = self::lowerBoundFor($current);
            if ((float)$factor < $bound) {
                $low++;
                $high = 0;
                if ($low >= self::RECOVER_SAMPLES) {
                    $nextRank = max(0, $currentRank - 1);
                    $next = array_search($nextRank, self::LEVELS, true);
                    return self::result(
                        $metric,
                        $value,
                        $threshold,
                        $factor,
                        is_string($next) ? $next : 'ok',
                        false,
                        true,
                        0,
                        0,
                        false
                    );
                }
                return self::result($metric, $value, $threshold, $factor, $current, false, false, $high, $low, false);
            }
            // 低于原始分级阈值但未越过滞回边界：按当前等级稳定处理，清零计数。
            return self::result($metric, $value, $threshold, $factor, $current, false, false, 0, 0, false);
        }

        return self::result($metric, $value, $threshold, $factor, $current, false, false, 0, 0, false);
    }

    /**
     * 当前等级允许降级的 factor 上限（低于它才开始累计低值）：
     * critical < 3.0×0.75=2.25、bad < 2.0×0.75=1.5、warn < 1.0×0.8=0.8。
     */
    public static function lowerBoundFor(string $level): float
    {
        return match ($level) {
            'critical' => self::CRITICAL * 0.75,
            'bad' => self::BAD * 0.75,
            'warn' => self::WARN * self::RECOVER_RATIO,
            default => 0.0,
        };
    }

    public static function metricFor(string $kind): string
    {
        return match ($kind) {
            'hls' => 'segment-lag',
            'dash' => 'manifest-lag',
            'file' => 'growth-lag',
            'push', 'rtmp', 'flv', 'srt', 'udp' => 'progress-lag',
            'preview' => 'artifact-lag',
            default => 'process',
        };
    }

    public static function levelFor(float $factor): string
    {
        if ($factor >= self::CRITICAL) {
            return 'critical';
        }
        if ($factor >= self::BAD) {
            return 'bad';
        }
        if ($factor >= self::WARN) {
            return 'warn';
        }
        return 'ok';
    }

    /**
     * @return array{metric:string,value:?float,threshold:?float,factor:?float,state:string,escalated:bool,recovered:bool,high:int,low:int,grace:bool}
     */
    private static function result(
        string $metric,
        ?float $value,
        ?float $threshold,
        ?float $factor,
        string $state,
        bool $escalated,
        bool $recovered,
        int $high,
        int $low,
        bool $grace,
    ): array {
        return [
            'metric' => $metric,
            'value' => $value,
            'threshold' => $threshold,
            'factor' => $factor === null ? null : round($factor, 2),
            'state' => $state,
            'escalated' => $escalated,
            'recovered' => $recovered,
            'high' => $high,
            'low' => $low,
            'grace' => $grace,
        ];
    }
}
