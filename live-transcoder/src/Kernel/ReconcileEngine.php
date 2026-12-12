<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;
use Streaming\Contract\RuntimeContext;
use Streaming\Contract\TaskPlan;
use Streaming\Infrastructure\StateStore;

final class ReconcileEngine
{
    public function __construct(
        private readonly StateStore $store,
        private readonly ConfigLoader $loader,
        private readonly Planner $planner,
        private readonly PreflightRunner $preflight,
        private readonly Supervisor $supervisor,
        private readonly RuntimeContext $context,
        private readonly string $tvlistDir,
        private readonly bool $skipPreflight = false,
    ) {}

    public function loadChannel(string $name): ChannelConfig
    {
        $path = rtrim($this->tvlistDir, '/\\') . DIRECTORY_SEPARATOR . $name . '.tvlist';
        if (!is_file($path)) {
            throw new \RuntimeException("频道配置不存在: {$name}");
        }
        return $this->loader->loadFile($path);
    }

    /**
     * 频道 ID 保证：已有则复用，没有则派生并占用。
     */
    private function ensureChannelId(string $name): string
    {
        $row = $this->store->getChannel($name);
        $existing = is_array($row) ? (string)($row['channel_id'] ?? '') : '';
        if ($existing !== '') {
            return $existing;
        }
        $taken = [];
        foreach ($this->store->listChannels() as $channel) {
            $cid = (string)($channel['channel_id'] ?? '');
            if ($cid !== '') {
                $taken[$cid] = true;
            }
        }
        return ChannelId::derive($name, static fn (string $candidate): bool => isset($taken[$candidate]));
    }

    public function planChannel(string $name): array
    {
        $config = $this->loadChannel($name);
        $config = $this->withActiveSource($config);
        $plan = $this->planner->plan($config, $this->context);
        $preflight = $this->preflight->run($plan, $this->context, $this->skipPreflight);
        return ['config' => $config, 'plan' => $plan, 'preflight' => $preflight];
    }

    /**
     * 源池接管（T3-02）：把配置里的源同步进池，并用当前可用源替换主输入 URL。
     * 只改运行时生效的输入地址与 sourceId，不改 tvlist，也不改 digest（digest 代表配置身份）。
     */
    private function withActiveSource(ChannelConfig $config): ChannelConfig
    {
        try {
            $manager = new SourceManager($this->store);
            $manager->sync($config->name, $config);
            $active = $manager->active($config->name);
        } catch (\Throwable $e) {
            return $config;
        }
        if ($active === null) {
            return $config;
        }
        $data = $config->data;
        if (!is_array($data['inputs'] ?? null) || $data['inputs'] === []) {
            return $config;
        }
        $url = (string)($active['url'] ?? '');
        if ($url === '') {
            return $config;
        }
        // 只有主输入（ordinal 最小/优先级最高）被池接管；其余输入保持配置原样。
        $data['inputs'][0]['url'] = $url;
        $data['inputs'][0]['sourceId'] = (int)$active['id'];
        $data['inputs'][0]['sourceState'] = (string)($active['last_state'] ?? 'UNKNOWN');
        return new ChannelConfig($config->name, $config->type, $config->path, $config->raw, $data, $config->digest);
    }

    /**
     * 断流切源（T3-02/T3-07）：标记当前源 DEAD → 预算内探测候选 → 选中下一个源 → 写 source.switch。
     * 同一 active_source_id 只触发一次；下一个 reconcile 周期用新源重新计划并拉起。
     */
    private function maybeSwitchSource(ChannelConfig $config, TaskPlan $plan): void
    {
        $manager = new SourceManager($this->store);
        $sources = $this->store->listSources($config->name);
        if (count($sources) < 2) {
            return;
        }
        $active = $manager->active($config->name);
        $activeId = (int)($active['id'] ?? 0);
        $task = $this->store->getTask($config->name . ':main');
        if ($task !== null && $activeId > 0 && (int)($task['active_source_id'] ?? 0) !== $activeId) {
            // 已经切到别的源，避免同一失败重复切换。
            return;
        }
        $downSince = (int)($task['source_down_since'] ?? 0) ?: time();
        $decision = $manager->decideSwitch($config->name);
        $from = is_array($decision['from'] ?? null) ? $decision['from'] : null;
        $to = is_array($decision['to'] ?? null) ? $decision['to'] : null;
        if ($from === null && $to === null) {
            return;
        }
        $probe = is_array($decision['probe'] ?? null) ? $decision['probe'] : [];
        $this->store->addEvent(
            $task['id'] ?? null,
            $config->name,
            'source.switch',
            (string)($from['last_state'] ?? 'HEALTHY'),
            $to === null ? 'DEAD' : 'HEALTHY',
            (string)($decision['reason'] ?? 'source_dead'),
            (string)json_encode([
                'from' => (string)($from['url'] ?? ''),
                'to' => (string)($to['url'] ?? ''),
                'from_id' => (int)($from['id'] ?? 0),
                'to_id' => (int)($to['id'] ?? 0),
                'from_protocol' => (string)($from['last_protocol'] ?? ''),
                'to_protocol' => (string)($to['last_protocol'] ?? ''),
                'probe_ms' => (int)($probe['elapsed_ms'] ?? 0),
                'probe_budget_ms' => (int)($probe['budget_ms'] ?? SourceProbe::DEFAULT_BUDGET_MS),
                'downtime_ms' => max(0, time() - $downSince) * 1000,
                'down_since' => $downSince,
                'switched_at' => time(),
                'candidates_healthy' => count((array)($probe['healthy'] ?? [])),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        if ($task !== null) {
            $this->store->setTaskSource((string)$task['id'], (int)($to['id'] ?? 0), true, $downSince);
        }
        if ($to === null) {
            // 全部源不可用：交给 Supervisor 的退避/熔断处理，并标注源侧原因。
            $this->store->addEvent($task['id'] ?? null, $config->name, 'source.exhausted', 'HEALTHY', 'DEAD', 'all_sources_down');
        }
    }

    /**
     * 对尚未落盘的配置做解析与计划预演，用于保存前校验。
     *
     * @return array{config:ChannelConfig,plan:TaskPlan,preflight:list<array<string,mixed>>}
     */
    public function planRaw(string $name, string $raw, bool $runPreflight = false): array
    {
        $config = $this->loader->loadString($raw, $name);
        $plan = $this->planner->plan($config, $this->context);
        $preflight = $runPreflight
            ? $this->preflight->run($plan, $this->context, $this->skipPreflight)
            : [];
        return ['config' => $config, 'plan' => $plan, 'preflight' => $preflight];
    }

    /**
     * @return array<string,mixed>
     */
    public function reconcileOnce(int $maxSpawn = 3): array
    {
        $budget = $maxSpawn;
        $summary = ['channels' => [], 'spawned' => 0, 'stopped' => 0, 'errors' => 0];
        $seen = [];

        $files = glob(rtrim($this->tvlistDir, '/\\') . '/*.tvlist') ?: [];
        sort($files);

        foreach ($files as $file) {
            $name = basename($file, '.tvlist');
            $seen[$name] = true;

            try {
                $config = $this->loader->loadFile($file);
                if ($config->type === '') {
                    throw new \RuntimeException('缺少 #type');
                }
                $channelId = $this->ensureChannelId($config->name);
                $this->store->upsertChannel($config->name, $config->type, $config->digest, $config->enabled(), $channelId);
                $channel = $this->store->getChannel($config->name);
                if ($channel === null) {
                    throw new \RuntimeException('频道状态写入失败');
                }

                if (($channel['desired_state'] ?? 'off') !== 'on') {
                    $result = $this->supervisor->stopChannel($config->name);
                    $this->store->setObservedState($config->name, 'STOPPED');
                    $summary['stopped'] += $result['stopped'];
                    $summary['channels'][] = ['name' => $name, 'desired' => 'off', 'observed' => 'STOPPED', 'error' => null];
                    continue;
                }

                // T6-02 按需转码：没有请求（且过了预热窗口）就不计划、不起进程，直接置 IDLE。
                // 优先级：desired=off 的手动停止最高；其次是这里的按需空闲；再往下才是
                // 依赖门控 / 定期重启 / 退避熔断（都只在“有请求要拉起”时生效）。
                if (Lifecycle::onDemand($config)) {
                    $activity = $this->activityDecision($config, $channel);
                    if (!$activity['active']) {
                        $idle = $this->supervisor->idleChannel($config->name);
                        if ((string)($channel['observed_state'] ?? '') !== 'IDLE') {
                            $this->store->setIdle($config->name, time());
                        }
                        $summary['stopped'] += $idle['stopped'];
                        $summary['channels'][] = [
                            'name' => $name,
                            'desired' => 'on',
                            'observed' => 'IDLE',
                            'spawned' => 0,
                            'stopped' => $idle['stopped'],
                            'reason' => $activity['reason'],
                            'error' => null,
                        ];
                        continue;
                    }
                }

                $config = $this->withActiveSource($config);
                $plan = $this->planner->plan($config, $this->context);
                $this->preflight->run($plan, $this->context, $this->skipPreflight);

                if ($this->store->latestPlanDigest($config->name) !== $config->digest) {
                    $this->store->savePlanSnapshot($config->name, $config->digest, $this->planToArray($plan));
                    // T6-04：源预检结果在配置变化时落一条事件（供界面显示编码/分辨率/码率）。
                    $probe = is_array($plan->meta['input_probe'] ?? null) ? $plan->meta['input_probe'] : null;
                    if ($probe !== null) {
                        $this->store->addEvent(
                            null,
                            $config->name,
                            $probe['ok'] ? 'input.probed' : 'input.probe_failed',
                            null,
                            null,
                            (string)($probe['protocol'] ?? ''),
                            (string)json_encode([
                                'video' => $probe['video'] ?? '',
                                'audio' => $probe['audio'] ?? '',
                                'width' => (int)($probe['width'] ?? 0),
                                'height' => (int)($probe['height'] ?? 0),
                                'bitrate' => (int)($probe['bitrate'] ?? 0),
                                'ms' => (int)($probe['ms'] ?? 0),
                                'error' => $probe['error'] ?? '',
                            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                        );
                    }
                }

                $result = $this->supervisor->reconcileChannel($channel, $config, $plan, $budget);
                // T6-02：从 IDLE 被请求唤醒并成功拉起 → 记一条 on_demand_start（只在状态切换时写）。
                if ((string)($channel['observed_state'] ?? '') === 'IDLE' && (int)$result['spawned'] > 0) {
                    $this->store->addEvent(null, $config->name, 'task.on_demand_start', 'IDLE', (string)$result['status'], 'request');
                    $this->store->clearIdle($config->name);
                }
                $this->store->setObservedState($config->name, $result['status']);
                // T3-02/T3-07：主任务因断流失败（进入退避）时切换源；同一源只切一次，避免抖动。
                if (in_array((string)$result['status'], ['BACKOFF', 'QUARANTINED'], true)) {
                    $this->maybeSwitchSource($config, $plan);
                }
                $summary['spawned'] += $result['spawned'];
                $summary['stopped'] += $result['stopped'];
                $summary['channels'][] = [
                    'name' => $name,
                    'desired' => 'on',
                    'observed' => $result['status'],
                    'spawned' => $result['spawned'],
                    'stopped' => $result['stopped'],
                    'error' => null,
                ];
            } catch (ConfigException $e) {
                $summary['errors']++;
                $this->store->setObservedState($name, 'FAILED');
                $this->store->addEvent(null, $name, 'config.invalid', null, 'FAILED', $e->getMessage(), $this->configErrors($e));
                $summary['channels'][] = ['name' => $name, 'desired' => 'on', 'observed' => 'FAILED', 'error' => $e->getMessage()];
            } catch (\Throwable $e) {
                $summary['errors']++;
                $this->store->setObservedState($name, 'FAILED');
                $this->store->addEvent(null, $name, 'plan.failed', null, 'FAILED', $e->getMessage());
                $summary['channels'][] = ['name' => $name, 'desired' => 'on', 'observed' => 'FAILED', 'error' => $e->getMessage()];
            }
        }

        foreach ($this->store->listChannels() as $channel) {
            $name = (string)$channel['name'];
            if (!isset($seen[$name])) {
                if (($channel['desired_state'] ?? 'off') !== 'off') {
                    $this->store->setDesiredState($name, 'off');
                    $this->supervisor->stopChannel($name);
                    $this->store->addEvent(null, $name, 'channel.missing', null, 'STOPPED', '配置已删除');
                }
            }
        }

        return $summary;
    }

    /**
     * 开启按需转码的频道名：播放活动只对这些频道有意义，避免给常驻频道每请求写一次状态库。
     *
     * @return list<string>
     */
    public function onDemandChannels(): array
    {
        $names = [];
        foreach (glob(rtrim($this->tvlistDir, '/\\') . '/*.tvlist') ?: [] as $file) {
            try {
                $config = $this->loader->loadFile($file);
            } catch (\Throwable $e) {
                continue;
            }
            if (Lifecycle::onDemand($config)) {
                $names[] = $config->name;
            }
        }
        return $names;
    }

    /**
     * T6-02：按需频道的活动判定（请求时间 + 启动预热窗口）。
     *
     * @param array<string,mixed> $channel
     * @return array{active:bool,reason:string,remaining:int,window:int}
     */
    private function activityDecision(ChannelConfig $config, array $channel): array
    {
        return Lifecycle::decide(
            (int)($channel['last_activity_at'] ?? 0),
            $this->latestTaskStart($config->name),
            Lifecycle::idleTimeoutSeconds($config),
            time()
        );
    }

    /** 最近一次“在跑或刚拉起”的任务启动时间（预热窗口用）。 */
    private function latestTaskStart(string $channel): int
    {
        $latest = 0;
        foreach ($this->store->listTasks($channel) as $task) {
            $state = (string)($task['state'] ?? '');
            if (!in_array($state, ['RUNNING', 'STARTING', 'DEGRADED', 'PENDING'], true)) {
                continue;
            }
            $run = $this->store->latestRun((string)$task['id']);
            $started = (int)($run['started_at'] ?? 0);
            if ($started > $latest) {
                $latest = $started;
            }
        }
        return $latest;
    }

    /**
     * @return array<string,mixed>
     */
    private function planToArray(TaskPlan $plan): array
    {
        return json_decode(json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', true) ?: [];
    }

    private function configErrors(ConfigException $e): string
    {
        $items = [];
        foreach ($e->errors as $error) {
            $items[] = $error->field . ': ' . $error->message;
        }
        return implode('; ', $items);
    }
}
