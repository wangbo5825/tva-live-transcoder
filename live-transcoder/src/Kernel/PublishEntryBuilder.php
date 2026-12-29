<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * 2026-12-25：发布入口构建（ControlServer 与 tva-publish-finalize 共用）。
 *
 * 自动入口的路径/目标由当前频道配置 + 发布设置重新派生；手动入口沿用注册表；
 * finalizer 在发布锁内重建最新入口，避免并发保存时用旧快照覆盖新映射。
 */
final class PublishEntryBuilder
{
    public function __construct(
        private readonly array $config,
        private readonly StateStore $store,
        private readonly PublishRegistry $registry,
    ) {}

    /**
     * 构建本次站点片段/规则所需的完整入口（registry 手动入口 + 当前设置派生的映射）。
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    public function build(array $entries, ?array $publishSettings = null, bool $includeMapping = true): array
    {
        $settings = $publishSettings !== null
            ? PublishSettings::resolve($publishSettings)
            : PublishSettings::resolve($this->registry->settings());
        $base = $this->enrich($entries, $settings);
        // 自动入口不再作为固定 base：统一由 mappingEntries 按当前设置派生，避免设置变更后
        // 旧自动入口与新映射同时存在（重复 handle_path / 旧路径残留）。
        $base = array_values(array_filter($base, static fn (array $e): bool => empty($e['auto_publish']) && empty($e['mapping'])));
        if (!$includeMapping) {
            return $this->enrich($base, $settings);
        }
        $mappingEntries = PublishMapping::mappingEntries(
            $this->config,
            $settings,
            $this->channelList(),
            $this->registry->all(),
            $this->registry->suppressedChannels()
        );
        return $this->enrich(array_merge($base, $mappingEntries), $settings);
    }

    /**
     * 补齐发布入口的 channel_id / target / 规范 URL，兼容历史条目。
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    private function enrich(array $entries, array $settings): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $channel = (string)($entry['channel'] ?? '');
            if ($channel !== '' && empty($entry['mapping'])) {
                if (!ChannelId::isValid((string)($entry['channel_id'] ?? ''))) {
                    $entry['channel_id'] = $this->channelIdFor($channel);
                }
                $info = $this->targetInfo($channel, (string)($entry['output'] ?? ''), $settings);
                if ((string)($entry['target'] ?? '') === '') {
                    $entry['target'] = $info['target'];
                }
                if ((string)($entry['segment'] ?? '') === '') {
                    $entry['segment'] = $info['segment'];
                }
                $mode = (string)($entry['mode'] ?? '');
                $channelId = (string)($entry['channel_id'] ?? '');
                if ($channelId !== '' && in_array($mode, ['frampp-subpath', 'root-compat', 'live-path'], true)) {
                    $dash = strtoupper((string)($entry['kind'] ?? 'HLS')) === 'DASH';
                    $suffix = $dash ? 'manifest.mpd' : 'playlist.m3u8';
                    if ($mode === 'frampp-subpath') {
                        // 2026-12-25：自动发布入口使用服务访问缺省前缀（如 /afc1），
                        // 已保存的合法子路径必须保留；仅历史缺 path 的入口回落 /live/<id>。
                        $stored = trim((string)($entry['path'] ?? ''));
                        $base = ($stored !== '' && str_starts_with($stored, '/') && !str_contains($stored, '..'))
                            ? rtrim($stored, '/')
                            : '/live/' . $channelId;
                        $entry['path'] = $base;
                        $entry['url'] = (string)($entry['url'] ?? '') !== '' && str_starts_with((string)($entry['url'] ?? ''), $base . '/')
                            ? (string)$entry['url']
                            : $base . '/' . $suffix;
                    } elseif ($mode === 'root-compat') {
                        $base = '/' . $channelId;
                        $entry['path'] = $base;
                        $entry['url'] = $base . '/' . $suffix;
                    } else {
                        // 旧 live-path：/live/<id>.m3u8（DASH .mpd）兼容别名。
                        $entry['path'] = '/live/' . $channelId;
                        $entry['url'] = '/live/' . $channelId . ($dash ? '.mpd' : '.m3u8');
                    }
                }
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * 频道发布 ID：优先状态库里的 channel_id，非法/缺失时按规则派生。
     */
    public function channelIdFor(string $channel): string
    {
        $row = $this->store->getChannel($channel);
        $id = (string)($row['channel_id'] ?? '');
        if ($id !== '' && ChannelId::isValid($id)) {
            return $id;
        }
        $taken = [];
        foreach ($this->store->listChannels() as $existing) {
            $existingId = (string)($existing['channel_id'] ?? '');
            if ($existingId !== '') {
                $taken[$existingId] = true;
            }
        }
        return ChannelId::derive($channel, static fn (string $candidate): bool => isset($taken[$candidate]));
    }

    /**
     * @return array{target:string,segment:string}
     */
    private function targetInfo(string $channel, string $outputName, array $settings): array
    {
        $path = rtrim((string)($this->config['paths']['tvlist'] ?? ''), '/\\') . '/' . $channel . '.tvlist';
        if (!is_file($path)) {
            return ['target' => '', 'segment' => ''];
        }
        try {
            $config = (new ConfigLoader())->loadFile($path);
        } catch (\Throwable $e) {
            return ['target' => '', 'segment' => ''];
        }
        $channelId = $this->channelIdFor($channel);
        $info = PublishMapping::targetInfo($this->config, $settings, $channelId, $config->data, $outputName);
        return ['target' => (string)$info['target'], 'segment' => (string)$info['segment']];
    }

    /**
     * @return list<array{channel:string,channel_id:string,data:array<string,mixed>}>
     */
    private function channelList(): array
    {
        $out = [];
        $loader = new ConfigLoader();
        $dir = (string)($this->config['paths']['tvlist'] ?? '');
        foreach (ChannelName::tvlistFiles($dir) as $file) {
            $name = basename($file, '.tvlist');
            try {
                $config = $loader->loadFile($file);
            } catch (\Throwable $e) {
                continue;
            }
            $out[] = ['channel' => $name, 'channel_id' => $this->channelIdFor($name), 'data' => $config->data];
        }
        return $out;
    }
}
