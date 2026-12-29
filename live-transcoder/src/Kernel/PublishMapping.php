<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * T4-87：服务访问「前缀 → 存储根」映射计算。
 *
 * 输入频道输出目录（tvlist 数据）与 publish 设置，输出：
 * - 每个频道/输出在缺省路径与额外前缀下是否暴露及 URL；
 * - 供站点片段使用的合成映射入口（mode=frampp-subpath，path=<前缀>/<channel_id>）；
 * - 修改映射前后的受影响频道/输出与新旧 URL。
 */
final class PublishMapping
{
    /** @param array<string,mixed> $appConfig @param array<string,mixed> $settings */
    public static function prefixes(array $settings): array
    {
        $resolved = PublishSettings::resolve($settings);
        $out = [['prefix' => $resolved['defaultPath'], 'root' => $resolved['root']]];
        foreach ($resolved['aliases'] as $alias) {
            $out[] = ['prefix' => $alias['prefix'], 'root' => $alias['root']];
        }
        return $out;
    }

    /**
     * 频道的 HLS/DASH 输出目录（与 B 批计划规则一致；缺省不存在的目录也能推导）。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $data tvlist 解析数据（outputs/storage）
     * @return list<array{name:string,type:string,kind:string,abr:bool,target:string,mode:string}>
     */
    public static function outputs(array $appConfig, array $data, string $channelId, array $settings = []): array
    {
        $storage = is_array($data['storage'] ?? null) ? $data['storage'] : [];
        $channelTmpfs = strtolower((string)($storage['type'] ?? 'disk')) === 'tmpfs';
        $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
        $storageConfig = ['storage' => is_array($appConfig['storage'] ?? null) ? $appConfig['storage'] : []];
        $tmpfsCfgSettings = \Streaming\Infrastructure\TmpfsManager::settings($storageConfig);
        $detect = null;
        $out = [];
        foreach ((array)($data['outputs'] ?? []) as $index => $output) {
            if (!is_array($output)) {
                continue;
            }
            $type = strtolower((string)($output['type'] ?? ''));
            if (!in_array($type, ['hls', 'dash'], true)) {
                continue;
            }
            $st = is_array($output['storage'] ?? null) ? $output['storage'] : [];
            $declared = strtolower(trim((string)($st['mode'] ?? '')));
            $mode = $declared !== '' ? $declared : ($channelTmpfs ? 'memory' : 'disk');
            $declaredPathMode = strtolower(trim((string)($output['pathMode'] ?? '')));
            $explicitDir = trim((string)($output['path'] ?? '')) !== '' || trim((string)($st['root'] ?? '')) !== '';
            $follows = $declaredPathMode === 'follow';
            $target = '';
            if ($follows) {
                $ft = PublishSettings::followTarget($appConfig, $settings, $channelId);
                $target = $ft['root'];
                $mode = $ft['mode'];
            } else {
                $target = trim((string)($output['path'] ?? ''));
                if ($target === '') {
                    $target = trim((string)($st['root'] ?? ''));
                }
            }
            if ($target === '' && !$follows) {
                if ($mode === 'memory') {
                    $mount = trim((string)($st['mount'] ?? ''));
                    if ($mount === '') {
                        $detect ??= \Streaming\Infrastructure\TmpfsManager::detect($storageConfig);
                        $mount = (string)($detect['default'] ?? '');
                    }
                    if ($mount !== '') {
                        $target = rtrim($mount, '/') . '/' . $tmpfsCfgSettings['serviceRoot'] . '/' . $channelId;
                    } elseif ($channelTmpfs && trim((string)($storage['root'] ?? '')) !== '') {
                        $target = rtrim((string)$storage['root'], '/\\') . '/' . $channelId;
                    }
                } elseif ($media !== '') {
                    $target = $media . ($declared === 'disk' ? '/hls/' : '/') . $channelId;
                }
            }
            if ($target === '') {
                continue;
            }
            $abbr = is_array($output['abr'] ?? null) && !empty($output['abr']['enabled']);
            // W90：follow 输出落在内存盘且未显式配置 maxBytes 时，按快速创建同公式派生默认配额（只读展示，不写回 tvlist）。
            $storageData = is_array($data['storage'] ?? null) ? $data['storage'] : [];
            $explicitSet = array_key_exists('maxBytes', $storageData);
            $explicitMax = (int)($storageData['maxBytes'] ?? 0);
            $effectiveMax = $explicitMax;
            $derivedMax = false;
            if ($follows && $mode === 'memory' && (!$explicitSet || $explicitMax <= 0)) {
                $mountBase = (string)($ft['mount'] ?? '');
                $freeBytes = $mountBase !== '' ? (int)@disk_free_space($mountBase) : 0;
                if ($freeBytes > 0) {
                    $effectiveMax = (int)min(1073741824, floor($freeBytes * 0.5));
                    $effectiveMax = max(min($effectiveMax, (int)floor($freeBytes * 0.8)), min(16777216, (int)floor($freeBytes * 0.8)));
                    $derivedMax = true;
                }
            }
            $out[] = [
                'name' => (string)($output['name'] ?? ('out' . ((int)$index + 1))),
                'type' => $type,
                'kind' => strtoupper($type),
                'abr' => $abbr,
                'target' => rtrim($target, '/\\'),
                'segment' => (string)($output['segment'] ?? ''),
                'mode' => $mode,
                'followsDefault' => $follows,
                'effectiveMaxBytes' => $effectiveMax,
                'derivedMaxBytes' => $derivedMax,
            ];
        }
        return $out;
    }

    /**
     * 解析频道某个 HLS/DASH 输出的实际目录/切片时长/类型（含 follow 与存储根推导）。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $data
     * @return array{name:string,target:string,segment:string,type:string,mode:string}
     */
    public static function targetInfo(array $appConfig, array $settings, string $channelId, array $data, string $outputName = ''): array
    {
        foreach (self::outputs($appConfig, $data, $channelId, $settings) as $out) {
            if ($outputName !== '' && (string)$out['name'] !== $outputName) {
                continue;
            }
            return [
                'name' => (string)$out['name'],
                'target' => (string)$out['target'],
                'segment' => (string)($out['segment'] ?? ''),
                'type' => (string)$out['type'],
                'mode' => (string)$out['mode'],
            ];
        }
        return ['name' => '', 'target' => '', 'segment' => '', 'type' => '', 'mode' => ''];
    }

    /**
     * auto 根的基准目录：内存输出 = 探测到的内存盘 serviceRoot 目录（或其父级频道目录的父级），磁盘 = <media>/hls 或 <media>。
     *
     * @param array<string,mixed> $appConfig
     * @param array{target:string,mode:string} $output
     */
    public static function autoBase(array $appConfig, array $output, string $channelId): ?string
    {
        $target = rtrim((string)$output['target'], '/\\');
        if ($target === '') {
            return null;
        }
        $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
        if ($media !== '' && \Streaming\Infrastructure\TmpfsManager::pathWithin($target, $media)) {
            $hls = $media . '/hls';
            if (\Streaming\Infrastructure\TmpfsManager::pathWithin($target, $hls) && $target !== $hls) {
                return $hls;
            }
            if ($target !== $media) {
                return $media;
            }
        }
        $storageConfig = ['storage' => is_array($appConfig['storage'] ?? null) ? $appConfig['storage'] : []];
        $detect = \Streaming\Infrastructure\TmpfsManager::detect($storageConfig);
        foreach ((array)($detect['mounts'] ?? []) as $entry) {
            if (!is_array($entry) || empty($entry['writable'])) {
                continue;
            }
            $mount = rtrim((string)$entry['mount'], '/');
            $serviceDir = $mount . '/' . $detect['serviceRoot'];
            if ($target !== $serviceDir && \Streaming\Infrastructure\TmpfsManager::pathWithin($target, $serviceDir)) {
                return $serviceDir;
            }
        }
        return null;
    }

    /**
     * 频道各输出在缺省路径与额外前缀下的暴露结果。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $data
     * @return array{channel_id:string,outputs:list<array{name:string,type:string,kind:string,target:string,exposed:bool,custom:bool,urls:list<string>}>,urls:list<string>,custom:bool}
     */
    public static function exposureForChannel(array $appConfig, array $settings, string $channelId, array $data): array
    {
        $prefixes = self::prefixes($settings);
        $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
        $outputs = [];
        $allUrls = [];
        $anyCustom = false;
        foreach (self::outputs($appConfig, $data, $channelId, $settings) as $out) {
            $target = $out['target'];
            $urls = [];
            $matchedPrefix = null;
            $matchedRoot = null;
            $matchedType = null;
            foreach ($prefixes as $mapping) {
                $base = $mapping['root'] === 'auto'
                    ? self::autoBase($appConfig, $out, $channelId)
                    : rtrim((string)$mapping['root'], '/\\');
                if ($base === null || $base === '') {
                    continue;
                }
                if ($target === $base || !\Streaming\Infrastructure\TmpfsManager::pathWithin($target, $base)) {
                    continue;
                }
                $suffix = $out['kind'] === 'DASH' ? 'manifest.mpd' : ($out['abr'] ? 'master.m3u8' : 'playlist.m3u8');
                $urls[] = PublishSettings::basePath((string)$mapping['prefix'], $channelId) . '/' . $suffix;
                if ($matchedPrefix === null) {
                    $matchedPrefix = (string)$mapping['prefix'];
                    $matchedRoot = $base;
                    $inMedia = $media !== '' && \Streaming\Infrastructure\TmpfsManager::pathWithin((string)$mapping['root'], $media);
                    $matchedType = $mapping['root'] === 'auto'
                        ? ($out['mode'] === 'memory' ? 'memory' : 'disk')
                        : ($inMedia ? 'disk' : (\Streaming\Infrastructure\StorageGuard::isTmpfs((string)$mapping['root']) === true ? 'memory' : 'custom'));
                }
            }
            $urls = array_values(array_unique($urls));
            $exposed = $urls !== [];
            if (!$exposed) {
                $anyCustom = true;
            }
            $allUrls = array_merge($allUrls, $urls);
            $serviceAccess = [
                'followsDefault' => (bool)($out['followsDefault'] ?? false),
                'inServiceRoot' => $exposed,
                'prefix' => $matchedPrefix,
                'root' => $matchedRoot,
                'rootType' => $exposed ? (string)$matchedType : 'custom',
                'exposed' => $exposed,
                'url' => $exposed ? $urls[0] : null,
                'effectiveMaxBytes' => (int)($out['effectiveMaxBytes'] ?? 0),
                'derivedMaxBytes' => (bool)($out['derivedMaxBytes'] ?? false),
            ];
            $outputs[] = [
                'name' => $out['name'], 'type' => $out['type'], 'kind' => $out['kind'], 'target' => $target,
                'exposed' => $exposed, 'custom' => !$exposed, 'urls' => $urls,
                'followsDefault' => (bool)($out['followsDefault'] ?? false),
                'service_access' => $serviceAccess,
            ];
        }
        return [
            'channel_id' => $channelId,
            'outputs' => $outputs,
            'urls' => array_values(array_unique($allUrls)),
            'custom' => $anyCustom && $allUrls === [],
            'note' => ($anyCustom && $allUrls === []) ? '自定义输出目录，未通过服务访问提供' : '',
        ];
    }

    /**
     * T4-98：对某个显式路径判定归属（高级配置实时校验用）。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function classifyTarget(array $appConfig, array $settings, string $channelId, string $target, string $kind = 'HLS', string $mode = 'disk', bool $followsDefault = false, ?string $followPath = null): array
    {
        $prefixes = self::prefixes($settings);
        $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
        $urls = [];
        $matchedPrefix = null;
        $matchedRoot = null;
        $matchedType = null;
        foreach ($prefixes as $mapping) {
            $base = $mapping['root'] === 'auto'
                ? self::autoBase($appConfig, ['target' => $target, 'mode' => $mode, 'kind' => strtoupper($kind)], $channelId)
                : rtrim((string)$mapping['root'], '/\\');
            if ($base === null || $base === '') {
                continue;
            }
            if ($target === $base || !\Streaming\Infrastructure\TmpfsManager::pathWithin($target, $base)) {
                continue;
            }
            $suffix = strtoupper($kind) === 'DASH' ? 'manifest.mpd' : 'playlist.m3u8';
            $urls[] = PublishSettings::basePath((string)$mapping['prefix'], $channelId) . '/' . $suffix;
            if ($matchedPrefix === null) {
                $matchedPrefix = (string)$mapping['prefix'];
                $matchedRoot = $base;
                $inMedia = $media !== '' && \Streaming\Infrastructure\TmpfsManager::pathWithin((string)$mapping['root'], $media);
                $matchedType = $mapping['root'] === 'auto'
                    ? ($mode === 'memory' ? 'memory' : 'disk')
                    : ($inMedia ? 'disk' : (\Streaming\Infrastructure\StorageGuard::isTmpfs((string)$mapping['root']) === true ? 'memory' : 'custom'));
            }
        }
        $exposed = $urls !== [];
        return [
            'followsDefault' => $followsDefault,
            'inServiceRoot' => $exposed,
            'prefix' => $matchedPrefix,
            'root' => $matchedRoot,
            'rootType' => $exposed ? (string)$matchedType : 'custom',
            'exposed' => $exposed,
            'url' => $exposed ? $urls[0] : null,
            'followPath' => $followPath,
        ];
    }

    /**
     * 为站点片段生成合成映射入口（只包含按当前设置暴露的频道输出）。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $settings
     * @param list<array{channel:string,channel_id:string,data:array<string,mixed>}> $channels
     * @param list<array<string,mixed>> $legacyEntries 手动入口与历史入口（用于覆盖判断与访问策略继承）
     * @param array<string,bool> $suppressedChannels 手动删除自动入口后抑制自动映射的频道
     * @return list<array<string,mixed>>
     */
    public static function mappingEntries(array $appConfig, array $settings, array $channels, array $legacyEntries = [], array $suppressedChannels = []): array
    {
        $prefixes = self::prefixes($settings);
        $entries = [];
        $covered = [];
        foreach ($legacyEntries as $legacy) {
            if (!is_array($legacy)) {
                continue;
            }
            // 2026-12-25：自动入口由当前映射设置重新派生，不作为固定覆盖项；
            // 否则修改 defaultPath/root 后旧自动入口会与新映射同时存在。
            if (!empty($legacy['auto_publish'])) {
                continue;
            }
            $legacyMode = (string)($legacy['mode'] ?? '');
            $legacyId = (string)($legacy['channel_id'] ?? '');
            if ($legacyMode === 'frampp-subpath') {
                $legacyPath = rtrim((string)($legacy['path'] ?? ''), '/');
            } elseif ($legacyMode === 'root-compat' && \Streaming\Kernel\ChannelId::isValid($legacyId)) {
                $legacyPath = '/' . $legacyId;
            } elseif ($legacyMode === 'live-path' && \Streaming\Kernel\ChannelId::isValid($legacyId)) {
                $legacyPath = '/live/' . $legacyId;
            } else {
                continue;
            }
            $covered[$legacyPath . '|' . rtrim((string)($legacy['target'] ?? ''), '/\\')] = $legacy;
        }
        foreach ($channels as $channel) {
            $name = (string)$channel['channel'];
            $id = (string)$channel['channel_id'];
            $data = is_array($channel['data'] ?? null) ? $channel['data'] : [];
            // 2026-12-25：发布策略为仅处理不发布（publish.policy=none）的频道不生成映射条目。
            if (strtolower(trim((string)($data['publish']['policy'] ?? 'auto'))) === 'none') {
                continue;
            }
            // 2026-12-25：手动删除自动入口后抑制重建，直到该频道下次保存/切回自动发布。
            if (!empty($suppressedChannels[$name])) {
                continue;
            }
            foreach (self::outputs($appConfig, $data, $id, $settings) as $out) {
                $target = $out['target'];
                foreach ($prefixes as $mapping) {
                    $base = $mapping['root'] === 'auto'
                        ? self::autoBase($appConfig, $out, $id)
                        : rtrim((string)$mapping['root'], '/\\');
                    if ($base === null || $base === '' || $target === $base || !\Streaming\Infrastructure\TmpfsManager::pathWithin($target, $base)) {
                        continue;
                    }
                    $path = PublishSettings::basePath((string)$mapping['prefix'], $id);
                    $key = $path . '|' . $target;
                    if (isset($covered[$key])) {
                        continue;
                    }
                    $suffix = $out['kind'] === 'DASH' ? 'manifest.mpd' : ($out['abr'] ? 'master.m3u8' : 'playlist.m3u8');
                    // 访问策略继承：优先同频道/同目标的手动入口（保留 public/custom 等显式策略），
                    // 没有手动入口时才沿用自动入口自身保存的策略。
                    $policy = ['access' => 'public', 'allow' => [], 'deny' => []];
                    foreach ([false, true] as $autoPass) {
                        $found = false;
                        foreach ($legacyEntries as $legacy) {
                            if (!is_array($legacy) || !empty($legacy['auto_publish']) !== $autoPass) {
                                continue;
                            }
                            if ((string)($legacy['channel_id'] ?? '') === $id
                                && rtrim((string)($legacy['target'] ?? ''), '/\\') === $target) {
                                $policy = [
                                    'access' => (string)($legacy['access'] ?? 'intranet'),
                                    'allow' => (array)($legacy['allow'] ?? []),
                                    'deny' => (array)($legacy['deny'] ?? []),
                                ];
                                $found = true;
                                break;
                            }
                        }
                        if ($found) {
                            break;
                        }
                    }
                    $entries[] = [
                        'id' => 'map-' . substr(sha1($path . '|' . $target . '|' . $out['kind']), 0, 10),
                        'channel' => $name,
                        'channel_id' => $id,
                        'output' => $out['name'],
                        'kind' => $out['kind'],
                        'abr' => $out['abr'],
                        'mode' => 'frampp-subpath',
                        'path' => $path,
                        'target' => $target,
                        'url' => $path . '/' . $suffix,
                        'access' => $policy['access'],
                        'allow' => $policy['allow'],
                        'deny' => $policy['deny'],
                        'mapping' => true,
                        // 2026-12-28：派生默认映射属于自动入口，供静态视图准入判断（手动入口无此标记）。
                        'auto_publish' => true,
                    ];
                }
            }
        }
        return $entries;
    }

    /**
     * 设置变更前后受影响频道/输出与新旧 URL（只列有变化的项）。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $old
     * @param array<string,mixed> $new
     * @param list<array{channel:string,channel_id:string,data:array<string,mixed>}> $channels
     * @return list<array{channel:string,channel_id:string,output:string,old_urls:list<string>,new_urls:list<string>}>
     */
    public static function affected(array $appConfig, array $old, array $new, array $channels): array
    {
        $affected = [];
        foreach ($channels as $channel) {
            $id = (string)$channel['channel_id'];
            $data = is_array($channel['data'] ?? null) ? $channel['data'] : [];
            if (strtolower(trim((string)($data['publish']['policy'] ?? 'auto'))) === 'none') {
                continue;
            }
            $before = self::exposureForChannel($appConfig, $old, $id, $data);
            $after = self::exposureForChannel($appConfig, $new, $id, $data);
            $oldByOut = [];
            foreach ($before['outputs'] as $o) {
                $oldByOut[(string)$o['name']] = $o;
            }
            foreach ($after['outputs'] as $o) {
                $prev = $oldByOut[(string)$o['name']] ?? null;
                $oldUrls = is_array($prev) ? (array)$prev['urls'] : [];
                if ($oldUrls !== (array)$o['urls'] || ((bool)($prev['exposed'] ?? false)) !== (bool)$o['exposed']) {
                    $affected[] = [
                        'channel' => (string)$channel['channel'],
                        'channel_id' => $id,
                        'output' => (string)$o['name'],
                        'changeKind' => !empty($o['followsDefault']) ? 'follow' : 'custom',
                        'followsDefault' => !empty($o['followsDefault']),
                        'old_urls' => array_values($oldUrls),
                        'new_urls' => array_values((array)$o['urls']),
                    ];
                }
            }
        }
        return $affected;
    }

    /**
     * 新频道默认输出存储：缺省路径根为 auto 时按 B 批内存盘优先；显式根时落到 <root>/<channelId>。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $settings
     * @return array{mode:string,mount:string,root:string,path:string,quota:int}
     */
    public static function defaultOutputForChannel(array $appConfig, array $settings, string $channelId): array
    {
        $resolved = PublishSettings::resolve($settings);
        $root = $resolved['root'];
        $storageConfig = ['storage' => is_array($appConfig['storage'] ?? null) ? $appConfig['storage'] : []];
        if ($root !== 'auto') {
            $dir = rtrim($root, '/\\') . '/' . $channelId;
            if (\Streaming\Infrastructure\StorageGuard::isTmpfs($root) === true) {
                return ['mode' => 'memory', 'mount' => \Streaming\Infrastructure\StorageGuard::mountPoint($root), 'root' => $dir, 'path' => $dir, 'quota' => 0];
            }
            return ['mode' => 'disk', 'mount' => '', 'root' => '', 'path' => $dir, 'quota' => 0];
        }
        $choice = \Streaming\Infrastructure\TmpfsManager::defaultChoice($storageConfig, $channelId);
        if (($choice['mount'] ?? null) !== null) {
            return ['mode' => 'memory', 'mount' => (string)$choice['mount'], 'root' => (string)$choice['root'], 'path' => (string)$choice['root'], 'quota' => (int)$choice['quota']];
        }
        $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
        $dir = $media !== '' ? $media . '/hls/' . $channelId : '';
        return ['mode' => 'disk', 'mount' => '', 'root' => '', 'path' => $dir, 'quota' => 0];
    }
}
