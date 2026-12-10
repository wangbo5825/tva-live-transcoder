<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

final class HealthEngine
{
    /** @var array<string,int> */
    private array $lastSample = [];
    private readonly IncidentRecorder $incidents;

    public function __construct(
        private readonly StateStore $store,
        private readonly int $sampleInterval = 10,
        ?IncidentRecorder $incidents = null,
    ) {
        $this->incidents = $incidents ?? new IncidentRecorder($store);
    }

    /**
     * @return array{tasks:int,sampled:int,degraded:int,recovered:int,quality_alerts:int}
     */
    public function sample(bool $force = false): array
    {
        $now = time();
        $sampled = 0;
        $degraded = 0;
        $recovered = 0;
        $qualityAlerts = 0;
        $tasks = 0;

        foreach ($this->store->listTasks() as $task) {
            $state = (string)($task['state'] ?? '');
            if (!in_array($state, ['RUNNING', 'DEGRADED'], true)) {
                continue;
            }
            $kind = (string)($task['output_kind'] ?? '');
            $target = (string)($task['output_target'] ?? '');
            if ($kind === '' || $target === '') {
                continue;
            }
            $tasks++;

            $taskId = (string)$task['id'];
            $isPreview = $kind === 'preview';
            $lastProgress = (int)($task['last_progress_at'] ?? 0) ?: $now;
            $mtime = $this->newestMtime($kind, $target);
            if (!$isPreview && $mtime !== null && $mtime > $lastProgress) {
                $lastProgress = $mtime;
                $this->store->updateTask($taskId, ['last_progress_at' => $lastProgress, 'stall_since' => null]);
                $task['last_progress_at'] = $lastProgress;
            }

            $stall = max(0, $now - $lastProgress);
            $timeout = (int)($task['stall_timeout'] ?? 10);
            $timeout = $timeout > 0 ? $timeout : 10;
            $newState = $state;

            if (!$isPreview) {
                if ($stall >= $timeout * 3) {
                    $newState = 'DEGRADED';
                } elseif ($stall < $timeout) {
                    $newState = 'RUNNING';
                }

                if ($newState !== $state) {
                    $this->store->updateTask($taskId, [
                        'state' => $newState,
                        'stall_since' => $newState === 'DEGRADED' ? ($task['stall_since'] ?? $now) : null,
                    ]);
                    if ($newState === 'DEGRADED') {
                        $degraded++;
                        $this->store->addEvent($taskId, (string)$task['channel'], 'stream.stalled', $state, 'DEGRADED', null, "stall={$stall}s");
                    } else {
                        $recovered++;
                        $this->store->addEvent($taskId, (string)$task['channel'], 'stream.recovered', 'DEGRADED', 'RUNNING', null, "stall={$stall}s");
                    }
                } elseif ($newState === 'DEGRADED' && ($task['stall_since'] ?? null) === null) {
                    $this->store->updateTask($taskId, ['stall_since' => $now]);
                }
            }

            // T4-26：质量评估（指标/阈值/倍数 + 连续升级/恢复）。
            $run = $this->store->latestRun($taskId);
            $evaluation = QualityEvaluator::evaluate([
                'kind' => $isPreview ? 'preview' : $kind,
                'now' => $now,
                'segment_duration' => (int)($task['segment_duration'] ?? 0) ?: $timeout,
                'stall_timeout' => $timeout,
                'preview_interval' => (int)($task['preview_interval'] ?? 60),
                'artifact_mtime' => $mtime,
                'last_progress_at' => $lastProgress,
                'task_state' => $newState,
                'started_at' => (int)($run['started_at'] ?? 0),
                'previous_state' => (string)($task['quality_state'] ?? 'ok'),
                'high' => (int)($task['quality_high'] ?? 0),
                'low' => (int)($task['quality_low'] ?? 0),
            ]);
            $this->store->updateTask($taskId, [
                'quality_state' => $evaluation['state'],
                'quality_metric' => $evaluation['metric'],
                'quality_value' => $evaluation['value'],
                'quality_threshold' => $evaluation['threshold'],
                'quality_factor' => $evaluation['factor'],
                'quality_updated_at' => $now,
                'quality_high' => $evaluation['high'],
                'quality_low' => $evaluation['low'],
            ]);
            if ($evaluation['escalated']) {
                $qualityAlerts++;
                $this->store->addEvent(
                    $taskId,
                    (string)$task['channel'],
                    'quality.' . $evaluation['state'],
                    (string)($task['quality_state'] ?? 'ok'),
                    $evaluation['state'],
                    $evaluation['metric'],
                    'factor=' . (string)($evaluation['factor'] ?? '?') . ' value=' . (string)($evaluation['value'] ?? '?') . 's'
                );
                if ($evaluation['state'] === 'critical') {
                    $this->incidents->capture((string)$task['channel'], $task, 'quality.critical');
                }
            }
            if ($evaluation['recovered']) {
                $this->store->addEvent(
                    $taskId,
                    (string)$task['channel'],
                    'quality.recovered',
                    (string)($task['quality_state'] ?? 'ok'),
                    $evaluation['state'],
                    $evaluation['metric'],
                    'factor=' . (string)($evaluation['factor'] ?? '?')
                );
            }

            $lastAt = $this->lastSample[$taskId] ?? 0;
            if ($force || $now - $lastAt >= $this->sampleInterval) {
                $this->lastSample[$taskId] = $now;
                $this->store->addHealthSample(
                    (string)$task['channel'],
                    $target,
                    $isPreview ? 0 : $stall * 1000,
                    $newState,
                    null,
                    $this->targetBytes($kind, $target),
                    $evaluation['metric'],
                    $evaluation['value'],
                    $evaluation['threshold'],
                    $evaluation['factor'],
                );
                if ($evaluation['factor'] !== null) {
                    foreach ([60, 3600] as $window) {
                        $this->store->addHealthAggregate(
                            (string)$task['channel'],
                            $target,
                            $window,
                            intdiv($now, $window) * $window,
                            $evaluation['factor'],
                            $evaluation['value'],
                            $evaluation['state'],
                        );
                    }
                }
                $sampled++;
            }
        }

        return [
            'tasks' => $tasks,
            'sampled' => $sampled,
            'degraded' => $degraded,
            'recovered' => $recovered,
            'quality_alerts' => $qualityAlerts,
        ];
    }

    private function newestMtime(string $kind, string $target): ?int
    {
        if (is_file($target)) {
            $mtime = @filemtime($target);
            return $mtime === false ? null : $mtime;
        }
        if (!is_dir($target)) {
            return null;
        }
        $patterns = match ($kind) {
            'hls' => ['*.ts', '*.m4s', '*.mp4', '*.m3u8'],
            'dash' => ['*.m4s', '*.mp4', '*.mpd'],
            'preview' => ['*.jpg', '*.png', '*.webp'],
            default => ['*'],
        };
        $max = null;
        foreach ($patterns as $pattern) {
            foreach (glob(rtrim($target, '/\\') . '/' . $pattern) ?: [] as $file) {
                $mtime = @filemtime($file);
                if ($mtime !== false && ($max === null || $mtime > $max)) {
                    $max = $mtime;
                }
            }
        }
        return $max;
    }

    private function targetBytes(string $kind, string $target): ?int
    {
        if (is_file($target)) {
            $size = @filesize($target);
            return $size === false ? null : $size;
        }
        if (!is_dir($target)) {
            return null;
        }
        $latest = null;
        $latestSize = null;
        foreach (glob(rtrim($target, '/\\') . '/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mtime = @filemtime($file);
            if ($mtime === false) {
                continue;
            }
            if ($latest === null || $mtime > $latest) {
                $latest = $mtime;
                $latestSize = @filesize($file) ?: null;
            }
        }
        return $latestSize;
    }
}
