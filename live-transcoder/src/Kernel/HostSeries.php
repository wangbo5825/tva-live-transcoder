<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * 2026-12-28：主机资源历史序列（总览页 Netdata 风格曲线）。
 *
 * 输入为 host_metrics_samples 原始采样，按时间范围分桶降采样到每图不超过约 720 点；
 * 缺失指标不伪造 0，统一由 available/reasons 说明。所有时间戳为 Unix 秒。
 */
final class HostSeries
{
    /** @var array<string,int> */
    public const RANGES = [
        '5m' => 300,
        '30m' => 1800,
        '1h' => 3600,
        '6h' => 21600,
        '24h' => 86400,
    ];

    public const DEFAULT_RANGE = '30m';
    public const MAX_POINTS = 720;

    /**
     * 统一读取采样间隔：新 host.sample_seconds 优先，兼容旧 host_sample_seconds，默认 2s。
     *
     * @param array<string,mixed> $config
     */
    public static function sampleSeconds(array $config): int
    {
        $host = is_array($config['host'] ?? null) ? $config['host'] : [];
        $value = $host['sample_seconds'] ?? ($config['host_sample_seconds'] ?? 2);
        return max(1, (int)$value);
    }

    /**
     * @param array<string,mixed> $sample HostSampler::sampleFast() 的结果
     * @return array<string,mixed>
     */
    public static function rowFromSample(array $sample): array
    {
        $cpu = is_array($sample['cpu'] ?? null) ? $sample['cpu'] : [];
        $memory = is_array($sample['memory'] ?? null) ? $sample['memory'] : [];
        $net = is_array($sample['network'] ?? null) ? $sample['network'] : [];
        $disk = is_array($sample['disk'] ?? null) ? $sample['disk'] : [];
        $gpu = is_array($sample['gpu'] ?? null) ? $sample['gpu'] : [];
        $memTotal = isset($memory['total_bytes']) && $memory['total_bytes'] !== null ? (int)$memory['total_bytes'] : null;
        $memAvail = isset($memory['available_bytes']) && $memory['available_bytes'] !== null ? (int)$memory['available_bytes'] : null;
        return [
            'at' => (int)($sample['time'] ?? time()),
            'cpu_pct' => $cpu['percent'] ?? null,
            'mem_pct' => $memory['used_percent'] ?? null,
            'mem_used_bytes' => ($memTotal !== null && $memAvail !== null) ? max(0, $memTotal - $memAvail) : null,
            'mem_total_bytes' => $memTotal,
            'disk_pct' => $disk['used_percent'] ?? null,
            'net_rx_bps' => $net['rx_bytes_per_sec'] ?? null,
            'net_tx_bps' => $net['tx_bytes_per_sec'] ?? null,
            'net_link_pct' => $net['link_pct'] ?? null,
            'net_link_available' => !empty($net['link_available']) ? 1 : 0,
            'gpu_pct' => $gpu['util_percent'] ?? null,
            'gpu_mem_used_mb' => $gpu['memory_used_mb'] ?? null,
            'gpu_mem_total_mb' => $gpu['memory_total_mb'] ?? null,
            'gpu_available' => !empty($gpu['available']) ? 1 : 0,
            'extra' => [
                'cpu_reason' => (string)($cpu['reason'] ?? ''),
                'net_reason' => (string)($net['reason'] ?? ''),
                'link_reason' => (string)($net['reason'] ?? ''),
                'gpu_reason' => (string)($gpu['reason'] ?? ''),
                'cores' => $cpu['cores'] ?? null,
                'interfaces' => $net['interfaces'] ?? [],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function build(StateStore $store, string $range = self::DEFAULT_RANGE, ?int $now = null, int $sampleInterval = 2): array
    {
        if (!isset(self::RANGES[$range])) {
            throw new \InvalidArgumentException('range 仅支持 ' . implode('/', array_keys(self::RANGES)));
        }
        $now = $now ?? time();
        $sampleInterval = max(1, $sampleInterval);
        $seconds = self::RANGES[$range];
        $from = $now - $seconds;
        $bucket = max($sampleInterval, (int)ceil($seconds / self::MAX_POINTS));
        $rows = $store->listHostSamples($from, $now);
        $columns = [
            'cpu' => 'cpu_pct',
            'memory' => 'mem_pct',
            'net_rx' => 'net_rx_bps',
            'net_tx' => 'net_tx_bps',
            'net_link' => 'net_link_pct',
            'gpu' => 'gpu_pct',
            'gpu_mem_used' => 'gpu_mem_used_mb',
            'gpu_mem_total' => 'gpu_mem_total_mb',
            'disk' => 'disk_pct',
        ];
        $buckets = [];
        foreach ($rows as $row) {
            $at = (int)($row['at'] ?? 0);
            if ($at < $from || $at > $now) {
                continue;
            }
            $bt = (int)(floor($at / $bucket) * $bucket);
            if (!isset($buckets[$bt])) {
                $buckets[$bt] = ['t' => $bt, 'sum' => [], 'n' => [], 'mem_total' => null];
            }
            foreach ($columns as $key => $column) {
                $value = $row[$column] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                $buckets[$bt]['sum'][$key] = ($buckets[$bt]['sum'][$key] ?? 0.0) + (float)$value;
                $buckets[$bt]['n'][$key] = ($buckets[$bt]['n'][$key] ?? 0) + 1;
            }
            if (($row['mem_total_bytes'] ?? null) !== null) {
                $buckets[$bt]['mem_total'] = (int)$row['mem_total_bytes'];
            }
        }
        ksort($buckets);
        $series = [];
        foreach (array_keys($columns) as $key) {
            $series[$key] = [];
        }
        foreach ($buckets as $bucketData) {
            foreach ($columns as $key => $column) {
                $n = (int)($bucketData['n'][$key] ?? 0);
                if ($n > 0) {
                    $series[$key][] = [$bucketData['t'], round($bucketData['sum'][$key] / $n, 2)];
                }
            }
        }
        $latestRow = $store->latestHostSample();
        $latest = null;
        $reasons = [];
        $latestExtra = [];
        if (is_array($latestRow)) {
            if (is_string($latestRow['extra'] ?? null) && $latestRow['extra'] !== '') {
                $decoded = json_decode($latestRow['extra'], true);
                if (is_array($decoded)) {
                    $latestExtra = $decoded;
                }
            }
            $latest = [
                'at' => (int)$latestRow['at'],
                'cpu_pct' => $latestRow['cpu_pct'] !== null ? (float)$latestRow['cpu_pct'] : null,
                'mem_pct' => $latestRow['mem_pct'] !== null ? (float)$latestRow['mem_pct'] : null,
                'mem_used_bytes' => $latestRow['mem_used_bytes'] !== null ? (int)$latestRow['mem_used_bytes'] : null,
                'mem_total_bytes' => $latestRow['mem_total_bytes'] !== null ? (int)$latestRow['mem_total_bytes'] : null,
                'disk_pct' => $latestRow['disk_pct'] !== null ? (float)$latestRow['disk_pct'] : null,
                'net_rx_bps' => $latestRow['net_rx_bps'] !== null ? (float)$latestRow['net_rx_bps'] : null,
                'net_tx_bps' => $latestRow['net_tx_bps'] !== null ? (float)$latestRow['net_tx_bps'] : null,
                'net_link_pct' => $latestRow['net_link_pct'] !== null ? (float)$latestRow['net_link_pct'] : null,
                'net_link_available' => (int)($latestRow['net_link_available'] ?? 0) === 1,
                'gpu_pct' => $latestRow['gpu_pct'] !== null ? (float)$latestRow['gpu_pct'] : null,
                'gpu_mem_used_mb' => $latestRow['gpu_mem_used_mb'] !== null ? (float)$latestRow['gpu_mem_used_mb'] : null,
                'gpu_mem_total_mb' => $latestRow['gpu_mem_total_mb'] !== null ? (float)$latestRow['gpu_mem_total_mb'] : null,
                'gpu_available' => (int)($latestRow['gpu_available'] ?? 0) === 1,
            ];
        }
        $gpuAvailable = is_array($latest) && $latest['gpu_available'] === true && $latest['gpu_pct'] !== null;
        $netLinkAvailable = is_array($latest) && $latest['net_link_available'] === true && $latest['net_link_pct'] !== null;
        $available = [
            'cpu' => is_array($latest) && $latest['cpu_pct'] !== null,
            'memory' => is_array($latest) && $latest['mem_pct'] !== null,
            'network' => is_array($latest) && $latest['net_rx_bps'] !== null,
            'net_link' => $netLinkAvailable,
            'gpu' => $gpuAvailable,
            'disk' => is_array($latest) && $latest['disk_pct'] !== null,
        ];
        $emptyReason = '暂无采样数据（daemon 未运行或尚未开始采样）';
        $reasons = [
            'cpu' => is_array($latest) ? ($available['cpu'] ? '' : ((string)($latestExtra['cpu_reason'] ?? '') ?: '等待下一次采样或仅 Linux 支持')) : $emptyReason,
            'memory' => is_array($latest) ? ($available['memory'] ? '' : '内存采样不可用') : $emptyReason,
            'network' => is_array($latest) ? ($available['network'] ? '' : ((string)($latestExtra['net_reason'] ?? '') ?: '等待下一次采样或仅 Linux 支持')) : $emptyReason,
            'net_link' => is_array($latest) ? ($available['net_link'] ? '' : ((string)($latestExtra['link_reason'] ?? '') ?: '未获取到接口链路速率（仅显示速率）')) : $emptyReason,
            'gpu' => is_array($latest) ? ($gpuAvailable ? '' : ((string)($latestExtra['gpu_reason'] ?? '') ?: '未检测到 GPU')) : $emptyReason,
            'disk' => is_array($latest) ? ($available['disk'] ? '' : '磁盘采样不可用') : $emptyReason,
        ];
        $sampleAt = is_array($latest) ? (int)$latest['at'] : null;
        $age = $sampleAt !== null ? max(0, $now - $sampleAt) : null;
        $staleAfter = max(10, $sampleInterval * 3);
        $active = $age !== null && $age <= $staleAfter;
        $latestMap = [
            'cpu' => is_array($latest) ? $latest['cpu_pct'] : null,
            'memory' => is_array($latest) ? $latest['mem_pct'] : null,
            'net_rx' => is_array($latest) ? $latest['net_rx_bps'] : null,
            'net_tx' => is_array($latest) ? $latest['net_tx_bps'] : null,
            'net_link' => is_array($latest) ? $latest['net_link_pct'] : null,
            'gpu' => is_array($latest) ? $latest['gpu_pct'] : null,
            'gpu_mem_used' => is_array($latest) ? $latest['gpu_mem_used_mb'] : null,
            'gpu_mem_total' => is_array($latest) ? $latest['gpu_mem_total_mb'] : null,
            'disk' => is_array($latest) ? $latest['disk_pct'] : null,
        ];
        $stats = [];
        foreach ($columns as $key => $column) {
            $values = array_values(array_map(static fn (array $point): float => (float)$point[1], $series[$key] ?? []));
            $stats[$key] = [
                'current' => $latestMap[$key] ?? null,
                'avg' => $values !== [] ? round(array_sum($values) / count($values), 2) : null,
                'max' => $values !== [] ? max($values) : null,
            ];
        }
        return [
            'range' => $range,
            'seconds' => $seconds,
            'interval' => $bucket,
            'sample_interval' => $sampleInterval,
            'from' => $from,
            'to' => $now,
            'now' => $now,
            'bucket_seconds' => $bucket,
            'sample_at' => $sampleAt,
            'sample_count' => count($rows),
            'latest' => $latest,
            'available' => $available,
            'reasons' => $reasons,
            'sampling' => [
                'active' => $active,
                'state' => $sampleAt === null ? 'unavailable' : ($active ? 'live' : 'stale'),
                'last_sample_at' => $sampleAt,
                'stale' => !$active,
                'age_seconds' => $age,
                'stale_after_seconds' => $staleAfter,
            ],
            'stats' => $stats,
            'series' => $series,
            'max_points' => max(array_map(static fn (array $points): int => count($points), $series)),
        ];
    }
}
