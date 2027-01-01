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
        private RuntimeContext $context,
        private readonly string $tvlistDir,
        private readonly bool $skipPreflight = false,
    ) {}

    /**
     * T4-77：运行设置（log_ffmpeg_level/log_ffmpeg_full）保存后，于下一次计划/对账时
     * 读取 config/runtime.json 生效（无需重启守护进程）；频道级覆盖由配置决定。
     */
    private function refreshRuntimeLogSettings(): void
    {
        $this->context = App::withRuntimeLogSettings($this->context, dirname(rtrim($this->tvlistDir, '/\\')));
    }

    public function loadChannel(string $name): ChannelConfig
    {
        if (!ChannelName::isValid($name)) {
            throw new \RuntimeException("频道名不合法: {$name}");
        }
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
        $this->refreshRuntimeLogSettings();
        $config = $this->loadChannel($name);
        $config = $this->withActiveSource($config);
        $planContext = $this->context->withChannelId($this->ensureChannelId($name));
        $plan = $this->planner->plan($config, $planContext);
        $preflight = $this->preflight->run($plan, $planContext, $this->skipPreflight);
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
    public function planRaw(string $name, string $raw, bool $runPreflight = false, ?string $channelId = null): array
    {
        if (!ChannelName::isValid($name)) {
            throw new \RuntimeException('频道名只能包含字母、数字、点、下划线和短横线，且以字母或数字开头，最长 128 字符');
        }
        $this->refreshRuntimeLogSettings();
        $config = $this->loader->loadString($raw, $name);
        // 2026-12-28：保存前预演也使用最终 channel_id（显式指定/已入库/名称派生），follow 目录才与入库一致。
        $resolvedId = ($channelId !== null && ChannelId::isValid($channelId)) ? $channelId : $this->ensureChannelId($name);
        $planContext = $this->context->withChannelId($resolvedId);
        $plan = $this->planner->plan($config, $planContext);
        // W70/T4-46：新建 tmpfs 频道做容量准入（已有频道编辑不拦；启动时由 reconcile 再判）。
        if (!is_file($this->channelPath($name))) {
            $admissionError = $this->tmpfsAdmissionError($config, $resolvedId);
            if ($admissionError !== null) {
                throw new \RuntimeException($admissionError);
            }
        }
        $preflight = $runPreflight
            ? $this->preflight->run($plan, $planContext, $this->skipPreflight)
            : [];
        return ['config' => $config, 'plan' => $plan, 'preflight' => $preflight];
    }

    private function channelPath(string $name): string
    {
        if (!ChannelName::isValid($name)) {
            throw new \RuntimeException("频道名不合法: {$name}");
        }
        return rtrim($this->tvlistDir, '/\\') . DIRECTORY_SEPARATOR . $name . '.tvlist';
    }

    /**
     * W70/T4-46：tmpfs 准入检查（创建/启动时）。
     *
     * 公式：可容纳频道数上限 capacity = floor(挂载总量 × 90% / 本频道 storage.maxBytes)；
     * 同挂载已有 tmpfs 频道数（不含本频道）达到上限、或使用率 ≥95% 时拒绝，返回明确原因。
     */
    /** T4-80~T4-82：全局 storage 配置片段（来自 RuntimeContext::storage）；2026-12-28 同时带 paths 供 follow 解析。 */
    private function appStorageConfig(): array
    {
        return [
            'storage' => (array)($this->context->storage ?? []),
            'paths' => (array)($this->context->paths ?? []),
        ];
    }

    /**
     * @return list<array{mount:string,root:string,legacy:bool}>
     */
    private function memoryOutputsFor(ChannelConfig $config, string $channelId): array
    {
        return \Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($this->appStorageConfig(), $config->data, $channelId);
    }

    /**
     * 1.0.5：频道停止/停用（desired_state=off）时清理该频道唯一归属的预览图片（保留目录、只清顶层图片）。
     * 共享目录（显式 preview.path 或输出目录被其它频道共用）跳过；重复对账幂等；失败由调用方吞掉不阻断对账。
     *
     * @return array{deleted:int,bytes:int,skipped:bool,reason:string}
     */
    private function cleanupPreviewImagesForOffChannel(ChannelConfig $config, string $channelId): array
    {
        $data = $config->data;
        $mediaRoot = (string)($this->context->paths['media'] ?? '');
        $appConfig = ['paths' => (array)$this->context->paths, 'storage' => (array)($this->context->storage ?? [])];
        $publishSettings = PreviewPaths::publishSettingsFor($appConfig);
        $dir = PreviewPaths::resolveImageDir(
            $config->name,
            $channelId,
            $data,
            $this->store->listTasks($config->name),
            $mediaRoot,
            $appConfig,
            $publishSettings
        );
        if ($dir === '') {
            return ['deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'no_dir'];
        }
        if (!PreviewPaths::hasPreviewImages($dir)) {
            return ['deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'no_images'];
        }
        $others = [];
        foreach (ChannelName::tvlistFiles($this->tvlistDir) as $file) {
            $other = basename($file, '.tvlist');
            if ($other !== '' && $other !== $config->name) {
                $others[] = $other;
            }
        }
        $shared = PreviewPaths::sharedWith(
            $config->name,
            $dir,
            $others,
            function (string $other): array {
                try {
                    return $this->loader->loadFile(
                        rtrim($this->tvlistDir, '/\\') . DIRECTORY_SEPARATOR . $other . '.tvlist'
                    )->data;
                } catch (\Throwable $e) {
                    return [];
                }
            },
            function (string $other): string {
                $row = $this->store->getChannel($other);
                $id = is_array($row) ? (string)($row['channel_id'] ?? '') : '';
                return $id !== '' ? $id : ChannelIdResolver::suggest($this->store, $this->tvlistDir, $other);
            },
            $mediaRoot,
            $appConfig,
            $publishSettings,
            fn (string $other): array => $this->store->listTasks($other)
        );
        if ($shared !== '') {
            return ['deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'shared', 'shared_with' => $shared];
        }
        $clean = (new \Streaming\Infrastructure\CleanupManager($this->store))
            ->cleanPreviewDirectory($dir, 0, null, true, true);
        if ($clean['deleted'] > 0) {
            $tasks = $this->store->listTasks($config->name);
            $taskId = null;
            foreach ($tasks as $task) {
                if (strtolower((string)($task['output_kind'] ?? '')) === 'preview') {
                    $taskId = (string)($task['id'] ?? '') ?: null;
                    break;
                }
            }
            if ($taskId === null) {
                foreach ($tasks as $task) {
                    if ((string)($task['role'] ?? '') === 'main') {
                        $taskId = (string)($task['id'] ?? '') ?: null;
                        break;
                    }
                }
            }
            $this->store->addEvent(
                $taskId,
                $config->name,
                'storage.preview_sweep',
                null,
                null,
                'preview_sweep',
                sprintf('deleted=%d bytes=%d retention=all reason=stop', $clean['deleted'], $clean['bytes'])
            );
        }
        return ['deleted' => $clean['deleted'], 'bytes' => $clean['bytes'], 'skipped' => false, 'reason' => 'cleaned'];
    }

    private function channelHasActiveTask(string $channel): bool
    {
        foreach ($this->store->listTasks($channel) as $task) {
            if (in_array(strtoupper((string)($task['state'] ?? '')), ['RUNNING', 'STARTING', 'DEGRADED'], true)) {
                return true;
            }
        }
        return false;
    }

    private function tmpfsAdmissionError(ChannelConfig $config, ?string $channelId = null): ?string
    {
        $type = strtolower(trim((string)$config->get('storage.type', 'disk')));
        $memory = \Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs(
            $this->appStorageConfig(),
            $config->data,
            $channelId !== null && ChannelId::isValid($channelId) ? $channelId : $this->ensureChannelId($config->name)
        );
        if ($type !== 'tmpfs' && $memory === []) {
            return null;
        }
        $maxBytes = (int)$config->get('storage.maxBytes', 0);
        if ($maxBytes <= 0) {
            return null; // 配置校验会给出 storage.maxBytes 字段错误
        }
        $dir = $memory !== [] ? $memory[0]['root'] : $this->storageDirOf($config);
        if ($dir === null) {
            return null;
        }
        $usage = \Streaming\Infrastructure\StorageGuard::usage($dir);
        if ($usage === null) {
            return null;
        }
        $mount = \Streaming\Infrastructure\StorageGuard::mountPoint($dir);
        $existing = 0;
        foreach (ChannelName::tvlistFiles($this->tvlistDir) as $file) {
            $otherName = basename($file, '.tvlist');
            if ($otherName === $config->name) {
                continue;
            }
            try {
                $other = $this->loader->loadFile($file);
            } catch (\Throwable $e) {
                continue;
            }
            $otherMemory = \Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs(
                $this->appStorageConfig(),
                $other->data,
                $this->ensureChannelId($other->name)
            );
            $otherType = strtolower(trim((string)$other->get('storage.type', 'disk')));
            if ($otherType !== 'tmpfs' && $otherMemory === []) {
                continue;
            }
            $otherDir = $otherMemory !== [] ? $otherMemory[0]['root'] : $this->storageDirOf($other);
            if ($otherDir === null) {
                continue;
            }
            if (\Streaming\Infrastructure\StorageGuard::mountPoint($otherDir) === $mount) {
                $existing++;
            }
        }
        $admission = \Streaming\Infrastructure\StorageGuard::admit($usage['total'], $usage['used'], $maxBytes, $existing);
        return $admission['ok'] ? null : $admission['reason'];
    }

    /** 频道存储目录：storage.root 优先，否则第一个 hls/dash/image2 输出路径，最后回落到媒体根目录。 */
    private function storageDirOf(ChannelConfig $config): ?string
    {
        $root = trim((string)$config->get('storage.root', ''));
        if ($root !== '') {
            return $root;
        }
        foreach ((array)$config->get('outputs', []) as $output) {
            if (!is_array($output)) {
                continue;
            }
            $type = strtolower((string)($output['type'] ?? ''));
            if (!in_array($type, ['hls', 'dash', 'image2'], true)) {
                continue;
            }
            $path = trim((string)($output['path'] ?? ''));
            if ($path !== '') {
                return $path;
            }
        }
        $media = trim((string)($this->context->paths['media'] ?? ''));
        return $media !== '' ? $media : null;
    }

    /**
     * @return array<string,mixed>
     */
    public function reconcileOnce(int $maxSpawn = 3): array
    {
        $this->refreshRuntimeLogSettings();
        $budget = $maxSpawn;
        $summary = ['channels' => [], 'spawned' => 0, 'stopped' => 0, 'errors' => 0];
        $seen = [];

        $files = ChannelName::tvlistFiles($this->tvlistDir);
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
                    // T4-82：禁用/停止时清空内存输出目录内容（目录保留；重启不触发）。
                    foreach ($this->memoryOutputsFor($config, $channelId) as $memOut) {
                        \Streaming\Infrastructure\TmpfsManager::clearChannelDir($this->appStorageConfig(), $memOut['mount'], $channelId, (string)($memOut['root'] ?? ''));
                    }
                    // 2026-12-31（1.0.5）：停止/停用频道时清理该频道预览图片（保留目录；共享目录跳过；幂等）。
                    try {
                        $this->cleanupPreviewImagesForOffChannel($config, $channelId);
                    } catch (\Throwable $e) {
                        // 预览图片清理失败不阻断对账。
                    }
                    $summary['stopped'] += $result['stopped'];
                    $summary['channels'][] = ['name' => $name, 'desired' => 'off', 'observed' => 'STOPPED', 'error' => null];
                    continue;
                }

                // W70/T4-46：内存盘 95% 保护暂停的频道——保持停止，等 Guard 在回落后清除标记（storage.resume）再自动拉起。
                if ((int)($channel['storage_paused'] ?? 0) === 1) {
                    $this->supervisor->stopChannel($config->name);
                    $this->store->setObservedState($config->name, 'PAUSED');
                    $summary['channels'][] = ['name' => $name, 'desired' => 'on', 'observed' => 'PAUSED', 'error' => null];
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

                // W70/T4-46：tmpfs 启动准入（余量不足或使用率 ≥95% 时拒绝拉起，明确记录原因，不静默）。
                // 已在运行的频道不在这里拦（由 guardTmpfs 在 95% 时按优先级暂停），避免反复写拒绝事件。
                $hasActiveTask = false;
                foreach ($this->store->listTasks($config->name) as $existingTask) {
                    if (in_array(strtoupper((string)($existingTask['state'] ?? '')), ['RUNNING', 'STARTING', 'DEGRADED'], true)) {
                        $hasActiveTask = true;
                        break;
                    }
                }
                $admissionError = $hasActiveTask ? null : $this->tmpfsAdmissionError($config, $channelId);
                if ($admissionError !== null) {
                    $previous = (string)($channel['observed_state'] ?? '');
                    if ($previous !== 'PAUSED') {
                        $this->store->addEvent(
                            null,
                            $config->name,
                            'storage.admission_denied',
                            $previous === '' ? null : $previous,
                            'PAUSED',
                            'tmpfs',
                            $admissionError
                        );
                    }
                    $this->store->setObservedState($config->name, 'PAUSED');
                    $summary['channels'][] = ['name' => $name, 'desired' => 'on', 'observed' => 'PAUSED', 'error' => $admissionError];
                    continue;
                }

                // T4-80：启动/preflight 复检内存输出——挂载丢失/只读/不可写 → FAILED storage.tmpfs.unavailable（不静默写盘）；
                // 目录缺失（容器重启后 tmpfs 清空）自动重建并写 storage.tmpfs.prepared。
                $memoryOutputs = $this->memoryOutputsFor($config, $channelId);
                if ($memoryOutputs !== []) {
                    $memError = '';
                    foreach ($memoryOutputs as $memOut) {
                        if ($memOut['legacy'] && \Streaming\Infrastructure\StorageGuard::isTmpfs($memOut['root']) !== true) {
                            continue; // 0.6.2 兼容：旧 storage.type=tmpfs 配置沿用原目录
                        }
                        if (\Streaming\Infrastructure\StorageGuard::isTmpfs($memOut['mount']) !== true
                            || !is_dir($memOut['mount']) || !is_writable($memOut['mount'])) {
                            $memError = 'storage.tmpfs.unavailable: 内存盘挂载丢失或不可写: ' . $memOut['mount'];
                            break;
                        }
                        $prep = \Streaming\Infrastructure\TmpfsManager::prepareChannelDir($this->appStorageConfig(), $memOut['mount'], $channelId);
                        if (!$prep['ok']) {
                            $code = $prep['code'] !== '' ? $prep['code'] : 'storage.tmpfs.unavailable';
                            $memError = $code . ': ' . $prep['error'];
                            break;
                        }
                        if ($prep['created']) {
                            $this->store->addEvent(
                                null,
                                $config->name,
                                'storage.tmpfs.prepared',
                                null,
                                null,
                                'rebuild',
                                sprintf('mount=%s dir=%s created=1', $memOut['mount'], (string)$prep['dir'])
                            );
                        }
                    }
                    if ($memError !== '') {
                        $this->supervisor->stopChannel($config->name);
                        $this->store->setObservedState($config->name, 'FAILED');
                        $this->store->addEvent(null, $config->name, 'storage.tmpfs.unavailable', 'on', 'FAILED', 'storage.tmpfs.unavailable', $memError);
                        $summary['errors']++;
                        $summary['channels'][] = ['name' => $name, 'desired' => 'on', 'observed' => 'FAILED', 'error' => $memError];
                        continue;
                    }
                    // T4-82：频道启动前先跑一次内存输出兜底清理。
                    if (!$this->channelHasActiveTask($config->name)) {
                        try {
                            (new \Streaming\Infrastructure\CleanupManager($this->store))->sweepSegments(time(), $config->name, true);
                        } catch (\Throwable $e) {
                            // 清理失败不阻塞启动
                        }
                    }
                }

                $config = $this->withActiveSource($config);
                $planContext = $this->context->withChannelId($channelId);
                $plan = $this->planner->plan($config, $planContext);
                $this->preflight->run($plan, $planContext, $this->skipPreflight);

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
        foreach (ChannelName::tvlistFiles($this->tvlistDir) as $file) {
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
