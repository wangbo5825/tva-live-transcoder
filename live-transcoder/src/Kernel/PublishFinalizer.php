<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * 2026-12-25：发布延迟生效 finalizer 逻辑（bin/tva-publish-finalize 调用；测试可注入）。
 *
 * 与旧脚本的差异（QA 复核）：
 * - 在发布锁内重建最新发布入口并重新 sync，避免并发保存时用旧快照覆盖新映射；
 * - 成功/失败都更新 mapping_state（applied/pending/error/error_code）与入口 apply_state；
 * - 失败写 publish.apply_failed 事件并保留失败原因，供频道列表/详情显示与重试；
 * - 写回前校验发布代次，已被后续请求取代时不再覆盖 pending 状态。
 */
final class PublishFinalizer
{
    public function __construct(
        private readonly array $config,
        private readonly StateStore $store,
        private readonly PublishRegistry $registry,
        private readonly ?PublishAccessSync $sync = null,
        private readonly ?\Closure $entryBuilder = null,
    ) {}

    /**
     * @param array<string,mixed> $payload
     * @return array{ok:bool,error:string,code:string,superseded:bool,mode:string,groups:int}
     */
    public function run(array $payload): array
    {
        $selfTest = (bool)($payload['self_test'] ?? true);
        $id = (string)($payload['id'] ?? '');
        // 调度时控制面写入的代次；队列中已被更新请求取代的 finalizer 直接跳过，避免重复重启。
        $payloadGeneration = (int)($payload['generation'] ?? 0);
        // defer 阶段返回的原始备份：失败时用它恢复发布前片段，而不是重新备份已写入的新片段。
        $originalBackup = (string)($payload['backup'] ?? '');
        $root = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\');
        $lockFile = $root . '/var/state/publish-finalize.lock';
        if (!is_dir(dirname($lockFile))) {
            @mkdir(dirname($lockFile), 0700, true);
        }
        $lock = @fopen($lockFile, 'c');
        if (is_resource($lock)) {
            @flock($lock, LOCK_EX);
        }
        try {
            $currentGeneration = $this->registry->generation();
            if ($payloadGeneration > 0 && $currentGeneration > $payloadGeneration) {
                // 已有更新的发布请求入队/完成：本次不再 apply/restart（其状态由新 finalizer 写入）。
                return ['ok' => true, 'error' => '', 'code' => '', 'superseded' => true, 'mode' => '', 'groups' => 0];
            }
            $generation = $payloadGeneration > 0 ? $payloadGeneration : $currentGeneration;
            $publishSettings = PublishSettings::resolve($this->registry->settings());
            $entries = $this->entryBuilder !== null
                ? (array)($this->entryBuilder)($this->registry, $publishSettings)
                : (new PublishEntryBuilder($this->config, $this->store, $this->registry))
                    ->build($this->registry->all(), null, true);
            $sync = $this->sync ?? new PublishAccessSync($this->config);
            $sync->setRollbackBackup($originalBackup);
            // 失败回滚前确认发布代次未变；已被后续请求取代时让新 finalizer 基于最新片段处理。
            $sync->setRollbackGuard(function () use ($generation): bool {
                return $this->registry->generation() === $generation;
            });
            try {
                $result = $sync->sync($entries, $selfTest, false, $publishSettings);
            } catch (\Throwable $e) {
                return $this->fail($e, $id, $entries, $generation, $publishSettings);
            }
            if ($this->registry->generation() !== $generation) {
                return [
                    'ok' => true, 'error' => '', 'code' => '', 'superseded' => true,
                    'mode' => (string)($result['mode'] ?? ''), 'groups' => (int)($result['groups'] ?? 0),
                ];
            }
            $this->registry->saveMappingState([
                'applied' => true,
                'pending' => false,
                'at' => time(),
                'error' => '',
                'error_code' => '',
                'stream_port' => (int)($publishSettings['port'] ?? 0),
                'stream_site' => (string)($result['stream_site'] ?? ''),
                'groups' => (int)($result['groups'] ?? 0),
                'generation' => $generation,
            ]);
            $entryIds = [];
            foreach ($entries as $entry) {
                if (is_array($entry) && (string)($entry['id'] ?? '') !== '') {
                    $entryIds[(string)$entry['id']] = true;
                }
            }
            foreach ($this->registry->all() as $entry) {
                $entryId = (string)($entry['id'] ?? '');
                if ($entryId === $id || isset($entryIds[$entryId]) || !empty($entry['auto_publish'])) {
                    $this->registry->upsert(array_merge($entry, [
                        'apply_state' => 'applied',
                        'applied_at' => time(),
                        'apply_mode' => (string)($result['mode'] ?? ''),
                        'apply_error' => '',
                    ]));
                }
            }
            $channel = $this->channelForId($id, $entries);
            $this->store->addEvent(
                null,
                $channel,
                'publish.applied',
                'applying',
                'applied',
                'control',
                'id=' . $id . ' mode=' . (string)($result['mode'] ?? '') . ' groups=' . (int)($result['groups'] ?? 0)
            );
            $this->store->addEvent(
                null,
                '',
                'publish.mapping_applied',
                'applying',
                'applied',
                'control',
                'id=' . $id . ' groups=' . (int)($result['groups'] ?? 0)
            );
            return [
                'ok' => true, 'error' => '', 'code' => '', 'superseded' => false,
                'mode' => (string)($result['mode'] ?? ''), 'groups' => (int)($result['groups'] ?? 0),
            ];
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed> $publishSettings
     * @return array{ok:bool,error:string,code:string,superseded:bool,mode:string,groups:int}
     */
    private function fail(\Throwable $e, string $id, array $entries, int $generation, array $publishSettings): array
    {
        $code = $e instanceof PublishAccessException ? $e->errorCode : 'publish.apply_failed';
        $message = $e->getMessage();
        if ($this->registry->generation() !== $generation) {
            // 已有更新的发布请求在排队/执行：保留其 pending 状态，由新的 finalizer 写结果。
            $this->store->addEvent(null, '', 'publish.apply_failed', 'applying', 'failed', 'control', 'code=' . $code . ' ' . $message);
            return ['ok' => false, 'error' => $message, 'code' => $code, 'superseded' => true, 'mode' => '', 'groups' => 0];
        }
        $this->registry->saveMappingState([
            'applied' => false,
            'pending' => false,
            'at' => time(),
            'error' => $message,
            'error_code' => $code,
            'stream_port' => (int)($publishSettings['port'] ?? 0),
            'stream_site' => '',
            'groups' => 0,
            'generation' => $generation,
        ]);
        $entryIds = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && (string)($entry['id'] ?? '') !== '') {
                $entryIds[(string)$entry['id']] = true;
            }
        }
        $channels = [];
        foreach ($this->registry->all() as $entry) {
            $entryId = (string)($entry['id'] ?? '');
            if ($entryId === $id || isset($entryIds[$entryId]) || !empty($entry['auto_publish'])) {
                $channel = (string)($entry['channel'] ?? '');
                if ($channel !== '') {
                    $channels[$channel] = true;
                }
                $this->registry->upsert(array_merge($entry, [
                    'apply_state' => 'failed',
                    'apply_error' => $message,
                ]));
            }
        }
        $idChannel = $this->channelForId($id, $entries);
        if ($idChannel !== '') {
            $channels[$idChannel] = true;
        }
        foreach (array_keys($channels) as $channel) {
            $this->store->addEvent(null, (string)$channel, 'publish.apply_failed', 'applying', 'failed', 'control', 'code=' . $code . ' ' . $message);
        }
        $this->store->addEvent(null, '', 'publish.apply_failed', 'applying', 'failed', 'control', 'code=' . $code . ' ' . $message);
        return ['ok' => false, 'error' => $message, 'code' => $code, 'superseded' => false, 'mode' => '', 'groups' => 0];
    }

    /**
     * @param list<array<string,mixed>> $entries
     */
    private function channelForId(string $id, array $entries): string
    {
        foreach ($entries as $entry) {
            if (is_array($entry) && (string)($entry['id'] ?? '') === $id) {
                return (string)($entry['channel'] ?? '');
            }
        }
        $entry = $this->registry->find($id);
        return is_array($entry) ? (string)($entry['channel'] ?? '') : '';
    }
}
