<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * 基于状态库现算告警，不新增表也不持久化。
 *
 * 规则：
 * - daemon.offline    控制面租约缺失或过期（critical）
 * - channel.failed    频道 FAILED / QUARANTINED（critical）
 * - channel.degraded  频道 DEGRADED（warning）
 * - channel.stall     非降级频道最新健康采样 stall 超过阈值（warning）
 * - quality.failed    最近一次质量检查失败（warning）
 */
final class AlertEvaluator
{
    public function __construct(
        private readonly StateStore $store,
        private readonly array $config = [],
    ) {}

    /**
     * @return list<array{level:string,rule:string,target:string,message:string,since:?int}>
     */
    public function evaluate(?int $now = null): array
    {
        $now ??= time();
        $alerts = [];

        $lease = $this->store->leaseInfo();
        $online = is_array($lease) && (int)($lease['expires_at'] ?? 0) > $now;
        if (!$online) {
            $alerts[] = [
                'level' => 'critical',
                'rule' => 'daemon.offline',
                'target' => 'system',
                'message' => is_array($lease)
                    ? 'transcoderd 租约已过期，控制面离线'
                    : 'transcoderd 未运行（无租约）',
                'since' => is_array($lease) ? (int)($lease['expires_at'] ?? 0) : null,
            ];
        }

        $stallWindow = max(60, (int)($this->config['alerts']['health_window_seconds'] ?? 300));
        $qualityWindow = max(0, (int)($this->config['alerts']['quality_window_seconds'] ?? 3600));
        $defaultStall = max(1, (int)($this->config['alerts']['stall_seconds'] ?? 30));

        foreach ($this->store->listChannels() as $row) {
            $name = (string)$row['name'];
            if (!$this->hasConfig($name)) {
                continue;
            }
            $state = strtoupper((string)($row['observed_state'] ?? ''));
            $since = (int)($row['updated_at'] ?? 0) ?: null;

            if (in_array($state, ['FAILED', 'QUARANTINED'], true)) {
                $alerts[] = [
                    'level' => 'critical',
                    'rule' => 'channel.failed',
                    'target' => $name,
                    'message' => '频道处于 ' . $state . ' 状态',
                    'since' => $since,
                ];
            } elseif ($state === 'DEGRADED') {
                $alerts[] = [
                    'level' => 'warning',
                    'rule' => 'channel.degraded',
                    'target' => $name,
                    'message' => '频道输出停滞，已判定降级',
                    'since' => $since,
                ];
            } elseif ($state === 'IDLE') {
                // T6-02：按需待机是正常状态，没有进程就不该按“输出停滞”告警。
                continue;
            } else {
                $latest = $this->store->latestHealth($name);
                if ($latest !== null && (int)($latest['at'] ?? 0) >= $now - $stallWindow) {
                    $threshold = $this->stallThresholdSeconds($name, $defaultStall);
                    $stallMs = (int)($latest['stall_ms'] ?? 0);
                    if ($stallMs >= $threshold * 1000) {
                        $alerts[] = [
                            'level' => 'warning',
                            'rule' => 'channel.stall',
                            'target' => $name,
                            'message' => '输出已停滞 ' . round($stallMs / 1000) . 's（阈值 ' . $threshold . 's）',
                            'since' => (int)($latest['at'] ?? 0),
                        ];
                    }
                }
            }

            $quality = $this->store->latestQuality($name);
            if ($quality !== null && !(bool)($quality['ok'] ?? false)) {
                $at = (int)($quality['at'] ?? 0);
                if ($at >= $now - $qualityWindow) {
                    $alerts[] = [
                        'level' => 'warning',
                        'rule' => 'quality.failed',
                        'target' => $name,
                        'message' => '最近一次质量检查未通过：' . (string)($quality['detail'] ?? ''),
                        'since' => $at ?: null,
                    ];
                }
            }
        }

        return $alerts;
    }

    /**
     * @param list<array<string,mixed>> $alerts
     * @return array{critical:int,warning:int,total:int}
     */
    public static function counts(array $alerts): array
    {
        $counts = ['critical' => 0, 'warning' => 0, 'total' => count($alerts)];
        foreach ($alerts as $alert) {
            $level = (string)($alert['level'] ?? 'warning');
            $counts[$level] = ($counts[$level] ?? 0) + 1;
        }
        return $counts;
    }

    private function hasConfig(string $name): bool
    {
        $tvlist = (string)($this->config['paths']['tvlist'] ?? '');
        if ($tvlist === '') {
            return true;
        }
        if (!ChannelName::isValid($name)) {
            return false;
        }
        return is_file(rtrim($tvlist, '/\\') . DIRECTORY_SEPARATOR . $name . '.tvlist');
    }

    private function stallThresholdSeconds(string $channel, int $default): int
    {
        $timeout = 0;
        foreach ($this->store->listTasks($channel) as $task) {
            $timeout = max($timeout, (int)($task['stall_timeout'] ?? 0));
        }
        // 与 HealthEngine 一致：3 倍 stall 超时视为失败阈值。
        return $timeout > 0 ? $timeout * 3 : $default;
    }
}
