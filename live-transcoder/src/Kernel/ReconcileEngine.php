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
        $plan = $this->planner->plan($config, $this->context);
        $preflight = $this->preflight->run($plan, $this->context, $this->skipPreflight);
        return ['config' => $config, 'plan' => $plan, 'preflight' => $preflight];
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

                $plan = $this->planner->plan($config, $this->context);
                $this->preflight->run($plan, $this->context, $this->skipPreflight);

                if ($this->store->latestPlanDigest($config->name) !== $config->digest) {
                    $this->store->savePlanSnapshot($config->name, $config->digest, $this->planToArray($plan));
                }

                $result = $this->supervisor->reconcileChannel($channel, $config, $plan, $budget);
                $this->store->setObservedState($config->name, $result['status']);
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
