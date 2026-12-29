<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;
use Streaming\Contract\ProcessSpec;
use Streaming\Contract\RestartPolicy;
use Streaming\Contract\StopPolicy;
use Streaming\Contract\TaskPlan;
use Streaming\Infrastructure\ProcessBackend;
use Streaming\Infrastructure\ProcessHandle;
use Streaming\Infrastructure\ProcessIdentity;
use Streaming\Infrastructure\StateStore;

final class Supervisor
{
    /** @var array<string,ProcessHandle> */
    private array $handles = [];

    public function __construct(
        private readonly StateStore $store,
        private readonly ProcessBackend $backend,
        private readonly ?HookRunner $hooks = null,
        /**
         * 频道级停止（无 ProcessSpec，例如删除频道）使用的停止策略；默认 TERM 15s → KILL 5s。
         * 测试可注入短/非致命策略验证“未停稳”分支。
         */
        private readonly ?StopPolicy $defaultStopPolicy = null,
    ) {}

    /**
     * @param array<string,mixed> $channel
     * @return array{spawned:int,stopped:int,status:string}
     */
    public function reconcileChannel(array $channel, ChannelConfig $config, TaskPlan $plan, int &$spawnBudget): array
    {
        $desiredOn = ($channel['desired_state'] ?? 'off') === 'on';
        $roles = [];
        $spawned = 0;
        $stopped = 0;
        $states = [];
        $hooks = is_array($plan->meta['hooks'] ?? null) ? $plan->meta['hooks'] : [];

        // T4-39：钩子只在频道级状态切换时执行（从无存活任务到启动、从有任务到停止）。
        $aliveBefore = 0;
        foreach ($this->store->listTasks($config->name) as $existing) {
            if ($this->isTaskAlive($existing)) {
                $aliveBefore++;
            }
        }
        // T4-61（C17）：fatal 钩子失败后按 5s→30s→2m→10m 退避，退避期内不重跑钩子、不重复写事件/快照；
        // 第 4 次失败进入 QUARANTINED，等人工处理。
        $backoffUntil = 0;
        foreach ($plan->processes as $spec) {
            $task = $this->store->getTask($config->name . ':' . $spec->role);
            if ($task !== null && in_array((string)($task['state'] ?? ''), ['BACKOFF', 'QUARANTINED'], true)) {
                $next = (int)($task['next_attempt_at'] ?? 0);
                if ((string)$task['state'] === 'QUARANTINED') {
                    // 熔断窗口已到期：放行到主流程做半开重试，不再整体阻塞。
                    if ($next > 0 && $next <= time()) {
                        continue;
                    }
                    $backoffUntil = max($backoffUntil, PHP_INT_MAX);
                } else {
                    $backoffUntil = max($backoffUntil, $next);
                }
            }
        }
        if ($desiredOn && $backoffUntil > time()) {
            $states = [];
            foreach ($plan->processes as $spec) {
                $task = $this->store->getTask($config->name . ':' . $spec->role);
                $states[] = $task !== null ? (string)($task['state'] ?? 'BACKOFF') : 'BACKOFF';
            }
            return ['spawned' => 0, 'stopped' => 0, 'status' => $this->aggregate($states)];
        }

        if (!$desiredOn && $aliveBefore > 0) {
            $this->runHooks($hooks, 'pre_stop', $config->name);
        }
        if ($desiredOn && $aliveBefore === 0 && $hooks !== []) {
            $pre = $this->runHooks($hooks, 'pre_start', $config->name);
            if ($pre !== null && ($pre['ok'] ?? true) === false) {
                $failed = $pre['failed'] ?? [];
                $message = (string)($failed['error'] ?? 'pre_start 钩子失败');
                $states = [];
                foreach ($plan->processes as $spec) {
                    $taskId = $config->name . ':' . $spec->role;
                    $this->store->upsertTask($taskId, $config->name, $spec->role, 'on', $this->specHash($config, $spec));
                    $task = $this->store->getTask($taskId);
                    $attempts = (int)($task['attempts'] ?? 0) + 1;
                    $quarantined = $attempts >= 4;
                    $delay = [5, 30, 120, 600][min(3, $attempts - 1)];
                    $state = $quarantined ? 'QUARANTINED' : 'BACKOFF';
                    $this->store->updateTask($taskId, [
                        'state' => $state,
                        'attempts' => $attempts,
                        'queued_at' => null,
                        'next_attempt_at' => $quarantined ? null : time() + $delay,
                    ]);
                    $this->store->addEvent($taskId, $config->name, 'task.start_blocked', null, $state, $message);
                    if ($attempts === 1 || $quarantined) {
                        $task = $this->store->getTask($taskId);
                        if ($task !== null) {
                            (new IncidentRecorder($this->store))->capture($config->name, $task, 'hook.fatal');
                        }
                    }
                    $states[] = $state;
                }
                return ['spawned' => 0, 'stopped' => 0, 'status' => $this->aggregate($states)];
            }
        }
        $beforeLoopAlive = $aliveBefore;

        foreach ($plan->processes as $spec) {
            $roles[$spec->role] = true;
            $taskId = $config->name . ':' . $spec->role;
            $specHash = $this->specHash($config, $spec);
            $existingTask = $this->store->getTask($taskId);
            // P1-4b：effective spec/target 变化（如 follow 输出随 publish.root 移动）需要滚动重启存活进程。
            $specChanged = $existingTask !== null
                && trim((string)($existingTask['spec_hash'] ?? '')) !== ''
                && (string)($existingTask['spec_hash'] ?? '') !== $specHash;
            $this->store->upsertTask($taskId, $config->name, $spec->role, $desiredOn ? 'on' : 'off', $specHash);
            // T6-04：批处理任务（thumbnail/sprite/multi-pass 第一遍）状态不参与频道聚合，也不能把频道拖成 DEGRADED。
            $isBatch = (string)($spec->labels['batch'] ?? '') === '1';
            $stateOut = static function (string $state) use (&$states, $isBatch): void {
                // 批处理任务失败/退避不能把频道拖成 DEGRADED 或 BACKOFF。
                $states[] = $isBatch ? 'RUNNING' : $state;
            };

            if (!$desiredOn) {
                if ($this->stopTask($config->name, $spec, $taskId)) {
                    $stopped++;
                }
                $stateOut('STOPPED');
                continue;
            }

            $task = $this->store->getTask($taskId);
            if ($task === null) {
                continue;
            }

            if ($this->isTaskAlive($task)) {
                $current = (string)($task['state'] ?? '');
                if ($specChanged) {
                    // P1-4b：spec_hash 已更新为新计划；这里只滚动重启一次，下一轮 hash 相同不会循环重启。
                    $this->store->addEvent($taskId, $config->name, 'task.restart', $current, 'STOPPING', 'spec');
                    if ($this->stopTask($config->name, $spec, $taskId)) {
                        $stopped++;
                    }
                    $task = $this->store->getTask($taskId);
                } else {
                    // T3-01：健康失败（DEGRADED）不能被 reconcile 覆盖成 RUNNING；
                    // 持续失败达到阈值才升级为重启（事件 reason=health，进入退避，避免抖动）。
                    if ($current === 'DEGRADED') {
                        if (!$this->degradedRestartDue($task)) {
                            $stateOut('DEGRADED');
                            continue;
                        }
                        $this->store->addEvent($taskId, $config->name, 'task.restart', 'DEGRADED', 'STOPPING', 'health');
                        if ($this->stopTask($config->name, $spec, $taskId)) {
                            $stopped++;
                        }
                        $task = $this->store->getTask($taskId);
                        if ($task !== null && !$this->isTaskAlive($task)) {
                            $task['stall_since'] = null;
                            $this->recordFailure($config->name, $taskId, $task, $spec, 'health');
                            $after = $this->store->getTask($taskId);
                            $states[] = (string)($after['state'] ?? 'BACKOFF');
                        } else {
                            $stateOut('DEGRADED');
                        }
                        continue;
                    }
                    if ($current !== 'RUNNING') {
                        $this->store->updateTask($taskId, ['state' => 'RUNNING']);
                        $this->store->addEvent($taskId, $config->name, 'task.recovered', $current, 'RUNNING');
                    }
                    // T3-03：稳定运行超过窗口后清零失败计数（避免历史失败导致后续频繁熔断）。
                    if ((int)($task['attempts'] ?? 0) > 0) {
                        $run = $this->store->latestRun($taskId);
                        $startedAt = (int)($run['started_at'] ?? 0);
                        $stableAfter = max(60, (int)round($spec->restart->windowMs / 1000));
                        if ($startedAt > 0 && time() - $startedAt >= $stableAfter) {
                            $this->store->updateTask($taskId, ['attempts' => 0]);
                            $this->store->addEvent($taskId, $config->name, 'task.stable', 'RUNNING', 'RUNNING', 'stable', 'reset attempts');
                        }
                    }
                    if ($this->scheduledRestartDue($task)) {
                        $this->store->addEvent($taskId, $config->name, 'restart.scheduled', 'RUNNING', 'STOPPING', 'interval');
                        if ($this->stopTask($config->name, $spec, $taskId)) {
                            $stopped++;
                        }
                        $task = $this->store->getTask($taskId);
                    } else {
                        $stateOut('RUNNING');
                        continue;
                    }
                }
            }

            if ($task !== null && in_array((string)$task['state'], ['RUNNING', 'STARTING', 'DEGRADED'], true) && !$this->isTaskAlive($task)) {
                $this->handleExit($config->name, $taskId, $task, $spec);
                $task = $this->store->getTask($taskId);
            }

            if ($task === null) {
                continue;
            }

            if (($task['state'] ?? '') === 'QUARANTINED') {
                // T3-03 半开：熔断窗口到期后清零失败计数，允许一次试探性拉起。
                $retryAt = (int)($task['next_attempt_at'] ?? 0);
                if ($retryAt > 0 && $retryAt <= time()) {
                    $this->store->updateTask($taskId, [
                        'state' => 'BACKOFF',
                        'attempts' => 0,
                        'next_attempt_at' => null,
                        'pid' => null,
                        'pgid' => null,
                        'run_id' => null,
                    ]);
                    $this->store->addEvent($taskId, $config->name, 'task.quarantine.retry', 'QUARANTINED', 'BACKOFF', 'circuit_open');
                    $task = $this->store->getTask($taskId);
                    if ($task === null) {
                        continue;
                    }
                } else {
                    $stateOut('QUARANTINED');
                    continue;
                }
            }

            // T6-03：批处理任务（multi-pass 第一遍）成功后保持 EXITED_OK，不重复拉起。
            if (($task['state'] ?? '') === 'EXITED_OK') {
                // T6-04：雪碧图周期刷新——到点把批处理重置为 IDLE，让同一个 BATCH 再跑一次；
                // 只有上一次已成功结束（EXITED_OK）才会重新排队，因此同一频道最多一个在跑。
                $refreshAt = (int)($task['next_restart_at'] ?? 0);
                if ($refreshAt > 0 && $refreshAt <= time()) {
                    $this->store->updateTask($taskId, ['state' => 'IDLE', 'next_restart_at' => null]);
                    $this->store->addEvent($taskId, $config->name, 'task.batch.refresh', 'EXITED_OK', 'IDLE', $spec->role);
                    $task = $this->store->getTask($taskId);
                    if ($task === null) {
                        continue;
                    }
                } else {
                    $stateOut('EXITED_OK');
                    continue;
                }
            }

            $nextAttempt = (int)($task['next_attempt_at'] ?? 0);
            if ($nextAttempt > time()) {
                $this->store->updateTask($taskId, ['state' => 'BACKOFF']);
                $stateOut('BACKOFF');
                continue;
            }

            // 依赖门控：依赖任务未 RUNNING 或输出未就绪时先不启动，也不计失败次数。
            if (!$this->startReady($config->name, $spec)) {
                $this->store->updateTask($taskId, ['state' => 'PENDING', 'queued_at' => time()]);
                $stateOut('PENDING');
                continue;
            }

            if (!$isBatch && $spawnBudget <= 0) {
                $this->store->updateTask($taskId, ['state' => 'PENDING', 'queued_at' => time()]);
                $stateOut('PENDING');
                continue;
            }

            if ($this->startTask($config, $spec, $taskId, $task, $specHash)) {
                $spawned++;
                if (!$isBatch) {
                    $spawnBudget--;
                }
                $stateOut('RUNNING');
            } else {
                $stateOut('FAILED');
            }
        }

        foreach ($this->store->listTasks($config->name) as $task) {
            if (isset($roles[(string)$task['role']])) {
                continue;
            }
            // 计划里已没有这个角色（改名/删除输出等）：残留任务行不再需要保留。
            // 已是终态且无进程/运行记录的直接删除，不再每周期判一次“该停”并写事件。
            $taskId = (string)$task['id'];
            $terminal = in_array((string)($task['state'] ?? ''), ['STOPPED', 'FAILED', 'QUARANTINED'], true);
            $idle = (int)($task['pid'] ?? 0) <= 0 && empty($task['run_id']);
            if ($terminal && $idle) {
                $this->store->deleteTask($taskId);
                continue;
            }
            if ($this->stopExistingTask($config->name, $task)) {
                $stopped++;
            }
            $fresh = $this->store->getTask($taskId);
            if ($fresh !== null && (int)($fresh['pid'] ?? 0) <= 0 && empty($fresh['run_id'])) {
                $this->store->deleteTask($taskId);
            }
        }

        if ($desiredOn && $beforeLoopAlive === 0 && $spawned > 0) {
            $this->runHooks($hooks, 'post_start', $config->name);
        }
        if (!$desiredOn && $beforeLoopAlive > 0) {
            $this->runHooks($hooks, 'post_stop', $config->name);
        }

        return [
            'spawned' => $spawned,
            'stopped' => $stopped,
            'status' => $this->aggregate($states),
        ];
    }

    /**
     * T6-02 按需转码：空闲停止。这是正常停，不是失败——
     * 不写退避、不计失败次数、不动熔断状态；活动任务停到 IDLE，事件 task.idle_stop。
     *
     * @return array{spawned:int,stopped:int,status:string}
     */
    public function idleChannel(string $name): array
    {
        $stopped = 0;
        foreach ($this->store->listTasks($name) as $task) {
            $taskId = (string)$task['id'];
            $state = (string)($task['state'] ?? '');
            // 已经是空闲/退避/熔断的任务保留原状态：熔断信息与尝试次数不能因为空闲丢掉。
            // EXITED_OK（缩略图/雪碧图/multi-pass 第一遍）要重置成 IDLE，唤醒后重新生成。
            if (in_array($state, ['IDLE', 'BACKOFF', 'QUARANTINED', 'FAILED'], true)) {
                continue;
            }
            if ($this->isTaskAlive($task)) {
                if ($this->stopExistingTask($name, $task, null, 'task.idle_stop', 'IDLE')) {
                    $stopped++;
                }
            }
            $fresh = $this->store->getTask($taskId);
            if ($fresh === null) {
                continue;
            }
            // 正常停：清掉重试/定期重启计时，下一次请求从干净状态拉起。
            $this->store->updateTask($taskId, [
                'state' => 'IDLE',
                'attempts' => 0,
                'next_attempt_at' => null,
                'next_restart_at' => null,
                'queued_at' => null,
                'pid' => null,
                'pgid' => null,
                'run_id' => null,
            ]);
        }
        // T6-02：清掉入口播放列表与切片——空闲期间不能再把过期切片发给播放器；
        // 之后再被唤醒时，第一个请求要么 404（列表还没生成），要么拿到全新列表。
        $this->purgeMediaOutputs($name);
        return ['spawned' => 0, 'stopped' => $stopped, 'status' => 'IDLE'];
    }

    /**
     * 删除该频道 HLS/DASH 输出目录根下的入口播放列表与切片（不递归，preview/ 等子目录不动）。
     * 幂等：没有文件时只是一次 glob。
     */
    private function purgeMediaOutputs(string $channel): int
    {
        $removed = 0;
        foreach ($this->store->listTasks($channel) as $task) {
            $kind = (string)($task['output_kind'] ?? '');
            $target = (string)($task['output_target'] ?? '');
            if (!in_array($kind, ['hls', 'dash'], true) || $target === '' || !is_dir($target)) {
                continue;
            }
            $patterns = $kind === 'dash'
                ? ['*.mpd', '*.m4s', '*.mp4', '*.m3u8']
                : ['*.m3u8', '*.ts', '*.m4s', '*.mp4'];
            foreach ($patterns as $pattern) {
                foreach (glob(rtrim($target, '/\\') . '/' . $pattern) ?: [] as $file) {
                    if ((is_file($file) || is_link($file)) && @unlink($file)) {
                        $removed++;
                    }
                }
            }
        }
        return $removed;
    }

    /**
     * @return array{spawned:int,stopped:int,status:string}
     */
    public function stopChannel(string $name, ?ChannelConfig $config = null): array
    {
        $hooks = [];
        if ($config !== null && $this->hooks !== null) {
            $hookErrors = [];
            $hooks = $this->hooks->normalize($config->get('hooks', []), $hookErrors);
            if ($hooks !== []) {
                $this->runHooks($hooks, 'pre_stop', $name);
            }
        }
        $stopped = 0;
        foreach ($this->store->listTasks($name) as $task) {
            if ($this->stopExistingTask($name, $task)) {
                $stopped++;
            }
        }
        // 2026-12-24：返回仍未停止的实例（终止超时/EPERM），供删除等操作中止并提示重试。
        $stuck = [];
        foreach ($this->store->listTasks($name) as $task) {
            if ($this->isTaskAlive($task)) {
                $stuck[] = (string)($task['role'] ?? 'task') . ':' . (int)($task['pid'] ?? 0);
            }
        }
        if ($hooks !== []) {
            $this->runHooks($hooks, 'post_stop', $name);
        }
        return ['spawned' => 0, 'stopped' => $stopped, 'stuck' => $stuck, 'status' => 'STOPPED'];
    }

    /**
     * @param list<array<string,mixed>> $hooks
     * @return array<string,mixed>|null
     */
    private function runHooks(array $hooks, string $phase, string $channel): ?array
    {
        if ($this->hooks === null || $hooks === []) {
            return null;
        }
        return $this->hooks->run($hooks, $phase, $channel);
    }

    private function startTask(ChannelConfig $config, ProcessSpec $spec, string $taskId, array $task, string $specHash): bool
    {
        try {
            // T6-03：第一遍开跑前清掉同前缀的旧 passlog/mbtree，避免上一轮残留 stats 导致
            // x264「2pass curve failed to converge / Incomplete MB-tree stats file」。
            if ((string)($spec->labels['role'] ?? '') === 'pass1') {
                $this->cleanupPassLog(['passlog' => (string)($spec->labels['passlog'] ?? '')]);
            }
            $handle = $this->backend->spawn($spec, $config->name);
            $this->handles[$taskId] = $handle;
            $previousStart = (int)($task['last_progress_at'] ?? 0);
            $attempt = ($previousStart > 0 && time() - $previousStart > 60)
                ? 1
                : ((int)($task['attempts'] ?? 0) + 1);
            $runId = $this->store->startRun(
                $taskId,
                $attempt,
                $handle->pid,
                $handle->pgid,
                $handle->startTicks,
                $handle->bootId,
                $specHash,
                $handle->logPath,
                $spec->argv,
                $spec->logLevel,
                $spec->logFull,
            );
            $nextRestart = $this->nextRestartAt($spec);
            $this->store->updateTask($taskId, [
                'state' => 'RUNNING',
                'pid' => $handle->pid,
                'pgid' => $handle->pgid,
                'start_ticks' => $handle->startTicks,
                'boot_id' => $handle->bootId,
                'attempts' => $attempt,
                'next_attempt_at' => null,
                'queued_at' => null,
                'last_progress_at' => time(),
                'stall_since' => null,
                'next_restart_at' => $nextRestart,
                'run_id' => $runId,
                'output_kind' => (string)($spec->labels['outputKind'] ?? ''),
                'output_target' => (string)($spec->labels['outputTarget'] ?? ''),
                'segment_duration' => (int)($spec->labels['segmentDuration'] ?? 0),
                // W66：过期切片兜底清理用（list/threshold 决定保留窗口）。
                'list_size' => (int)($spec->labels['hlsListSize'] ?? 0),
                'delete_threshold' => (int)($spec->labels['hlsDeleteThreshold'] ?? 0),
                'preview_interval' => (int)($spec->labels['previewInterval'] ?? 0),
                'quality_state' => null,
                'quality_metric' => null,
                'quality_value' => null,
                'quality_threshold' => null,
                'quality_factor' => null,
                'quality_updated_at' => null,
                'quality_high' => 0,
                'quality_low' => 0,
                'stall_timeout' => (int)($spec->labels['stallTimeout'] ?? 10),
                'preview_retention' => (int)($spec->labels['previewRetention'] ?? 0),
                'storage_type' => (string)($spec->labels['storageType'] ?? 'disk'),
                'storage_max_bytes' => (int)($spec->labels['storageMaxBytes'] ?? 0),
                // W70/T4-46：tmpfs 保留期与频道优先级（95% 保护时先暂停低优先级频道）。
                'storage_max_age' => (int)($spec->labels['storageMaxAge'] ?? 0),
                'priority' => (int)($spec->labels['priority'] ?? 0),
                'preview_dir' => (string)($spec->labels['previewDir'] ?? ''),
                // T3-02：记录本次实际使用的源，供源池/切源统计。
                'active_source_id' => ((int)($spec->labels['sourceId'] ?? 0)) > 0
                    ? (int)$spec->labels['sourceId'] : null,
                'source_down_since' => null,
                'passlog' => (string)($spec->labels['passlog'] ?? ''),
                'batch' => (string)($spec->labels['batch'] ?? '') === '1' ? 1 : 0,
            ]);
            $this->store->addEvent($taskId, $config->name, 'task.started', (string)$task['state'], 'RUNNING', null, $spec->role);
            return true;
        } catch (\Throwable $e) {
            $attempt = (int)($task['attempts'] ?? 0) + 1;
            $state = $attempt >= $spec->restart->maxAttempts ? 'QUARANTINED' : 'BACKOFF';
            $delay = min(60, max(1, (int)pow(2, max(0, $attempt - 1))));
            $this->store->updateTask($taskId, [
                'state' => $state,
                'attempts' => $attempt,
                'next_attempt_at' => $state === 'BACKOFF' ? time() + $delay : null,
                'queued_at' => null,
            ]);
            $this->store->addEvent($taskId, $config->name, 'task.spawn_failed', null, $state, $e->getMessage());
            (new IncidentRecorder($this->store))->capture($config->name, $task, 'spawn.failed');
            return false;
        }
    }

    /**
     * T3-03：统一失败退避（退出/健康重启共用）。指数退避 + 抖动；达到上限进入 QUARANTINED，
     * next_attempt_at 设为熔断窗口到期时间（到期半开重试）。attempts 语义是“第几次运行”，
     * 由 startTask 递增，这里不重复加一。
     *
     * @return array{state:string,attempt:int,delay:int}
     */
    private function recordFailure(string $channel, string $taskId, array $task, ?ProcessSpec $spec, string $reason): array
    {
        $policy = $spec?->restart ?? new RestartPolicy();
        $attempt = max(1, (int)($task['attempts'] ?? 0));
        $maxAttempts = max(1, $policy->maxAttempts);
        $now = time();
        if ($attempt >= $maxAttempts) {
            $openMs = max(1000, $policy->circuitOpenMs);
            $this->store->updateTask($taskId, [
                'state' => 'QUARANTINED',
                'attempts' => $attempt,
                'next_attempt_at' => $now + (int)round($openMs / 1000),
                'pid' => null,
                'pgid' => null,
                'run_id' => null,
            ]);
            $this->store->addEvent($taskId, $channel, 'task.quarantined', $reason, 'QUARANTINED', $reason, 'attempts=' . $attempt);
            return ['state' => 'QUARANTINED', 'attempt' => $attempt, 'delay' => 0];
        }
        $delayMs = min($policy->maxDelayMs, max(100, $policy->initialDelayMs * (2 ** max(0, $attempt - 1))));
        $jitterMs = (int)round($delayMs * (random_int(0, 20) / 100));
        $delay = max(1, (int)round(($delayMs + $jitterMs) / 1000));
        $this->store->updateTask($taskId, [
            'state' => 'BACKOFF',
            'attempts' => $attempt,
            'next_attempt_at' => $now + $delay,
            'pid' => null,
            'pgid' => null,
            'run_id' => null,
        ]);
        $this->store->addEvent($taskId, $channel, 'task.backoff', $reason, 'BACKOFF', $reason, 'attempts=' . $attempt . ' delay=' . $delay . 's');
        return ['state' => 'BACKOFF', 'attempt' => $attempt, 'delay' => $delay];
    }

    private function handleExit(string $channel, string $taskId, array $task, ?ProcessSpec $spec = null): void
    {
        $exit = ['exit_code' => null, 'exit_signal' => null];
        if (isset($this->handles[$taskId])) {
            $exit = $this->handles[$taskId]->exitStatus();
            $this->handles[$taskId]->close();
            unset($this->handles[$taskId]);
        }
        if (!empty($task['run_id'])) {
            $this->store->finishRun((string)$task['run_id'], 'EXITED', $exit['exit_code'], $exit['exit_signal']);
        }
        $role = (string)($task['role'] ?? '');
        // T6-03/T6-04：批处理任务（multi-pass 第一遍、缩略图、雪碧图）成功即 EXITED_OK，
        // 供依赖它的后续批处理放行；失败才进退避，且不影响常驻任务与频道状态。
        $isBatchTask = $role === 'pass1' || ((int)($task['batch'] ?? 0)) === 1;
        if ($isBatchTask) {
            if ((int)($exit['exit_code'] ?? 1) === 0) {
                // T6-04：批次带 batchRefresh 时约定下一次刷新时间（epoch 秒，复用 next_restart_at）。
                $refresh = (int)($spec?->labels['batchRefresh'] ?? 0);
                $this->store->updateTask($taskId, [
                    'state' => 'EXITED_OK',
                    'pid' => null,
                    'pgid' => null,
                    'run_id' => null,
                    'next_restart_at' => $refresh > 0 ? time() + $refresh : null,
                ]);
                $this->store->addEvent($taskId, $channel, 'task.batch.done', 'RUNNING', 'EXITED_OK', $role);
                return;
            }
            $result = $this->recordFailure($channel, $taskId, $task, $spec, 'exit');
            $this->store->addEvent($taskId, $channel, 'task.exited', 'RUNNING', (string)$result['state'], null, json_encode($exit) ?: '');
            (new IncidentRecorder($this->store))->capture($channel, $task, 'task.exited', $exit['exit_code'], $exit['exit_signal']);
            return;
        }
        // 第二遍结束（成功或失败）都清理 passlog，避免 var 下堆积临时文件。
        $this->cleanupPassLog($task);
        $result = $this->recordFailure($channel, $taskId, $task, $spec, 'exit');
        $this->store->addEvent($taskId, $channel, 'task.exited', 'RUNNING', (string)$result['state'], null, json_encode($exit) ?: '');
        (new IncidentRecorder($this->store))->capture($channel, $task, 'task.exited', $exit['exit_code'], $exit['exit_signal']);
    }

    private function stopTask(string $channel, ProcessSpec $spec, string $taskId): bool
    {
        $task = $this->store->getTask($taskId);
        if ($task === null) {
            return false;
        }
        if (!$this->isTaskAlive($task)) {
            $this->store->updateTask($taskId, ['state' => 'STOPPED', 'pid' => null, 'pgid' => null, 'run_id' => null]);
            return false;
        }
        return $this->stopExistingTask($channel, $task, $spec);
    }

    private function stopExistingTask(string $channel, array $task, ?ProcessSpec $spec = null, string $eventKind = 'task.stopped', string $toState = 'STOPPED'): bool
    {
        $taskId = (string)$task['id'];
        $handle = $this->handles[$taskId] ?? null;
        // T4-53（C1）：任务已在终态且没有任何进程/运行记录时，不再重复“停止”，
        // 否则 reconcile 每周期都会写一条 task.stopped，事件表无限膨胀。
        $state = (string)($task['state'] ?? '');
        $hasPid = (int)($task['pid'] ?? 0) > 0;
        $hasRun = !empty($task['run_id']);
        if ($handle === null && !$hasPid && !$hasRun
            && in_array($state, ['STOPPED', 'FAILED', 'QUARANTINED'], true)) {
            return false;
        }
        if ($handle === null && (int)($task['pid'] ?? 0) > 0) {
            $handle = new ProcessHandle(
                resource: null,
                pid: (int)$task['pid'],
                pgid: (int)($task['pgid'] ?? $task['pid']),
                startTicks: isset($task['start_ticks']) ? (int)$task['start_ticks'] : null,
                bootId: $task['boot_id'] ?? null,
                logPath: '',
                role: (string)$task['role'],
                channel: $channel,
            );
        }

        if ($handle !== null) {
            $policy = $spec?->stop ?? $this->defaultStopPolicy ?? new StopPolicy();
            // 2026-12-24：终止超时/无权限时进程仍存活，不能标记 STOPPED 并清掉 PID；
            // 保留句柄与任务行供重试/核对（频道删除据此提示“仍有实例未停止，配置已保留”）。
            if (!$this->backend->stop($handle, $policy)) {
                return false;
            }
            unset($this->handles[$taskId]);
        }

        if (!empty($task['run_id'])) {
            $this->store->finishRun((string)$task['run_id'], 'STOPPED', null, 15);
        }
        $this->store->updateTask($taskId, [
            'state' => 'STOPPED',
            'pid' => null,
            'pgid' => null,
            'run_id' => null,
            'next_restart_at' => null,
        ]);
        $this->store->addEvent($taskId, $channel, $eventKind, (string)($task['state'] ?? null), $toState);
        // T6-03：停止第二遍（或整个频道）时一并清理 passlog。
        $this->cleanupPassLog($task);
        return true;
    }

    /**
     * W58：供控制面判断任务是否真的在跑（人工重试前用，避免误杀运行中的进程）。
     *
     * @param array<string,mixed> $task
     */
    public function taskAlive(array $task): bool
    {
        return $this->isTaskAlive($task);
    }

    private function isTaskAlive(array $task): bool
    {
        $taskId = (string)$task['id'];
        if (isset($this->handles[$taskId])) {
            return $this->handles[$taskId]->isAlive();
        }
        $pid = (int)($task['pid'] ?? 0);
        if ($pid <= 0) {
            return false;
        }
        return ProcessIdentity::alive(
            $pid,
            isset($task['start_ticks']) ? (int)$task['start_ticks'] : null,
            $task['boot_id'] ?? null,
        );
    }

    /**
     * T3-01：DEGRADED 持续达到阈值（默认 stall_timeout 秒）后升级为重启。
     * 没有 stall_since（旧数据/尚未采样）时不动作，等 HealthEngine 采样写入。
     */
    private function degradedRestartDue(array $task): bool
    {
        $since = (int)($task['stall_since'] ?? 0);
        if ($since <= 0) {
            return false;
        }
        $timeout = (int)($task['stall_timeout'] ?? 10);
        $timeout = $timeout > 0 ? $timeout : 10;
        return time() - $since >= $timeout;
    }

    private function scheduledRestartDue(array $task): bool
    {
        $next = (int)($task['next_restart_at'] ?? 0);
        return $next > 0 && $next <= time();
    }

    private function nextRestartAt(ProcessSpec $spec): ?int
    {
        $interval = (string)($spec->labels['restartInterval'] ?? 'off');
        $seconds = $this->durationToSeconds($interval);
        if ($seconds <= 0) {
            return null;
        }
        $jitter = $this->durationToSeconds((string)($spec->labels['restartJitter'] ?? '0s'));
        $offset = $jitter > 0 ? random_int(-$jitter, $jitter) : 0;
        return time() + $seconds + $offset;
    }

    private function durationToSeconds(string $value): int
    {
        if (preg_match('/^(\d+)([smhd])$/', $value, $m) !== 1) {
            return 0;
        }
        $n = (int)$m[1];
        return match ($m[2]) {
            's' => $n,
            'm' => $n * 60,
            'h' => $n * 3600,
            'd' => $n * 86400,
            default => 0,
        };
    }

    /**
     * 启动门控：依赖任务必须处于 RUNNING；若声明了 awaitPlaylist，
     * 还要求该 playlist 已存在且至少引用一个切片。
     * 用于避免预览这类“读取别的任务产物”的任务在主任务刚启动时就拉起而立即失败。
     */
    /** 清理 multi-pass 的 passlog 临时文件（var/tmp/passlog/<channel>-<digest>）。 */
    private function cleanupPassLog(array $task): void
    {
        $passlog = trim((string)($task['passlog'] ?? ''));
        if ($passlog === '') {
            return;
        }
        foreach (glob($passlog . '*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function startReady(string $channel, ProcessSpec $spec): bool
    {
        foreach ($spec->dependsOn as $role) {
            $dep = $this->store->getTask($channel . ':' . $role);
            if ($dep === null) {
                return false;
            }
            $state = (string)($dep['state'] ?? '');
            // T6-03：批处理依赖（multi-pass 第一遍）必须“已成功结束”才放行第二遍，RUNNING 不放行。
            if ((string)($spec->labels['afterBatch'] ?? '') === $role) {
                if ($state !== 'EXITED_OK') {
                    return false;
                }
                continue;
            }
            if ($state !== 'RUNNING') {
                return false;
            }
        }

        $playlist = (string)($spec->labels['awaitPlaylist'] ?? '');
        if ($playlist !== '') {
            $raw = @file_get_contents($playlist);
            if ($raw === false || preg_match('/\.ts(?:\?|$)/m', $raw) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function specHash(ChannelConfig $config, ProcessSpec $spec): string
    {
        return hash('sha256', json_encode([
            'channel' => $config->name,
            'role' => $spec->role,
            'binary' => $spec->binary,
            'argv' => $spec->argv,
            'labels' => $spec->labels,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * @param list<string> $states
     */
    private function aggregate(array $states): string
    {
        $rank = [
            'QUARANTINED' => 9, 'FAILED' => 8, 'BACKOFF' => 7, 'DEGRADED' => 6,
            'PENDING' => 5, 'STOPPED' => 4, 'IDLE' => 3, 'RUNNING' => 1,
        ];
        $worst = 'STOPPED';
        $worstRank = 0;
        foreach ($states as $state) {
            $r = $rank[$state] ?? 0;
            if ($r > $worstRank) {
                $worstRank = $r;
                $worst = $state;
            }
        }
        return $worst;
    }
}
