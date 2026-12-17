<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * T4-90：频道更新历史采集（轻量）。
 *
 * 规则（01 §2.6.3 / 02 T4-90）：
 * - 检测到切片/播放列表更新（最新序号、播放列表 mtime 或条目数变化）写一条，同一次更新合并去重（切片与列表同时变只写一条 segment）；
 * - 停更/异常（slow/bad/stalled）状态变化时写 anomaly，持续异常按 10 秒采样写 sample；
 * - 重启/清理/暂停与恢复/源切换/异常退出等由事件流映射为历史行（首次运行不回溯旧事件）；
 * - 每频道保留最近 24 小时且最多 500 条，采集时清理；跨频道互不影响；写在一个小事务内，不阻塞主循环。
 */
final class StreamHistoryCollector
{
    /** @var array<string,array{playlist_at:?int,latest_seq:?int,entries:?int}> */
    private array $lastSnapshot = [];
    /** @var array<string,array{state:string,last_sample_at:int}> */
    private array $lastState = [];
    private ?int $lastEventId = null;

    public function __construct(
        private readonly StateStore $store,
        private readonly ConfigLoader $loader,
        private readonly string $tvlistDir,
        private readonly int $retentionSeconds = 86400,
        private readonly int $keepRows = 500,
        private readonly int $anomalySampleSeconds = 10,
    ) {}

    /**
     * @return array{channels:int,written:int,pruned:int}
     */
    public function collect(?int $now = null): array
    {
        $now ??= time();
        $written = 0;
        $pruned = 0;
        $channels = 0;
        $pdo = $this->store->pdo();
        $owner = !$pdo->inTransaction();
        if ($owner) {
            $pdo->beginTransaction();
        }
        try {
            $written += $this->collectEvents($now);
            $names = [];
            foreach (glob(rtrim($this->tvlistDir, '/\\') . '/*.tvlist') ?: [] as $file) {
                $name = basename($file, '.tvlist');
                $names[] = $name;
                try {
                    $config = $this->loader->loadFile($file);
                } catch (\Throwable $e) {
                    continue;
                }
                $channels++;
                $row = $this->store->getChannel($name) ?? [];
                $observed = strtoupper((string)($row['observed_state'] ?? 'STOPPED'));
                $tasks = $this->store->listTasks($name);
                $mainTask = null;
                foreach ($tasks as $task) {
                    if ((string)($task['role'] ?? '') === 'main') {
                        $mainTask = $task;
                        break;
                    }
                }
                if ($mainTask === null && $tasks !== []) {
                    $mainTask = $tasks[0];
                }
                $paused = (int)($row['storage_paused'] ?? 0) === 1;
                $summary = StreamSummary::build($config->data, $mainTask, $observed, $paused, $now);
                $slices = $summary['slices'];
                $update = $summary['update'];
                $active = in_array($observed, ['RUNNING', 'STARTING', 'DEGRADED'], true);
                $rowData = [
                    'latest_seq' => $slices['latest_seq'] ?? null,
                    'playlist_entries' => $slices['entries'] ?? null,
                    'actual_segment_duration' => $slices['actual_duration'] ?? null,
                    'update_age_ms' => $update['age_ms'] ?? null,
                    'cache_bytes' => $summary['cache']['bytes'] ?? null,
                    'status' => (string)($update['state'] ?? 'unknown'),
                ];
                $cur = [
                    'playlist_at' => $slices['playlist_updated_at'] ?? null,
                    'latest_seq' => $slices['latest_seq'] ?? null,
                    'entries' => $slices['entries'] ?? null,
                ];
                $prev = $this->lastSnapshot[$name] ?? null;
                if ($active && is_array($slices) && ($slices['available'] ?? false) === true) {
                    if ($prev === null) {
                        $this->store->addUpdateHistory($name, $now, 'sample', $rowData + ['note' => '首次采样']);
                        $written++;
                    } elseif ($cur['latest_seq'] !== $prev['latest_seq']
                        || $cur['playlist_at'] !== $prev['playlist_at']
                        || $cur['entries'] !== $prev['entries']) {
                        // 切片与播放列表同时变化合并为一条；只有列表 mtime/条目变化而序号未变才算 playlist。
                        $seqChanged = $cur['latest_seq'] !== $prev['latest_seq'];
                        $kind = $seqChanged ? 'segment' : 'playlist';
                        $this->store->addUpdateHistory($name, $now, $kind, $rowData);
                        $written++;
                    }
                    $state = (string)($update['state'] ?? 'unknown');
                    $prevState = $this->lastState[$name] ?? null;
                    if (in_array($state, ['slow', 'bad', 'stalled'], true)) {
                        $lastSampleAt = (int)($prevState['last_sample_at'] ?? 0);
                        if ($prevState === null || (string)($prevState['state'] ?? '') !== $state) {
                            $this->store->addUpdateHistory($name, $now, 'anomaly', $rowData + ['note' => '更新状态: ' . $state]);
                            $written++;
                            $this->lastState[$name] = ['state' => $state, 'last_sample_at' => $now];
                        } elseif ($now - $lastSampleAt >= $this->anomalySampleSeconds) {
                            $this->store->addUpdateHistory($name, $now, 'sample', $rowData + ['note' => '停更采样']);
                            $written++;
                            $this->lastState[$name] = ['state' => $state, 'last_sample_at' => $now];
                        }
                    } else {
                        $this->lastState[$name] = ['state' => $state, 'last_sample_at' => $now];
                    }
                } else {
                    $this->lastState[$name] = [
                        'state' => (string)($update['state'] ?? 'unknown'),
                        'last_sample_at' => $now,
                    ];
                }
                $this->lastSnapshot[$name] = $cur;
                $pruned += $this->store->pruneUpdateHistory($name, $this->retentionSeconds, $this->keepRows, $now);
            }
        } finally {
            if ($owner && $pdo->inTransaction()) {
                $pdo->commit();
            }
        }
        return ['channels' => $channels, 'written' => $written, 'pruned' => $pruned];
    }

    /**
     * 事件流 → 更新历史（重启 / 清理 / 暂停与恢复 / 源切换 / 异常）。首次运行只建立游标，不回溯。
     */
    private function collectEvents(int $now): int
    {
        $maxEventId = $this->store->maxEventId();
        if ($this->lastEventId === null) {
            $this->lastEventId = $maxEventId;
            return 0;
        }
        if ($maxEventId <= $this->lastEventId) {
            return 0;
        }
        $map = [
            'task.started' => ['restart', '进程启动'],
            'task.restart' => ['restart', '健康重启'],
            'task.retry' => ['restart', '人工重试'],
            'config.applied' => ['restart', '配置变更重启'],
            'restart.scheduled' => ['restart', '计划重启'],
            'storage.cleaned' => ['cleanup', '清理旧文件'],
            'storage.sweep' => ['cleanup', '兜底清理'],
            'storage.preview_sweep' => ['cleanup', '预览清理'],
            'storage.pause' => ['pause', '内存盘保护暂停'],
            'task.idle_stop' => ['pause', '按需空闲停止'],
            'storage.resume' => ['resume', '内存盘恢复'],
            'task.on_demand_start' => ['resume', '按需唤醒'],
            'source.switch' => ['source.switch', '源切换'],
            'task.exited' => ['anomaly', '进程退出'],
            'task.quarantined' => ['anomaly', '多次失败隔离'],
            'task.backoff' => ['anomaly', '失败退避'],
            'task.spawn_failed' => ['anomaly', '启动失败'],
            'plan.failed' => ['anomaly', '计划失败'],
            'stream.stalled' => ['anomaly', '输出停滞'],
        ];
        $written = 0;
        $events = $this->store->listEventsAfterId($this->lastEventId, 500);
        foreach ($events as $event) {
            $this->lastEventId = max($this->lastEventId, (int)($event['id'] ?? 0));
            $kind = (string)($event['kind'] ?? '');
            if (!isset($map[$kind])) {
                continue;
            }
            $channel = (string)($event['channel'] ?? '');
            if ($channel === '') {
                continue;
            }
            if ($kind === 'task.exited' && in_array((string)($event['to_state'] ?? ''), ['STOPPED', 'EXITED_OK', 'IDLE'], true)) {
                continue; // 正常停止不记异常
            }
            [$historyKind, $label] = $map[$kind];
            $note = $label;
            $reason = trim((string)($event['reason'] ?? ''));
            // 技术性原因/明细（digest=、restart with new digest、deleted= 等）不进页面备注，只保留可读标签。
            if ($reason !== '' && preg_match('/^[a-z0-9_.-]+$/i', $reason) !== 1 && stripos($reason, 'digest') === false) {
                $note .= '：' . self::clip($reason, 80);
            }
            $detail = trim((string)($event['detail'] ?? ''));
            if ($detail !== '' && $kind !== 'task.exited'
                && preg_match('/^[a-z_]+=/i', $detail) !== 1
                && stripos($detail, 'digest') === false) {
                $note .= '（' . self::clip($detail, 120) . '）';
            }
            $at = (int)($event['at'] ?? $now);
            $this->store->addUpdateHistory($channel, $at > 0 ? $at : $now, $historyKind, [
                'status' => 'unknown',
                'note' => $note,
            ]);
            $written++;
        }
        return $written;
    }

    private static function clip(string $text, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $max);
        }
        return substr($text, 0, $max);
    }
}
