<?php

declare(strict_types=1);

namespace Streaming\Plugin\Transcode;

use Streaming\Contract\ChannelConfig;
use Streaming\Contract\ConfigSchema;
use Streaming\Contract\HealthProbe;
use Streaming\Contract\LogPolicy;
use Streaming\Contract\PluginInterface;
use Streaming\Contract\PluginManifest;
use Streaming\Contract\PreflightCheck;
use Streaming\Contract\ProcessSpec;
use Streaming\Contract\ResourceLimits;
use Streaming\Contract\RestartPolicy;
use Streaming\Contract\RuntimeContext;
use Streaming\Contract\StopPolicy;
use Streaming\Contract\TaskPlan;
use Streaming\Infrastructure\ProfileRegistry;
use Streaming\Kernel\EncoderCatalog;
use Streaming\Kernel\HookRunner;

final class Plugin implements PluginInterface
{
    /** 测试信号可用的 lavfi 源滤镜。 */
    private const TEST_PATTERNS = ['smptebars', 'testsrc2', 'testsrc', 'color'];
    /** 输入协议（与 ffmpeg 能力清单交叉校验）。 */
    private const INPUT_PROTOCOLS = ['rtsp', 'rtmp', 'rtmps', 'srt', 'http', 'https', 'udp', 'rtp', 'file', 'lavfi'];

    public static function key(): string
    {
        return 'transcode';
    }

    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            key: 'transcode',
            displayName: '直播转码',
            version: '1.0.0',
            description: '统一直播转码插件：多输入、多输出、ABR、GPU、水印与预览',
            taskKinds: ['service', 'periodic'],
            inputs: ['rtsp', 'rtmp', 'srt', 'http-ts', 'http-flv', 'hls', 'udp', 'file'],
            outputs: ['hls', 'dash', 'flv', 'rtmp', 'srt', 'udp-ts', 'file'],
            videoCodecs: ['copy', 'libx264', 'libx265', 'libsvtav1', 'libvpx-vp9', 'h264_nvenc', 'hevc_nvenc', 'h264_qsv', 'hevc_qsv'],
            audioCodecs: ['copy', 'aac', 'mp3', 'mp2', 'opus', 'ac3'],
            containers: ['hls', 'dash', 'mpegts', 'flv', 'mp4', 'matroska', 'image2'],
            hwaccel: ['none', 'nvidia', 'qsv', 'vaapi', 'videotoolbox'],
            features: ['multi-input', 'multi-output', 'abr', 'watermark', 'preview', 'health'],
            requires: [
                ['name' => 'ffmpeg', 'binary' => 'ffmpeg'],
            ],
        );
    }

    public function schema(): ConfigSchema
    {
        return Schema::build();
    }

    public function plan(ChannelConfig $config, RuntimeContext $context): TaskPlan
    {
        $warnings = [];
        $todos = [];
        $errors = [];
        // T4-77：频道级日志级别/完整输出覆盖（inherit/具体值），解析为本次运行最终采用的设置。
        $logSettings = $this->normalizeLogSettings($config, $context, $errors);

        $rawInputs = $config->get('inputs', []);
        // failover 是频道级默认（#failover.mode），输入级可覆盖；off/failover/sequential 都识别。
        $channelModeErrors = [];
        $channelMode = $this->normalizeFailoverMode(
            $config->get('failover.mode', 'none'),
            'failover.mode',
            $channelModeErrors
        ) ?? 'none';
        foreach ($channelModeErrors as $channelModeError) {
            $errors[] = $channelModeError;
        }
        $inputs = $this->normalizeInputs($rawInputs, $channelMode, $errors);
        // 只有“确实没写输入源”时才补泛化错误；输入源写了但校验失败，不要再报“缺少输入源”造成误导。
        if ($inputs === [] && (!is_array($rawInputs) || $rawInputs === [])) {
            $errors[] = '至少需要一个输入源（#inputs.0.url 或裸 URL）';
        }
        usort($inputs, static function (array $a, array $b): int {
            $priority = ((int)$b['priority']) <=> ((int)$a['priority']);
            return $priority !== 0 ? $priority : ($a['ordinal'] <=> $b['ordinal']);
        });
        $activeInput = $inputs[0] ?? null;

        // 多输入默认都是 video：若两路都是视频，map 会冲突，提示显式写 role audio/data。
        $videoRoleCount = count(array_filter($inputs, static fn (array $i): bool => (string)($i['role'] ?? 'video') === 'video'));
        if ($videoRoleCount > 1) {
            $warnings[] = [
                'code' => 'inputs.role.multiple_video',
                'field' => 'inputs.role',
                'message' => '检测到 ' . $videoRoleCount . ' 个 video 角色输入；若其中一路是音频源，请显式写 role audio，否则多路视频 map 会冲突',
            ];
        }

        $rawOutputs = $config->get('outputs', []);
        $hlsOptions = $this->normalizeHlsOptions($config, $context, $errors);
        // T4-46/W70：频道级存储类型（0.6.2 兼容：storage.type=tmpfs 等价本频道输出 memory）、根目录、配额与保留期。
        $storage = $this->normalizeStorageOptions($config, $context, $errors, $warnings);
        $outputs = $this->normalizeOutputs($rawOutputs, $errors, $hlsOptions);
        if ($outputs === [] && (!is_array($rawOutputs) || $rawOutputs === [])) {
            $errors[] = '至少需要一个输出（#outputs.0.type hls 等）';
        }

        // T4-85：描述仅展示与备注（≤200 字），不参与计划与配置摘要。
        $description = (string)$config->get('description', '');
        if ($description !== '') {
            $descLen = function_exists('mb_strlen') ? mb_strlen($description) : strlen($description);
            if ($descLen > 200) {
                $errors[] = 'description 不能超过 200 字';
            }
        }

        // T4-81：输出存储解析（outputs[].storage.mode=memory|disk，频道级 storage.type 兼容映射）。
        $mediaRoot = rtrim((string)($context->paths['media'] ?? ''), '/\\');
        // 2026-12-28：follow 输出目录/URL 必须使用最终入库 channel_id；仅缺上下文 ID 时回落名称派生。
        $defaultId = ($context->channelId !== null && \Streaming\Kernel\ChannelId::isValid($context->channelId))
            ? $context->channelId
            : \Streaming\Kernel\ChannelId::derive($config->name, static fn (string $c): bool => false);
        $simple = filter_var($config->get('hls.simple', false), FILTER_VALIDATE_BOOLEAN);
        $storageConfig = ['storage' => (array)($context->storage ?? [])];
        $tmpfsSettings = \Streaming\Infrastructure\TmpfsManager::settings($storageConfig);
        $legacyTmpfs = $storage['type'] === 'tmpfs';
        $pathBase = $storage['root'] !== '' ? rtrim((string)$storage['root'], '/\\') : $mediaRoot;
        $hasMemoryOutput = false;
        foreach ($outputs as $index => $output) {
            $type = (string)$output['type'];
            if (in_array($type, ['hls', 'dash'], true)) {
                // T4-98：follow（跟随服务访问缺省根）由服务端按 publish settings 推导目录；custom 保持显式目录。
                $declaredPathMode = strtolower(trim((string)($output['pathMode'] ?? '')));
                $hasExplicitDir = trim((string)($output['path'] ?? '')) !== '' || trim((string)($output['storageRoot'] ?? '')) !== '';
                $followsDefault = $declaredPathMode === 'follow';
                if ($followsDefault) {
                    $pubFile = rtrim((string)($context->paths['config'] ?? ''), '/\\') . '/publish.json';
                    $pubSettings = is_file($pubFile) ? (new \Streaming\Kernel\PublishRegistry($pubFile))->settings() : [];
                    $followTarget = \Streaming\Kernel\PublishSettings::followTarget(
                        ['paths' => $context->paths, 'storage' => (array)($context->storage ?? [])],
                        $pubSettings,
                        $defaultId
                    );
                    $output['storageMode'] = $followTarget['mode'];
                    $output['storageMount'] = $followTarget['mount'];
                    $output['storageRoot'] = $followTarget['root'];
                    $output['path'] = $followTarget['root'];
                    $output['target'] = $followTarget['root'];
                }
                $declaredMode = (string)($output['storageMode'] ?? '');
                $mode = $declaredMode !== '' ? $declaredMode : ($legacyTmpfs ? 'memory' : 'disk');
                $legacyMemory = $declaredMode === '' && $legacyTmpfs;
                $explicitRoot = trim((string)($output['storageRoot'] ?? ''));
                $declaredMount = trim((string)($output['storageMount'] ?? ''));
                $storeInfo = ['mode' => $mode, 'mount' => '', 'root' => '', 'legacy' => $legacyMemory];
                if ($mode === 'memory') {
                    $hasMemoryOutput = true;
                    if ($legacyMemory) {
                        // 0.6.2 兼容：沿用 0.6.2 的 root/path 与 T4-46 校验（不强制挂载点探测/80% 新校验）。
                        $root = (string)$output['path'];
                        if ($root === '') {
                            if ($explicitRoot !== '') {
                                $root = rtrim($explicitRoot, '/\\');
                            } elseif ($storage['root'] !== '') {
                                $root = rtrim((string)$storage['root'], '/\\') . '/' . $defaultId;
                            } elseif ($pathBase !== '') {
                                $root = $pathBase . '/' . $defaultId;
                            }
                        }
                        if ($root === '') {
                            $errors[] = "outputs.{$index}.path 不能为空（未配置媒体根目录或 storage.root）";
                            continue;
                        }
                        $storeInfo['mount'] = \Streaming\Infrastructure\StorageGuard::mountPoint($root);
                        $storeInfo['root'] = $root;
                        $outputs[$index]['storage'] = $storeInfo;
                        $outputs[$index]['path'] = $root;
                        $outputs[$index]['target'] = $root;
                    } else {
                        $sel = \Streaming\Infrastructure\TmpfsManager::selectMount($storageConfig, $declaredMount);
                        if (!$sel['ok']) {
                            $errors[] = $sel['code'] . ": outputs.{$index}.storage: " . $sel['error'];
                            $outputs[$index]['storage'] = $storeInfo;
                            $outputs[$index]['deleteThreshold'] = $output['deleteThreshold'] > 0 ? $output['deleteThreshold'] : 1;
                            continue;
                        }
                        $mount = (string)$sel['mount'];
                        $maxBytes = (int)$storage['maxBytes'];
                        $derivedMax = false;
                        if ($maxBytes <= 0 && !empty($storage['maxBytesExplicit'])) {
                            $errors[] = 'storage.maxBytes 必须大于 0（显式配置 0 不允许）';
                        } elseif ($maxBytes <= 0 && $followsDefault) {
                            // W90 产品裁决：follow 输出落在内存盘且未显式配置 maxBytes 时，按快速创建同公式运行时派生默认配额（不写回 tvlist）。
                            $freeBytes = (int)$sel['free'];
                            $maxBytes = (int)min(1073741824, floor($freeBytes * 0.5));
                            $maxBytes = max(min($maxBytes, (int)floor($freeBytes * 0.8)), min(16777216, (int)floor($freeBytes * 0.8)));
                            $derivedMax = true;
                        } elseif ($maxBytes <= 0) {
                            $errors[] = 'storage.maxBytes 必须大于 0（内存输出必须设置配额）';
                        } elseif ($maxBytes > (int)floor(((int)$sel['free']) * 0.8)) {
                            $errors[] = sprintf(
                                'storage.tmpfs.insufficient: outputs.%d.storage 内存输出配额 %d 字节超过挂载 %s 可用空间 %d 字节的 80%%（请降低配额或改用磁盘）',
                                $index,
                                $maxBytes,
                                $mount,
                                (int)$sel['free']
                            );
                        }
                        $outputs[$index]['effectiveMaxBytes'] = $maxBytes;
                        $outputs[$index]['derivedMaxBytes'] = $derivedMax;
                        $root = $explicitRoot;
                        if ($root === '' && $storage['root'] !== '' && \Streaming\Infrastructure\TmpfsManager::pathWithin($storage['root'], $mount)) {
                            $root = rtrim((string)$storage['root'], '/\\');
                        }
                        if ($root === '') {
                            $root = $mount . '/' . $tmpfsSettings['serviceRoot'] . '/' . $defaultId;
                        }
                        $root = rtrim($root, '/\\');
                        if (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $root) !== 1 || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $root) === 1) {
                            $errors[] = "storage.tmpfs.invalid: outputs.{$index}.storage.root 必须是绝对路径且不含 ..";
                            continue;
                        }
                        if (!\Streaming\Infrastructure\TmpfsManager::pathWithin($root, $mount) || $root === rtrim($mount, '/')) {
                            $errors[] = "storage.tmpfs.invalid: outputs.{$index}.storage.root 必须位于内存盘挂载点 {$mount} 的服务目录下";
                            continue;
                        }
                        $storeInfo['mount'] = $mount;
                        $storeInfo['root'] = $root;
                        $outputs[$index]['storage'] = $storeInfo;
                        $outputs[$index]['path'] = $root;
                        $outputs[$index]['target'] = $root;
                    }
                    if ((int)($outputs[$index]['deleteThreshold'] ?? 0) < 1) {
                        $outputs[$index]['deleteThreshold'] = 1;
                    }
                } else {
                    // disk：新配置默认 <paths.media>/hls/<channelId>；旧配置显式 path 原样保留。
                    $diskRoot = (string)$output['path'];
                    if ($diskRoot === '') {
                        if ($explicitRoot !== '') {
                            $diskRoot = rtrim($explicitRoot, '/\\');
                        } elseif ($storage['root'] !== '') {
                            $diskRoot = rtrim((string)$storage['root'], '/\\') . '/' . $defaultId;
                        } elseif ($declaredMode === 'disk' && $mediaRoot !== '') {
                            // 新配置（显式 storage.mode=disk）：默认 <paths.media>/hls/<channelId>。
                            $diskRoot = $mediaRoot . '/hls/' . $defaultId;
                        } elseif ($mediaRoot !== '') {
                            // 旧配置未写输出存储：保持 0.6.2 默认 <paths.media>/<channelId>（不静默迁移）。
                            $diskRoot = $mediaRoot . '/' . $defaultId;
                        }
                    }
                    if ($diskRoot === '') {
                        $errors[] = "outputs.{$index}.path 不能为空（未配置媒体根目录或 storage.root）";
                        continue;
                    }
                    if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $diskRoot) === 1) {
                        $errors[] = "storage.tmpfs.invalid: outputs.{$index}.storage.root 不能包含 ..";
                        continue;
                    }
                    $storeInfo['root'] = $diskRoot;
                    $outputs[$index]['storage'] = $storeInfo;
                    $outputs[$index]['path'] = $diskRoot;
                    $outputs[$index]['target'] = $diskRoot;
                    if ((int)($outputs[$index]['deleteThreshold'] ?? 0) < 1) {
                        $outputs[$index]['deleteThreshold'] = 3;
                    }
                }
                $outputs[$index]['followsDefault'] = $followsDefault;
                $outputs[$index]['storage']['followsDefault'] = $followsDefault;
            } elseif ($type === 'image2' && (string)$output['path'] === '') {
                if ($pathBase === '') {
                    $errors[] = "outputs.{$index}.path 不能为空（未配置媒体根目录或 storage.root）";
                    continue;
                }
                $outputs[$index]['path'] = $pathBase . '/' . $defaultId;
                $outputs[$index]['target'] = $outputs[$index]['path'];
            }
            if ($simple && $type === 'hls') {
                if ((string)($outputs[$index]['segment'] ?? '') === '') {
                    $outputs[$index]['segment'] = 10;
                }
                if ((string)($outputs[$index]['list'] ?? '') === '') {
                    $outputs[$index]['list'] = 6;
                }
            }
        }

        // T4-46（0.6.2 兼容）：频道级 storage.type=tmpfs 时输出目录必须可写；非 tmpfs 挂载给出提示。
        if ($legacyTmpfs) {
            $fsTypePaths = [];
            if ($storage['root'] !== '') {
                $fsTypePaths[] = (string)$storage['root'];
            }
            foreach ($outputs as $index => $output) {
                if (!in_array($output['type'], ['hls', 'dash', 'image2'], true) || (string)$output['path'] === '') {
                    continue;
                }
                $dir = (string)$output['path'];
                $fsTypePaths[] = $dir;
                if (!$this->dirWritable($dir)) {
                    $errors[] = "outputs.{$index}.path 目录不可写（storage.type=tmpfs 必须可写）: {$dir}";
                }
            }
            $nonTmpfs = [];
            foreach (array_values(array_unique($fsTypePaths)) as $path) {
                $fsType = \Streaming\Infrastructure\StorageGuard::fsType($path);
                if ($fsType !== null && $fsType !== 'tmpfs') {
                    $nonTmpfs[] = $path . '（' . $fsType . '）';
                }
            }
            if ($nonTmpfs !== []) {
                $warnings[] = [
                    'code' => 'storage.not_tmpfs',
                    'field' => 'storage.type',
                    'message' => 'storage.type=tmpfs，但存储目录不在内存文件系统（tmpfs）上：'
                        . implode('、', $nonTmpfs) . '；配额、保留期与 80/90/95% 保护仍按 tmpfs 规则生效',
                ];
            }
        }

        // T4-82：预览/雪碧图目录——内存输出默认落磁盘 <paths.media>/preview/<频道ID>；
        // 显式指向 tmpfs 时保留期 ≤30 分钟；1.0.5：off/0（关闭自动清理）允许，不再判为越限。
        $previewDir = '';
        $previewCfgPath = trim((string)$config->get('preview.path', ''));
        if ($previewCfgPath !== '') {
            if (!\Streaming\Kernel\PreviewPaths::validExplicitPath($previewCfgPath)) {
                $errors[] = 'preview.path 必须是绝对路径、不能是文件系统根目录且不含 ..';
            } else {
                $previewDir = rtrim(\Streaming\Kernel\PreviewPaths::normalizeExplicitPath($previewCfgPath), '/\\');
                if (\Streaming\Infrastructure\StorageGuard::isTmpfs($previewDir) === true) {
                    $retention = $this->previewRetentionSeconds($config);
                    if ($retention > 1800) {
                        $errors[] = 'preview.retention.too_long_for_tmpfs: 预览/雪碧图目录位于内存盘，保留期需不超过 30 分钟或 off（关闭自动清理）；当前 '
                            . $retention . 's';
                    }
                }
            }
        }
        if ($previewDir === '') {
            if ($hasMemoryOutput && $mediaRoot !== '') {
                $previewDir = $mediaRoot . '/preview/' . $defaultId;
            } else {
                foreach ($outputs as $output) {
                    if (($output['type'] ?? '') === 'hls' && (string)($output['path'] ?? '') !== '') {
                        $previewDir = rtrim((string)$output['path'], '/\\') . '/preview';
                        break;
                    }
                }
            }
        }
        if ($simple && count($outputs) > 1) {
            $warnings[] = ['code' => 'hls.simple.multi_output', 'field' => 'outputs', 'message' => '极简模式建议只保留一个 HLS 输出'];
        }

        $profileRegistry = new ProfileRegistry((string)($context->paths['encoding_params'] ?? ''));
        $preflight = [];
        $processes = [];
        $mergeUnits = [];

        $executionMode = (string)$config->get('execution.mode', 'encode-unit');
        if (!in_array($executionMode, ['per-output', 'encode-unit', 'single-process'], true)) {
            $executionMode = 'encode-unit';
        }

        $gpuMode = (string)$config->get('gpu.mode', 'auto');
        $gpuVendor = (string)$config->get('gpu.vendor', 'none');
        if ($gpuMode === 'force' && ($gpuVendor === 'none' || $gpuVendor === '')) {
            $errors[] = 'gpu.mode=force 时必须指定 gpu.vendor';
        }

        // T4-39：运行期钩子属于计划的一部分（dry-run/计划快照可见，越界脚本直接拒绝）。
        $hooksDir = (string)($context->paths['hooks'] ?? (rtrim((string)($context->paths['config'] ?? ''), '/\\') . '/hooks'));
        $hookErrors = [];
        $hooks = (new HookRunner(null, $hooksDir))->normalize($config->get('hooks', []), $hookErrors);
        foreach ($hookErrors as $hookError) {
            $errors[] = $hookError;
        }

        $prepared = [];
        if ($activeInput !== null) {
            foreach ($outputs as $index => $output) {
                if ($this->isAbrEnabled($output)) {
                    // 档位校验失败时不再用输出级 profile 继续拼 argv，避免叠加空 profile 的二次报错。
                    if (!$this->prepareAbrOutput($outputs[$index], $index, $profileRegistry, $context, $errors, $warnings)) {
                        continue;
                    }
                    $output = $outputs[$index];
                }
                try {
                    $profile = $profileRegistry->resolve((string)$output['profile']);
                } catch (\RuntimeException $e) {
                    $errors[] = sprintf('outputs.%d.profile: %s', $index, $e->getMessage());
                    continue;
                }

                if ($profile['latest'] !== null && $profile['version'] < $profile['latest']) {
                    $warnings[] = [
                        'code' => 'profile.outdated',
                        'field' => "outputs.{$index}.profile",
                        'message' => sprintf('%s 落后最新 v%d', $profile['reference'], $profile['latest']),
                    ];
                }

                $this->validateProfile($profile, $output, $index, $context, $errors, $warnings);
                // T6-03：响度归一化 dialnorm 依赖 AC3/EAC3 编码器选项，其他编码器明确报错。
                if ($this->loudnessMode($config) === 'dialnorm') {
                    $audioCodec = strtolower((string)($profile['audio']['codec'] ?? 'copy'));
                    if (!in_array($audioCodec, ['ac3', 'eac3'], true)) {
                        $errors[] = "outputs.{$index}.profile: audio.loudness=dialnorm 仅支持 AC3/EAC3 音频编码（当前 {$audioCodec}）";
                    }
                }
                $watermark = $this->resolveWatermark($profile, $context, $index, $errors, $warnings);
                if ($watermark !== null && trim((string)$output['map']) !== '') {
                    $errors[] = "outputs.{$index}: 水印模式不支持自定义 map";
                }
                $preflight = array_merge($preflight, $this->buildPreflight($context, $output, $profile, $errors));

                // T6-03：频道级 audio.loudness 覆盖编码参数内的响度（默认 off，不改变既有 argv）。
                $channelLoudness = $this->loudnessMode($config);
                if ($channelLoudness !== 'off' && is_array($profile['audio'] ?? null)) {
                    $profile['audio']['loudness'] = $channelLoudness;
                }
                $prepared[] = [
                    'index' => $index,
                    'output' => $output,
                    'profile' => $profile,
                    'watermark' => $watermark,
                    'mergeKey' => substr(hash('sha256', $activeInput['url'] . '|' . $profile['digest'] . '|' . (string)$output['map']), 0, 16),
                ];
            }
        }

        $groups = [];
        if ($executionMode === 'per-output') {
            foreach ($prepared as $item) {
                $groups['solo-' . $item['index']] = [$item];
            }
        } else {
            $dashSeparated = false;
            $abrSeparated = false;
            foreach ($prepared as $item) {
                // ABR 的 -var_stream_map 只能作用于一个 HLS 输出，不能和别的输出进 tee，必须独立进程。
                if ($item['output']['type'] === 'dash' || $this->isAbrEnabled($item['output'])) {
                    $groups['solo-' . $item['index']] = [$item];
                    if ($item['output']['type'] === 'dash') {
                        $dashSeparated = true;
                    } else {
                        $abrSeparated = true;
                    }
                    continue;
                }
                $groups[$item['mergeKey']][] = $item;
            }
            if ($dashSeparated) {
                $warnings[] = [
                    'code' => 'execution.dash_separate',
                    'field' => 'execution.mode',
                    'message' => 'DASH 输出不进入 tee 合并，使用独立进程',
                ];
            }
            if ($abrSeparated && count($groups) > 1) {
                $warnings[] = [
                    'code' => 'execution.abr_separate',
                    'field' => 'execution.mode',
                    'message' => 'ABR 输出不进入 tee 合并，使用独立进程',
                ];
            }
        }

        $groupCount = count($groups);
        if ($executionMode === 'single-process' && $groupCount > 1) {
            $warnings[] = [
                'code' => 'execution.single_process_split',
                'field' => 'execution.mode',
                'message' => '不同编码参数无法合并到同一进程，已按参数拆分为多个单元',
            ];
        }
        $unitNo = 0;
        // T4-34：顺序重试模式下只有当前活动输入参与本次进程；否则多输入按角色同时使用。
        // 顺序重试/主备/只用第一路时，其余输入都是备用源，不参与本次多输入 map。
        $failoverMode = (string)($activeInput['failover'] ?? 'none');
        $singleActiveInput = in_array($failoverMode, ['sequential', 'failover', 'off'], true);
        $extraInputs = $singleActiveInput ? [] : array_values(array_filter(
            $inputs,
            static fn (array $candidate): bool => (string)($candidate['ordinal'] ?? '') !== (string)($activeInput['ordinal'] ?? '')
        ));
        // ABR 的 -var_stream_map 只基于主输入；额外输入不参与多档编码，明确提示而不是静默丢弃。
        if ($extraInputs !== [] && array_filter($prepared, fn (array $item): bool => $this->isAbrEnabled($item['output'])) !== []) {
            $warnings[] = [
                'code' => 'abr.extra_inputs_ignored',
                'field' => 'outputs',
                'message' => 'ABR 输出只使用主输入的音视频，额外输入不参与多档编码',
            ];
        }
        // T6-03：multi-pass 只用于文件型输出（直播默认禁用），且要求单一输出。
        $multiPass = $this->multiPassEnabled($config);
        $passLog = '';
        if ($multiPass) {
            $liveTypes = [];
            foreach ($outputs as $output) {
                if (in_array((string)$output['type'], ['hls', 'dash', 'rtmp', 'flv', 'udp', 'srt'], true)) {
                    $liveTypes[] = (string)$output['type'];
                }
            }
            if ($liveTypes !== []) {
                $errors[] = 'encode.multiPass 只支持文件型输出，直播输出不支持（' . implode('/', array_unique($liveTypes)) . '）';
            } elseif (count($outputs) !== 1) {
                $errors[] = 'encode.multiPass 需要且仅支持一个文件型输出';
            }
            $workDir = rtrim((string)($context->paths['tools_work'] ?? (dirname((string)($context->paths['state'] ?? '')) . '/tmp')), '/\\');
            $passLog = $workDir . '/passlog/' . $config->name . '-' . substr(hash('sha256', $config->digest), 0, 8);
        }
        foreach ($groups as $items) {
            $unitNo++;
            $role = $groupCount === 1 ? 'main' : 'unit-' . $unitNo;
            $mergeKey = (string)$items[0]['mergeKey'];
            $mergeUnits[$mergeKey] = ($mergeUnits[$mergeKey] ?? 0) + count($items);
            if ($multiPass && $role === 'main') {
                // 第一遍：统计分析写 passlog；第二遍：正式编码并读取 passlog。
                $processes[] = $this->buildProcess(
                    $config,
                    $context,
                    $activeInput,
                    array_map(static fn (array $item): array => $item['output'], $items),
                    $items[0]['profile'],
                    $items[0]['watermark'],
                    'pass1',
                    $mergeKey,
                    $gpuMode,
                    $gpuVendor,
                    $extraInputs,
                    1,
                    $passLog,
                    ['outputKind' => '', 'outputTarget' => '', 'passlog' => $passLog],
                    [],
                    $logSettings['level'],
                    $logSettings['full'],
                );
                $processes[] = $this->buildProcess(
                    $config,
                    $context,
                    $activeInput,
                    array_map(static fn (array $item): array => $item['output'], $items),
                    $items[0]['profile'],
                    $items[0]['watermark'],
                    $role,
                    $mergeKey,
                    $gpuMode,
                    $gpuVendor,
                    $extraInputs,
                    2,
                    $passLog,
                    ['passlog' => $passLog, 'afterBatch' => 'pass1'],
                    ['pass1'],
                    $logSettings['level'],
                    $logSettings['full'],
                );
                continue;
            }
            $processes[] = $this->buildProcess(
                $config,
                $context,
                $activeInput,
                array_map(static fn (array $item): array => $item['output'], $items),
                $items[0]['profile'],
                $items[0]['watermark'],
                $role,
                $mergeKey,
                $gpuMode,
                $gpuVendor,
                $extraInputs,
                0,
                '',
                [],
                [],
                $logSettings['level'],
                $logSettings['full'],
            );
        }

        if ((bool)$config->get('preview.enabled', false)) {
            $previewProcess = $this->buildPreviewProcess($config, $context, $outputs, $warnings, $todos, $previewDir);
            if ($previewProcess !== null) {
                $processes[] = $previewProcess;
            }
        }

        // T6-04：缩略图 / 雪碧图（默认关闭；独立 BATCH 进程，失败不影响主任务与频道状态）。
        if ((bool)$config->get('thumbnail.enabled', false)) {
            $thumbProcess = $this->buildThumbnailProcess($config, $context, $outputs, $warnings, $previewDir);
            if ($thumbProcess !== null) {
                $processes[] = $thumbProcess;
            }
        }
        if ((bool)$config->get('sprite.enabled', false)) {
            $spriteProcess = $this->buildSpriteProcess($config, $context, $outputs, $warnings, $previewDir);
            if ($spriteProcess !== null) {
                $processes[] = $spriteProcess;
            }
        }

        if ((bool)$config->get('quality.enabled', false)) {
            $todos[] = ['code' => 'todo.quality', 'field' => 'quality.enabled', 'message' => '深度质量检查将在后续里程碑实现'];
        }

        // T4-24：测试信号需要 lavfi 解复用器、源滤镜与 drawtext（时间码）；字体文件缺失已在归一阶段报错。
        if ($activeInput !== null && ($activeInput['kind'] ?? 'url') === 'test') {            $test = is_array($activeInput['test'] ?? null) ? $activeInput['test'] : [];
            $preflight[] = new PreflightCheck('demuxer', 'lavfi', true, '测试信号组件不可用');
            $preflight[] = new PreflightCheck('filter', (string)($test['pattern'] ?? ''), true, '测试信号滤镜不可用');
            if (!empty($test['timecode'])) {
                $preflight[] = new PreflightCheck('filter', 'drawtext', true, '时间码滤镜不可用');
            }
            if (($test['audio'] ?? 'none') !== 'none') {
                $preflight[] = new PreflightCheck('filter', 'sine', true, '测试音频滤镜不可用');
            }
            $font = trim((string)($test['fontFile'] ?? ''));
            if ($font !== '') {
                $preflight[] = new PreflightCheck('file', $font, true, '字体文件不可读');
            }
        }

        // T6-04 源预检：对主输入做一次 ffprobe（默认关闭）；结果进 meta 供事件/界面显示。
        $inputProbe = null;
        if ((bool)$config->get('preflight.input', false) && $activeInput !== null && ($activeInput['kind'] ?? 'url') === 'url') {
            $timeout = max(3, min(5, (int)$config->get('preflight.timeout', 4)));
            $strictInput = (bool)$config->get('preflight.strictInput', false);
            try {
                $runner = new PreflightRunner();
                $inputProbe = $runner->probeInput($context->ffprobe, (string)$activeInput['url'], $timeout);
            } catch (\Throwable $e) {
                $inputProbe = [
                    'ok' => false, 'protocol' => '', 'video' => '', 'audio' => '',
                    'width' => 0, 'height' => 0, 'bitrate' => 0,
                    'error' => $e->getMessage(), 'ms' => 0, 'cached' => false,
                ];
            }
            if (!$inputProbe['ok']) {
                if ($strictInput) {
                    $errors[] = 'preflight.strictInput: 主输入探测失败（' . $inputProbe['error'] . '）';
                } else {
                    $warnings[] = [
                        'code' => 'preflight.input_failed',
                        'field' => 'preflight.input',
                        'message' => '主输入探测失败（' . $inputProbe['error'] . '），已继续',
                    ];
                }
            }
        }

        if ($errors !== []) {
            throw new \RuntimeException(implode('；', array_values(array_unique($errors))));
        }

        // T4-33：网络输入协议要与 ffmpeg 能力清单对齐。
        foreach ($inputs as $input) {
            $protocol = (string)($input['protocol'] ?? '');
            if ($protocol !== '' && !in_array($protocol, ['file', 'lavfi'], true)) {
                $preflight[] = new PreflightCheck('protocol', $protocol, true, '输入协议不可用');
            }
        }

        $preflight[] = new PreflightCheck('binary', $context->ffmpeg, true, '转码组件不可用');

        return new TaskPlan(
            kind: 'service',
            processes: $processes,
            preflight: $preflight,
            meta: [
                'channel' => $config->name,
                'active_input' => $activeInput['url'] ?? '',
                'source_pool' => array_map(static fn (array $i): array => [
                    'url' => $i['url'],
                    'kind' => $i['kind'] ?? 'url',
                    'loop' => !empty($i['loop']),
                    'protocol' => $i['protocol'] ?? '',
                    'role' => $i['role'] ?? 'video',
                    'failover' => $i['failover'] ?? 'none',
                    'test' => is_array($i['test'] ?? null) ? $i['test'] : null,
                    'priority' => $i['priority'],
                    'ordinal' => $i['ordinal'],
                ], $inputs),
                'outputs' => count($outputs),
                'processes' => count($processes),
                'execution_mode' => $executionMode,
                'merge_units' => array_map(static fn (string $key, int $count): array => ['key' => $key, 'outputs' => $count], array_keys($mergeUnits), $mergeUnits),
                'warnings' => $warnings,
                'todos' => $todos,
                'hooks' => $hooks,
                'input_probe' => $inputProbe,
                'storage' => [
                    'type' => (string)$storage['type'],
                    'root' => (string)$storage['root'],
                    'maxBytes' => (int)$storage['maxBytes'],
                    'maxAge' => (int)$storage['maxAge'],
                    'previewDir' => (string)$previewDir,
                    'outputs' => array_map(static fn (array $o): array => [
                        'name' => (string)($o['name'] ?? ''),
                        'type' => (string)($o['type'] ?? ''),
                        'mode' => (string)($o['storage']['mode'] ?? ''),
                        'mount' => (string)($o['storage']['mount'] ?? ''),
                        'root' => (string)($o['storage']['root'] ?? ''),
                        'deleteThreshold' => (int)($o['deleteThreshold'] ?? 0),
                    ], $outputs),
                ],
            ],
        );
    }

    public function cleanupPlan(ChannelConfig $config, RuntimeContext $context): ?array
    {
        return [
            ['kind' => 'retain-dir', 'target' => (string)$config->get('outputs.0.path', '')],
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function normalizeInputs(mixed $raw, string $channelMode, array &$errors): array
    {
        if (!is_array($raw)) {
            $errors[] = 'inputs 必须是数组';
            return [];
        }

        $inputs = [];
        $ordinal = 0;
        foreach ($raw as $index => $item) {
            if (is_string($item)) {
                $item = ['url' => $item];
            }
            if (!is_array($item)) {
                $errors[] = "inputs.{$index} 必须是字符串或对象";
                continue;
            }
            $this->rejectUnknownKeys($item, [
                'kind', 'url', 'path', 'priority', 'role', 'format', 'loop',
                'rtspTransport', 'bufferSize', 'timeout', 'failover', 'failoverMode', 'test', 'streams',
                // 运行时注入（源池接管），tvlist 手写值会被覆盖，仅用于计划标签。
                'sourceId', 'sourceState',
            ], "inputs.{$index}", $errors);
            $kind = strtolower(trim((string)($item['kind'] ?? 'url')));
            if (!in_array($kind, ['url', 'test'], true)) {
                $errors[] = "inputs.{$index}.kind 只能是 url 或 test";
                continue;
            }
            if ($kind === 'test') {
                $test = $this->normalizeTestInput($item, $index, $errors);
                if ($test === null) {
                    continue;
                }
                $inputs[] = [
                    'kind' => 'test',
                    'url' => 'lavfi:' . $test['pattern'],
                    'priority' => (int)($item['priority'] ?? 0),
                    'ordinal' => $ordinal++,
                    'protocol' => 'lavfi',
                    'role' => 'video',
                    'rtspTransport' => 'tcp',
                    'bufferSize' => 0,
                    'timeout' => 0,
                    'failover' => $channelMode,
                    'test' => $test,
                ];
                continue;
            }

            $url = trim((string)($item['url'] ?? ($item['path'] ?? '')));
            if ($url === '') {
                $errors[] = "inputs.{$index}.url 不能为空";
                continue;
            }
            $loop = filter_var($item['loop'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $detected = $this->detectProtocol($url);
            $format = strtolower(trim((string)($item['format'] ?? '')));
            $protocol = $format !== '' && $format !== 'auto' ? $format : $detected;
            if (!in_array($protocol, self::INPUT_PROTOCOLS, true)) {
                $errors[] = "inputs.{$index}.format 不支持的协议: {$protocol}（可用: " . implode('/', self::INPUT_PROTOCOLS) . '）';
                continue;
            }
            if ($protocol === 'file') {
                $path = str_starts_with($url, 'file://') ? substr($url, 7) : $url;
                if (!is_file($path)) {
                    $errors[] = "inputs.{$index}.url 本地文件不存在: {$path}";
                } elseif (!is_readable($path)) {
                    $errors[] = "inputs.{$index}.url 本地文件不可读: {$path}";
                }
            }
            $role = strtolower(trim((string)($item['role'] ?? 'video')));
            if (!in_array($role, ['video', 'audio', 'data'], true)) {
                $errors[] = "inputs.{$index}.role 只能是 video/audio/data";
                continue;
            }
            $rtspTransport = strtolower(trim((string)($item['rtspTransport'] ?? 'tcp')));
            if (!in_array($rtspTransport, ['tcp', 'udp'], true)) {
                $errors[] = "inputs.{$index}.rtspTransport 只能是 tcp 或 udp";
                continue;
            }
            $bufferSize = (int)($item['bufferSize'] ?? 0);
            if ($bufferSize < 0 || $bufferSize > 1024 * 1024 * 1024) {
                $errors[] = "inputs.{$index}.bufferSize 超出范围";
                continue;
            }
            $readTimeout = (int)($item['timeout'] ?? 0);
            if ($readTimeout < 0 || $readTimeout > 600) {
                $errors[] = "inputs.{$index}.timeout 需在 0-600 秒";
                continue;
            }
            $failoverRaw = $item['failover'] ?? null;
            if (is_array($failoverRaw)) {
                $inputFailoverRaw = $failoverRaw['mode'] ?? 'none';
            } else {
                $inputFailoverRaw = $item['failoverMode'] ?? 'none';
            }
            $inputMode = $this->normalizeFailoverMode(
                $inputFailoverRaw,
                "inputs.{$index}.failover.mode",
                $errors
            );
            if ($inputMode === null) {
                continue;
            }
            // 输入级设置优先；未设置（none）时继承频道级 #failover.mode。
            $failover = $inputMode !== 'none' ? $inputMode : $channelMode;
            $streams = $this->normalizeStreams($item['streams'] ?? [], $index, $errors);
            $inputs[] = [
                'kind' => 'url',
                'url' => $url,
                'loop' => $loop && $protocol === 'file',
                'priority' => (int)($item['priority'] ?? 0),
                'ordinal' => $ordinal++,
                'protocol' => $protocol,
                'role' => $role,
                'rtspTransport' => $rtspTransport,
                'bufferSize' => $bufferSize,
                'timeout' => $readTimeout,
                'failover' => $failover,
                'streams' => $streams,
                // 运行时源池注入（tvlist 手写无效）：用于计划标签与任务 active_source_id。
                'sourceId' => (int)($item['sourceId'] ?? 0),
                'sourceState' => (string)($item['sourceState'] ?? ''),
            ];
        }
        return $inputs;
    }

    /**
     * 未支持的字段必须拒绝，不能静默忽略（C11）。
     *
     * @param array<string,mixed> $item
     * @param list<string> $allowed
     */
    private function rejectUnknownKeys(array $item, array $allowed, string $prefix, array &$errors): void
    {
        foreach (array_keys($item) as $key) {
            $key = (string)$key;
            if (in_array($key, $allowed, true)) {
                continue;
            }
            if ($key === 'options') {
                $errors[] = "{$prefix}.options 不是支持的字段：请改用 {$prefix}.rtspTransport / format / bufferSize / timeout / loop / role / priority";
                continue;
            }
            $errors[] = "{$prefix}.{$key} 不是支持的字段；可用字段: " . implode('/', $allowed);
        }
    }

    /**
     * failover.mode：频道级默认（#failover.mode），输入级可覆盖；off/failover/sequential 都接受。
     */
    private function normalizeFailoverMode(mixed $value, string $prefix, array &$errors): ?string
    {
        // 配置解析会把 off/on 转成 bool(false/true)，这里做等价映射。
        if (is_bool($value)) {
            return $value ? 'failover' : 'off';
        }
        $mode = strtolower(trim((string)$value));
        if ($mode === '' || $mode === 'none') {
            return 'none';
        }
        if (in_array($mode, ['off', 'failover', 'sequential'], true)) {
            return $mode;
        }
        $errors[] = "{$prefix} 只能是 none/off/failover/sequential";
        return null;
    }

    /**
     * TS/流 PID 选择（T4-38）：存 pid 与解析时的流索引 index；index 缺失直接报错，不猜。
     *
     * @return list<array{index:int,pid:?int,type:string,codec:string,language:string}>
     */
    private function normalizeStreams(mixed $raw, int|string $index, array &$errors): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            $errors[] = "inputs.{$index}.streams 必须是数组";
            return [];
        }
        $streams = [];
        foreach ($raw as $n => $item) {
            if (!is_array($item)) {
                $errors[] = "inputs.{$index}.streams.{$n} 必须是对象";
                continue;
            }
            $streamIndex = $item['index'] ?? null;
            if ($streamIndex === null || !ctype_digit((string)$streamIndex)) {
                $errors[] = "inputs.{$index}.streams.{$n}.index 缺失（先用“解析流”取得流索引）";
                continue;
            }
            $type = strtolower(trim((string)($item['type'] ?? 'video')));
            if (!in_array($type, ['video', 'audio', 'data'], true)) {
                $errors[] = "inputs.{$index}.streams.{$n}.type 只能是 video/audio/data";
                continue;
            }
            $pid = $item['pid'] ?? null;
            $streams[] = [
                'index' => (int)$streamIndex,
                'pid' => $pid !== null && ctype_digit((string)$pid) ? (int)$pid : null,
                'type' => $type,
                'codec' => (string)($item['codec'] ?? ''),
                'language' => (string)($item['language'] ?? ''),
            ];
        }
        if (count($streams) > 64) {
            $errors[] = "inputs.{$index}.streams 最多 64 条";
            return [];
        }
        return $streams;
    }

    /**
     * 测试信号字段归一与校验；失败返回 null（错误已写入 $errors）。
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null
     */
    private function normalizeTestInput(array $item, int|string $index, array &$errors): ?array
    {
        $test = is_array($item['test'] ?? null) ? $item['test'] : [];
        $pattern = strtolower(trim((string)($test['pattern'] ?? 'smptebars')));
        if (!in_array($pattern, self::TEST_PATTERNS, true)) {
            $errors[] = "inputs.{$index}.test.pattern 只能是 " . implode('/', self::TEST_PATTERNS) . ' 之一';
            return null;
        }
        $size = trim((string)($test['size'] ?? '1280x720'));
        if (preg_match('/^\d{2,5}x\d{2,5}$/', $size) !== 1) {
            $errors[] = "inputs.{$index}.test.size 需形如 1280x720";
            return null;
        }
        $rate = trim((string)($test['rate'] ?? '25'));
        if (preg_match('/^\d{1,3}$/', $rate) !== 1 || (int)$rate < 1 || (int)$rate > 120) {
            $errors[] = "inputs.{$index}.test.rate 需在 1-120 之间";
            return null;
        }
        $duration = trim((string)($test['duration'] ?? ''));
        if ($duration !== '' && (preg_match('/^\d+(\.\d+)?$/', $duration) !== 1 || (float)$duration <= 0)) {
            $errors[] = "inputs.{$index}.test.duration 需为秒数";
            return null;
        }
        $audio = strtolower(trim((string)($test['audio'] ?? 'sine')));
        if (!in_array($audio, ['none', 'sine'], true)) {
            $errors[] = "inputs.{$index}.test.audio 只能是 none 或 sine";
            return null;
        }
        $frequency = (int)($test['frequency'] ?? 1000);
        if ($frequency < 20 || $frequency > 20000) {
            $errors[] = "inputs.{$index}.test.frequency 需在 20-20000 之间";
            return null;
        }
        $font = trim((string)($test['fontFile'] ?? ''));
        if ($font !== '' && (!is_file($font) || !is_readable($font))) {
            $errors[] = "inputs.{$index}.test.fontFile 字体文件不存在或不可读: {$font}";
            return null;
        }
        return [
            'pattern' => $pattern,
            'size' => $size,
            'rate' => (int)$rate,
            'duration' => $duration,
            'audio' => $audio,
            'frequency' => $frequency,
            'timecode' => filter_var($test['timecode'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'fontFile' => $font,
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function normalizeOutputs(mixed $raw, array &$errors, array $hlsOptions = []): array
    {
        if (!is_array($raw)) {
            $errors[] = 'outputs 必须是数组';
            return [];
        }

        $allowed = ['hls', 'dash', 'flv', 'rtmp', 'srt', 'udp', 'file', 'image2'];
        $outputs = [];
        foreach ($raw as $index => $item) {
            if (!is_array($item)) {
                $errors[] = "outputs.{$index} 必须是对象";
                continue;
            }
            // C14：水印只能在编码参数里配置；tvlist 水印字段不生效，必须明确拒绝并给迁移提示。
            $watermarkFields = [];
            if (array_key_exists('watermark', $item)) {
                $watermarkFields[] = "outputs.{$index}.watermark";
            }
            if (is_array($item['overlay'] ?? null) && array_key_exists('watermark', (array)$item['overlay'])) {
                $watermarkFields[] = "outputs.{$index}.overlay.watermark";
            }
            if ($watermarkFields !== []) {
                $errors[] = implode('/', $watermarkFields)
                    . ': 水印只能在编码参数中配置，请迁移到编码参数 watermark.items（tvlist 水印字段不生效）';
                continue;
            }
            $this->rejectUnknownKeys($item, [
                'name', 'type', 'profile', 'path', 'url', 'target', 'segment', 'list', 'map', 'abr', 'deleteThreshold', 'storage', 'pathMode',
                // P1-5：旧版 outputs[].publish.*（mode/root/storage/access/port）仅兼容读取，不再作为新配置入口。
                'publish',
            ], "outputs.{$index}", $errors);
            // T4-98：输出目录模式 follow（跟随服务访问缺省根）或 custom（用户自定义目录）。
            $pathMode = strtolower(trim((string)($item['pathMode'] ?? '')));
            if ($pathMode !== '' && !in_array($pathMode, ['follow', 'custom'], true)) {
                $errors[] = "outputs.{$index}.pathMode 只能是 follow/custom";
                $pathMode = '';
            }
            // T4-81：输出级存储（仅 HLS/DASH 有效）：mode=memory|disk、mount、root。
            $storageMode = '';
            $storageMount = '';
            $storageRoot = '';
            $storageRaw = $item['storage'] ?? null;
            if ($storageRaw !== null && $storageRaw !== '') {
                if (!is_array($storageRaw)) {
                    $errors[] = "outputs.{$index}.storage 必须是对象";
                } else {
                    $this->rejectUnknownKeys($storageRaw, ['mode', 'mount', 'root'], "outputs.{$index}.storage", $errors);
                    $storageMode = strtolower(trim((string)($storageRaw['mode'] ?? '')));
                    if ($storageMode !== '' && !in_array($storageMode, ['memory', 'disk'], true)) {
                        $errors[] = "outputs.{$index}.storage.mode 只能是 memory/disk";
                        $storageMode = '';
                    }
                    $storageMount = trim((string)($storageRaw['mount'] ?? ''));
                    $storageRoot = trim((string)($storageRaw['root'] ?? ''));
                    if ($storageRoot !== '' && preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $storageRoot) === 1) {
                        $errors[] = "outputs.{$index}.storage.root 不能包含 ..";
                        $storageRoot = '';
                    }
                }
            }
            $type = strtolower((string)($item['type'] ?? ''));
            if (!in_array($type, $allowed, true)) {
                $errors[] = "outputs.{$index}.type 必须是 " . implode('/', $allowed) . ' 之一';
                continue;
            }
            $name = trim((string)($item['name'] ?? ''));
            if ($name === '') {
                $name = 'out' . ($index + 1);
            }
            $abr = $this->normalizeAbr($item['abr'] ?? null, $index, $errors);
            $profile = trim((string)($item['profile'] ?? ''));
            // ABR 的各档编码参数在 abr.renditions.M.profile 里；输出级 profile 可省略，默认取第一档。
            if ($profile === '' && $abr['enabled'] && isset($abr['renditions'][0]['profile'])) {
                $profile = (string)$abr['renditions'][0]['profile'];
            }
            if ($profile === '' && !$abr['enabled']) {
                $errors[] = "outputs.{$index}.profile 不能为空";
                continue;
            }
            $target = trim((string)($item['url'] ?? $item['path'] ?? ''));
            $isFileType = in_array($type, ['hls', 'dash', 'image2'], true);
            if ($target === '' && !$isFileType) {
                $errors[] = "outputs.{$index} 必须提供 url 或 path";
                continue;
            }
            $segment = max(1, (int)($item['segment'] ?? 10));
            $list = max(1, (int)($item['list'] ?? 6));
            // W65/T4-82：HLS 过期切片删除余量（-hls_delete_threshold）：列表之外再多留几个片段；
            // 显式值范围 1-100（0 拒绝）；未指定时在 plan 阶段按存储解析默认（内存输出 1 / 磁盘 3）。
            $deleteThreshold = -1;
            $rawDeleteThreshold = $item['deleteThreshold'] ?? null;
            if ($rawDeleteThreshold !== null && $rawDeleteThreshold !== '') {
                $deleteText = is_int($rawDeleteThreshold) ? (string)$rawDeleteThreshold : trim((string)$rawDeleteThreshold);
                if (ctype_digit($deleteText) !== true || (int)$deleteText < 1 || (int)$deleteText > 100) {
                    $errors[] = "outputs.{$index}.deleteThreshold 需为 1-100 的整数（内存输出默认 1 / 磁盘默认 3，0 不允许）";
                } else {
                    $deleteThreshold = (int)$deleteText;
                }
            }
            $outputs[] = [
                'name' => $name,
                'type' => $type,
                'profile' => $profile,
                'path' => trim((string)($item['path'] ?? '')),
                'url' => trim((string)($item['url'] ?? '')),
                'target' => $target,
                'segment' => $segment,
                'list' => $list,
                'deleteThreshold' => $deleteThreshold,
                'map' => trim((string)($item['map'] ?? '')),
                'options' => is_array($item['options'] ?? null) ? $item['options'] : [],
                'abr' => $abr,
                // T4-81：输出级存储声明（未声明由 plan 按频道 storage.type 兼容映射与默认派生）。
                'pathMode' => $pathMode,
                'storageMode' => $storageMode,
                'storageMount' => $storageMount,
                'storageRoot' => $storageRoot,
                // T6-01：HLS 切片容器与 LL-HLS 由频道级 hls.* 决定（默认 mpegts/off）。
                'segmentType' => (string)($hlsOptions['segmentType'] ?? 'mpegts'),
                'lowLatency' => (bool)($hlsOptions['lowLatency'] ?? false),
                'partDuration' => (float)($hlsOptions['partDuration'] ?? 0.5),
                // W68：首段短切片（hls.initTime 秒；0=关闭）。
                'initTime' => (float)($hlsOptions['initTime'] ?? 0.0),
                // T4-83：HLS 输出标志（默认 temp_file、independent_segments；可选 program_date_time）。
                'flags' => is_array($hlsOptions['flags'] ?? null) ? $hlsOptions['flags'] : ['temp_file', 'independent_segments'],
            ];
        }
        return $outputs;
    }

    /** T6-03：encode.multiPass 开关（默认 off，直播默认禁用）。 */
    private function multiPassEnabled(ChannelConfig $config): bool
    {
        $raw = $config->get('encode.multiPass', false);
        if (is_bool($raw)) {
            return $raw;
        }
        return in_array(strtolower(trim((string)$raw)), ['on', 'true', '1', 'yes'], true);
    }

    /**
     * 频道级响度模式：off/ebu/dialnorm（也兼容历史数值写法）。
     */    private function loudnessMode(ChannelConfig $config): string
    {
        $raw = strtolower(trim((string)$config->get('audio.loudness', 'off')));
        if ($raw === '' || $raw === 'off' || $raw === 'false' || $raw === '0') {
            return 'off';
        }
        return $raw;
    }

    /**
     * T6-01：HLS 切片容器与 LL-HLS 选项（默认 mpegts/off，保证既有 argv 不变）。
     *
     * @return array{segmentType:string,lowLatency:bool,partDuration:float}
     */
    private function normalizeHlsOptions(ChannelConfig $config, RuntimeContext $context, array &$errors): array
    {
        $segmentType = strtolower(trim((string)$config->get('hls.segmentType', 'mpegts')));
        if (!in_array($segmentType, ['mpegts', 'fmp4'], true)) {
            $errors[] = 'hls.segmentType 只能是 mpegts/fmp4';
            $segmentType = 'mpegts';
        }
        $lowLatencyRaw = $config->get('hls.lowLatency', 'off');
        $lowLatency = is_bool($lowLatencyRaw)
            ? $lowLatencyRaw
            : in_array(strtolower(trim((string)$lowLatencyRaw)), ['on', 'true', '1', 'yes'], true);
        $partDuration = (float)$config->get('hls.partDuration', 0.5);
        if ($partDuration < 0.2 || $partDuration > 5.0) {
            $errors[] = 'hls.partDuration 需在 0.2-5 秒之间';
            $partDuration = 0.5;
        }
        if ($lowLatency && $segmentType !== 'fmp4') {
            $errors[] = 'hls.lowLatency=on 需要 hls.segmentType=fmp4（mpegts 不支持 LL-HLS）';
        }
        if ($lowLatency && !$this->supportsLowLatency($context)) {
            $errors[] = '当前转码组件不支持 LL-HLS（缺少 -hls_part），请关闭 hls.lowLatency 或升级组件';
        }
        // W68：启动时首段短切片时长（hls.initTime，默认 1s 开启；off/0 关闭）。
        $initRaw = $config->get('hls.initTime', '1s');
        $initTime = 1.0;
        if ($initRaw === false || $initRaw === null) {
            $initTime = 0.0;
        } elseif (is_int($initRaw) || is_float($initRaw)) {
            $initTime = (float)$initRaw;
        } else {
            $initText = strtolower(trim((string)$initRaw));
            if ($initText === '' || in_array($initText, ['off', 'false', 'no', 'disabled'], true)) {
                $initTime = 0.0;
            } elseif (preg_match('/^(\d+(?:\.\d+)?)s?$/', $initText, $m) === 1) {
                $initTime = (float)$m[1];
            } else {
                $errors[] = 'hls.initTime 只能是 off、0 或秒数（如 1s、0.5s）';
                $initTime = 1.0;
            }
        }
        if ($initTime < 0 || $initTime > 60) {
            $errors[] = 'hls.initTime 需在 0-60 秒之间';
            $initTime = 1.0;
        }
        // T4-83：HLS 输出标志——默认 temp_file + independent_segments；可选 program_date_time；其余拒绝（422 hls.flag.unsupported）。
        $flags = ['temp_file', 'independent_segments'];
        $rawFlags = $config->get('hls.flags', null);
        $requestedFlags = [];
        if (is_array($rawFlags)) {
            $requestedFlags = $rawFlags;
        } elseif (is_string($rawFlags) && trim($rawFlags) !== '') {
            $requestedFlags = preg_split('/[\s,]+/', trim($rawFlags)) ?: [];
        }
        $allowedFlags = ['temp_file', 'independent_segments', 'program_date_time'];
        $unsupportedMessage = '；可用：temp_file、independent_segments（默认启用）、program_date_time（可选）';
        foreach ($requestedFlags as $flag) {
            $flagName = strtolower(trim((string)$flag));
            if ($flagName === '') {
                continue;
            }
            if (in_array($flagName, $allowedFlags, true)) {
                if (!in_array($flagName, $flags, true)) {
                    $flags[] = $flagName;
                }
                continue;
            }
            $errors[] = 'hls.flag.unsupported: 不支持 HLS 选项 ' . $flagName . $unsupportedMessage;
        }
        foreach ([
            'hls.segmentSize' => '-hls_segment_size', 'hls.enc' => '-hls_enc', 'hls.encKey' => '-hls_enc_key',
            'hls.encKeyUrl' => '-hls_enc_key_url', 'hls.encIv' => '-hls_enc_iv', 'hls.periodicRekey' => 'periodic_rekey',
            'hls.secondLevelSegment' => 'second_level_segment_*', 'hls.fmp4InitResend' => '-hls_fmp4_init_resend',
        ] as $rejectKey => $rejectLabel) {
            $rejectValue = $config->get($rejectKey, null);
            if ($rejectValue !== null && $rejectValue !== '' && $rejectValue !== false) {
                $errors[] = 'hls.flag.unsupported: 不支持 HLS 选项 ' . $rejectLabel . $unsupportedMessage;
            }
        }
        return [
            'segmentType' => $segmentType,
            'lowLatency' => $lowLatency,
            'partDuration' => $partDuration,
            'initTime' => $initTime,
            'flags' => $flags,
        ];
    }

    /**
     * LL-HLS 能力判定：ffmpeg 的 hls 复用器需提供 -hls_part 选项。
     * 结果缓存（守护进程长驻），失败按不支持处理。
     */
    private function supportsLowLatency(RuntimeContext $context): bool
    {
        static $cache = [];
        $bin = (string)$context->ffmpeg;
        if (array_key_exists($bin, $cache)) {
            return $cache[$bin];
        }
        $descriptors = [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open([$bin, '-hide_banner', '-h', 'muxer=hls'], $descriptors, $pipes);
        if (!is_resource($process)) {
            return $cache[$bin] = false;
        }
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return $cache[$bin] = (str_contains($out . $err, '-hls_part') || str_contains($out . $err, '-hls_ll'));
    }

    /**
     * HLS 输出参数：默认（mpegts/off）与历史 argv 逐字节一致；开启 fmp4/LL-HLS 才追加。
     *
     * @param list<string> $argv
     * @return list<string>
     */
    private function appendHlsArgs(array $argv, array $output, string $dir, string $playlist): array
    {
        $fastStart = $this->hlsFastStart($output);
        $argv[] = '-f';
        $argv[] = 'hls';
        $argv[] = '-hls_time';
        $argv[] = (string)$output['segment'];
        if ($fastStart) {
            // W68：启动后前 list 个切片按 initTime 切短，尽快凑够可播列表。
            $argv[] = '-hls_init_time';
            $argv[] = $this->formatSeconds((float)$output['initTime']);
        }
        $argv[] = '-hls_list_size';
        $argv[] = (string)$output['list'];
        $argv[] = '-hls_flags';
        // W65：过期切片自动删除；T4-83：默认 temp_file+independent_segments（可选 program_date_time）；
        // W68：ffmpeg 的 append_list 模式不支持 hls_init_time，首段短切片生效时去掉 append_list。
        $argv[] = $this->hlsFlagsValue($output, $fastStart);
        $argv[] = '-hls_delete_threshold';
        $argv[] = (string)max(0, (int)($output['deleteThreshold'] ?? 3));
        $argv[] = '-hls_start_number_source';
        $argv[] = 'epoch';
        $fmp4 = strtolower((string)($output['segmentType'] ?? 'mpegts')) === 'fmp4';
        if ($fmp4) {
            $argv[] = '-hls_segment_type';
            $argv[] = 'fmp4';
            $argv[] = '-hls_fmp4_init_filename';
            $argv[] = 'init.mp4';
        }
        if (!empty($output['lowLatency'])) {
            // 仅当组件支持 -hls_part 才会走到这里（normalizeHlsOptions 已校验）。
            $argv[] = '-hls_part';
            $argv[] = rtrim(rtrim(number_format((float)($output['partDuration'] ?? 0.5), 3, '.', ''), '0'), '.');
        }
        $argv[] = '-hls_segment_filename';
        $argv[] = $dir . ($fmp4 ? '/%06d.m4s' : '/%06d.ts');
        $argv[] = $playlist;
        return $argv;
    }

    /**
     * ABR 主从配置（T4-35 第二步）：只做字段级归一/校验，档位 profile 的解析放到 plan 阶段。
     *
     * @return array{enabled:bool,renditions:list<array{profile:string,name:string,bandwidth:?int}>}
     */
    private function normalizeAbr(mixed $raw, int|string $index, array &$errors): array
    {
        $result = ['enabled' => false, 'renditions' => []];
        if ($raw === null || $raw === []) {
            return $result;
        }
        $prefix = "outputs.{$index}.abr";
        if (!is_array($raw)) {
            $errors[] = "{$prefix} 必须是对象";
            return $result;
        }
        // 未知子键必须拒绝（和 options.* 口径一致），不能静默忽略。
        $this->rejectUnknownKeys($raw, ['enabled', 'renditions'], $prefix, $errors);
        $enabled = filter_var($raw['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $result['enabled'] = $enabled;

        $rawRenditions = $raw['renditions'] ?? [];
        if (!is_array($rawRenditions)) {
            $errors[] = "{$prefix}.renditions 必须是对象（键为 0、1 …）";
            return $result;
        }
        if ($rawRenditions !== [] && !$enabled) {
            $errors[] = "{$prefix}.enabled 必须为 true 才能配置 renditions";
            return $result;
        }
        $usedNames = [];
        foreach ($rawRenditions as $m => $rawRendition) {
            $rPrefix = "{$prefix}.renditions.{$m}";
            if (!is_array($rawRendition)) {
                $errors[] = "{$rPrefix} 必须是对象";
                continue;
            }
            $this->rejectUnknownKeys($rawRendition, ['profile', 'name', 'bandwidth'], $rPrefix, $errors);
            $profile = trim((string)($rawRendition['profile'] ?? ''));
            if ($profile === '') {
                $errors[] = "{$rPrefix}.profile 不能为空";
                continue;
            }
            // name 会替换 %v 写进文件名，只允许安全字符且不能与其他档位重名。
            $name = trim((string)($rawRendition['name'] ?? ''));
            if ($name !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
                $errors[] = "{$rPrefix}.name 只能包含字母、数字、点、下划线、短横线（会用作 %v 文件名）";
                $name = '';
            } elseif ($name !== '' && isset($usedNames[$name])) {
                $errors[] = "{$rPrefix}.name 与其他档位重复（会写同一组 %v 文件）";
                $name = '';
            }
            if ($name !== '') {
                $usedNames[$name] = true;
            }
            $bandwidth = null;
            $rawBandwidth = $rawRendition['bandwidth'] ?? null;
            if ($rawBandwidth !== null && $rawBandwidth !== '') {
                $value = is_int($rawBandwidth) ? (string)$rawBandwidth : trim((string)$rawBandwidth);
                if (ctype_digit($value) !== true || (int)$value < 1) {
                    $errors[] = "{$rPrefix}.bandwidth 需为正整数（kbps）";
                } else {
                    $bandwidth = (int)$value;
                }
            }
            $result['renditions'][] = [
                'profile' => $profile,
                'name' => $name,
                'bandwidth' => $bandwidth,
            ];
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $output
     */
    private function isAbrEnabled(array $output): bool
    {
        return (bool)($output['abr']['enabled'] ?? false);
    }

    /**
     * ABR 档位校验（T4-35 第二步）：类型、数量、profile 存在性、分辨率差异；通过后把解析结果写回 output。
     *
     * @param array<string,mixed> $output 引用传入，成功时写入 abr.renditions[*].resolved
     * @return bool 是否通过；false 时调用方跳过该输出，已收集的错误随后统一抛出
     */
    private function prepareAbrOutput(array &$output, int|string $index, ProfileRegistry $profiles, RuntimeContext $context, array &$errors, array &$warnings): bool
    {
        $prefix = "outputs.{$index}.abr";
        $ok = true;
        if ((string)($output['type'] ?? '') !== 'hls') {
            $errors[] = "{$prefix}.enabled 只支持 HLS 输出（outputs.{$index}.type 必须为 hls）";
            $ok = false;
        }
        if (trim((string)($output['map'] ?? '')) !== '') {
            $errors[] = "outputs.{$index}.map 不能与 abr 同用（视频分支由 split 生成）";
            $ok = false;
        }
        $renditions = is_array($output['abr']['renditions'] ?? null) ? $output['abr']['renditions'] : [];
        if (count($renditions) === 0) {
            $errors[] = "{$prefix}.renditions 不能为空（ABR 至少需要两个码率）";
            return false;
        }
        if (count($renditions) < 2) {
            $errors[] = "{$prefix}.renditions 至少需要 2 个码率（当前 " . count($renditions) . ' 个）';
            $ok = false;
        }

        $resolutions = [];
        foreach ($renditions as $m => $rendition) {
            $rPrefix = "{$prefix}.renditions.{$m}";
            try {
                $profile = $profiles->resolve((string)($rendition['profile'] ?? ''));
            } catch (\RuntimeException $e) {
                $errors[] = "{$rPrefix}.profile: " . $e->getMessage();
                $ok = false;
                continue;
            }
            $output['abr']['renditions'][$m]['resolved'] = $profile;
            $video = is_array($profile['video'] ?? null) ? $profile['video'] : [];
            if ((string)($video['codec'] ?? 'copy') === 'copy') {
                $errors[] = "{$rPrefix}.profile: ABR 档位不能用 video.codec=copy（需要按档位重新编码）";
                $ok = false;
            }
            // 复用单码率的编码参数校验（preset/level/码控/能力），错误定位到具体档位。
            $this->validateProfile($profile, $output, (int)$index, $context, $errors, $warnings, $rPrefix . '.profile');
            $resolution = trim((string)($video['resolution'] ?? ''));
            if ($resolution === '') {
                $errors[] = "{$rPrefix}.profile: 编码参数缺少 video.resolution（ABR 档位必须指定分辨率）";
                $ok = false;
                continue;
            }
            $resolutions[$m] = strtolower(str_replace([' ', 'X'], ['', 'x'], $resolution));
        }
        if (count($resolutions) === count($renditions) && count(array_unique($resolutions)) < 2) {
            $errors[] = "{$prefix}.renditions 各档分辨率不能相同（需要至少两种不同分辨率才能码率自适应）";
            $ok = false;
        }
        return $ok;
    }

    private function validateProfile(array $profile, array $output, int $index, RuntimeContext $context, array &$errors, array &$warnings, ?string $fieldPrefix = null): void
    {
        // ABR 档位校验时把错误定位到 outputs.N.abr.renditions.M.profile，而不是 outputs.N。
        $field = $fieldPrefix ?? "outputs.{$index}";
        $video = is_array($profile['video'] ?? null) ? $profile['video'] : [];
        $videoCodec = (string)($video['codec'] ?? 'copy');
        $audioCodec = (string)($profile['audio']['codec'] ?? 'copy');
        $filters = is_array($profile['filters'] ?? null) ? $profile['filters'] : [];

        if ($videoCodec === 'copy' && $filters !== []) {
            $errors[] = "{$field}: video.codec=copy 时不能叠加滤镜";
        }

        // T4-40：preset/profile/level/GOP/码控在保存前校验，避免拼出 ffmpeg 不认的参数。
        $preset = trim((string)($video['preset'] ?? ''));
        if ($preset !== '') {
            $allowed = EncoderCatalog::presetsFor($videoCodec);
            if ($allowed === []) {
                $errors[] = "{$field}: 编码器 {$videoCodec} 不支持 preset";
            } elseif (EncoderCatalog::presetValid($videoCodec, $preset) === false) {
                $errors[] = "{$field}: {$videoCodec} 的 preset 只能是 " . implode('/', $allowed);
            }
        }
        $videoProfile = trim((string)($video['profile'] ?? ''));
        if ($videoProfile !== '' && !EncoderCatalog::profileValid($videoProfile)) {
            $errors[] = "{$field}: profile 无效（{$videoProfile}）";
        }
        $level = trim((string)($video['level'] ?? ''));
        if ($level !== '' && !EncoderCatalog::levelValid($level)) {
            $errors[] = "{$field}: level 需要形如 4.1";
        }
        if ((int)($video['gop'] ?? 0) < 0) {
            $errors[] = "{$field}: gop 不能为负数";
        }
        $rateControl = strtolower(trim((string)($video['rateControl'] ?? '')));
        if ($rateControl !== '' && !in_array($rateControl, ['bitrate', 'cbr', 'vbr', 'crf', 'cq'], true)) {
            $errors[] = "{$field}: rateControl 只能是 bitrate/cbr/vbr/crf/cq";
        }
        foreach (['crf' => 51, 'cq' => 51] as $key => $max) {
            $value = trim((string)($video[$key] ?? ''));
            if ($value !== '' && (!ctype_digit($value) || (int)$value > $max)) {
                $errors[] = "{$field}: {$key} 必须是 0-{$max} 的整数";
            }
        }
        $x264Params = (string)($video['x264Params'] ?? '');
        if ($x264Params !== '' && preg_match('/[\r\n\0]/', $x264Params) === 1) {
            $errors[] = "{$field}: x264/x265 参数不能包含换行";
        }

        $capabilities = $context->capabilities;
        if ($capabilities === null || !$capabilities->available) {
            $warnings[] = ['code' => 'capability.unavailable', 'field' => 'system', 'message' => '转码能力检测不可用，已跳过能力校验'];
            return;
        }

        if ($videoCodec !== 'copy' && !$capabilities->hasEncoder($videoCodec)) {
            $errors[] = "{$field}: 编码器不可用: {$videoCodec}";
        }
        if ($audioCodec !== 'copy' && !$capabilities->hasEncoder($audioCodec)) {
            $errors[] = "{$field}: 音频编码器不可用: {$audioCodec}";
        }

        $muxer = match ($output['type']) {
            'hls' => 'hls',
            'dash' => 'dash',
            'flv', 'rtmp' => 'flv',
            'udp' => 'mpegts',
            'file' => 'matroska',
            'srt' => 'mpegts',
            default => '',
        };
        if ($muxer !== '' && !$capabilities->hasMuxer($muxer)) {
            $errors[] = "{$field}: 复用器不可用: {$muxer}";
        }

        foreach ($filters as $filter) {
            $name = is_string($filter) ? preg_split('/[=,]/', $filter, 2)[0] : '';
            if ($name !== '' && !$capabilities->hasFilter($name)) {
                $errors[] = "{$field}: 滤镜不可用: {$name}";
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $outputs
     */
    private function buildProcess(
        ChannelConfig $config,
        RuntimeContext $context,
        array $input,
        array $outputs,
        array $profile,
        ?array $watermark,
        string $role,
        string $mergeKey,
        string $gpuMode,
        string $gpuVendor,
        array $extraInputs = [],
        int $passMode = 0,
        string $passLog = '',
        array $extraLabels = [],
        array $dependsOn = [],
        string $logLevel = '',
        bool $logFull = true,
    ): ProcessSpec {
        $argv = $this->buildArgv($context, $input, $outputs, $profile, $watermark, $gpuMode, $gpuVendor, $extraInputs, $passMode, $passLog, $logLevel, $logFull);
        $prepare = [];
        $outputSpecs = [];
        $primary = null;
        $names = [];

        foreach ($outputs as $output) {
            $target = (string)$output['target'];
            $isFileOutput = in_array($output['type'], ['hls', 'dash', 'file', 'image2'], true);
            if ($isFileOutput) {
                $dir = $output['path'] !== '' ? rtrim($output['path'], '/') : dirname($target);
                $prepare[] = ['kind' => 'mkdir', 'target' => $dir];
                if ($output['type'] === 'hls') {
                    // 单码率真实播放列表是 playlist.m3u8；同目录建 master.m3u8 兼容别名，保证旧链接可播。
                    // ABR（abr.enabled=true）由 ffmpeg 直接生成真实 master.m3u8，这里不加别名。
                    if (!$this->isAbrEnabled($output)) {
                        $prepare[] = ['kind' => 'alias', 'target' => 'playlist.m3u8', 'link' => $dir . '/master.m3u8'];
                    }
                }
                if ($primary === null) {
                    $primary = $output;
                }
            }
            $outputSpecs[] = ['kind' => (string)$output['type'], 'target' => $target];
            $names[] = (string)$output['name'];
        }

        $health = [new HealthProbe('process', 1000, 1000, 3)];
        if ($primary !== null) {
            // ABR 的唯一入口是 ffmpeg 生成的真实 master.m3u8；单码率仍看 playlist.m3u8。
            $primaryPath = $primary['type'] === 'hls'
                ? rtrim((string)$primary['path'], '/') . ($this->isAbrEnabled($primary) ? '/master.m3u8' : '/playlist.m3u8')
                : ($primary['type'] === 'dash' ? rtrim((string)$primary['path'], '/') . '/manifest.mpd' : (string)$primary['target']);
            $health[] = new HealthProbe('file-fresh', 2000, 1500, 3, [
                'path' => $primaryPath,
                'maxAgeMs' => 10000,
            ]);
        }

        $primaryTarget = $primary !== null
            ? ($primary['path'] !== '' ? rtrim((string)$primary['path'], '/') : (string)$primary['target'])
            : '';

        return new ProcessSpec(
            role: $role,
            binary: $context->ffmpeg,
            argv: $argv,
            cwd: null,
            env: [],
            prepare: array_values(array_unique($prepare, SORT_REGULAR)),
            health: $health,
            restart: new RestartPolicy('on-failure', 1000, 60000, 5, 600000, 900000),
            stop: new StopPolicy(15, 5000, 9, 2000),
            resources: new ResourceLimits(null, null, null, null, 50),
            log: new LogPolicy(),
            outputs: $outputSpecs,
            singletonKey: $config->name . ':' . $role,
            dependsOn: $dependsOn,
            labels: [
                'channel' => $config->name,
                'role' => $role,
                'protocol' => (string)($input['protocol'] ?? $this->detectProtocol($input['url'])),
                'roles' => implode(',', array_map(static fn (array $i): string => (string)($i['role'] ?? 'video'), array_merge([$input], $extraInputs))),
                'failoverMode' => (string)($input['failover'] ?? 'none'),
                'output' => implode(',', $names),
                'profile' => (string)$profile['reference'],
                'sourceId' => (string)($input['sourceId'] ?? '0'),
                'mergeUnit' => $mergeKey,
                'gpuMode' => $gpuMode,
                'gpuVendor' => $gpuVendor,
                'restartInterval' => (string)$config->get('lifecycle.restartInterval', 'off'),
                'restartJitter' => (string)$config->get('lifecycle.restartJitter', '5m'),
                'outputKind' => $primary !== null ? (string)$primary['type'] : '',
                'outputTarget' => $primaryTarget,
                'segmentDuration' => (string)($outputs[0]['segment'] ?? 10),
                // W66：兜底清理过期切片时据此计算保留窗口 = max(60, (list+threshold)×segment)。
                'hlsListSize' => (string)($outputs[0]['list'] ?? 6),
                'hlsDeleteThreshold' => (string)($outputs[0]['deleteThreshold'] ?? 3),
                // W67：预览/缩略图保留秒数（0=不清理）；主任务也带，只有缩略图/雪碧图批处理的频道也能被清。
                'previewRetention' => (string)$this->previewRetentionSeconds($config),
                // T4-82：预览/雪碧图目录（内存输出默认落磁盘 <media>/preview/<id>），供定期清理定位。
                'previewDir' => (string)($previewDir ?? ''),
                'stallTimeout' => (string)$config->get('health.stallTimeout', 10),
                'storageType' => ($primary !== null && (($primary['storage']['mode'] ?? 'disk') === 'memory')) ? 'tmpfs' : (strtolower(trim((string)$config->get('storage.type', 'disk'))) === 'tmpfs' ? 'tmpfs' : 'disk'),
                'storageMode' => (string)($primary['storage']['mode'] ?? 'disk'),
                'storageMount' => (string)($primary['storage']['mount'] ?? ''),
                'storageMaxBytes' => (string)($primary['effectiveMaxBytes'] ?? $this->storageMaxBytesInt($config)),
                'storageMaxBytesDerived' => !empty($primary['derivedMaxBytes']) ? '1' : '',
                'storageMaxAge' => (string)$this->storageMaxAgeSeconds($config),
                'storageRoot' => ($primary !== null && !empty($primary['storage']['legacy']) && trim((string)$config->get('storage.root', '')) !== '')
                    ? trim((string)$config->get('storage.root', ''))
                    : (string)($primary['storage']['root'] ?? trim((string)$config->get('storage.root', ''))),
                // T4-46：低优先级频道在 tmpfs 95% 保护时先暂停（输入优先级越高数值越大）。
                'priority' => (string)(int)($input['priority'] ?? 10),
            ] + $extraLabels,
            logLevel: $logLevel,
            logFull: $logFull,
        );
    }

    /**
     * T4-77：解析频道级输出记录设置。
     *  - log.ffmpegLevel: inherit（继承全局）或 error/warning/info/verbose/debug/trace；
     *  - log.fullOutput: inherit（继承全局）或 true/false。
     * 非法值写字段级错误（经 Planner 校验后返回 422），不静默回落。
     *
     * @return array{level:string,full:bool}
     */
    private function normalizeLogSettings(ChannelConfig $config, RuntimeContext $context, array &$errors): array
    {
        $globalLevel = (string)$context->logFfmpegLevel;
        if (!in_array($globalLevel, RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $globalLevel = RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        $rawLevel = $config->get('log.ffmpegLevel', 'inherit');
        $level = $globalLevel;
        if (is_string($rawLevel)) {
            $candidate = strtolower(trim($rawLevel));
            if ($candidate === '' || $candidate === 'inherit') {
                $level = $globalLevel;
            } elseif (in_array($candidate, RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
                $level = $candidate;
            } else {
                $errors[] = 'log.ffmpegLevel 只能是 inherit/' . implode('/', RuntimeContext::FFMPEG_LOG_LEVELS);
            }
        } elseif ($rawLevel !== null) {
            $errors[] = 'log.ffmpegLevel 只能是 inherit/' . implode('/', RuntimeContext::FFMPEG_LOG_LEVELS);
        }

        $globalFull = (bool)$context->logFfmpegFull;
        $rawFull = $config->get('log.fullOutput', 'inherit');
        $full = $globalFull;
        if (is_bool($rawFull)) {
            $full = $rawFull;
        } elseif (is_string($rawFull)) {
            $candidate = strtolower(trim($rawFull));
            if ($candidate === '' || $candidate === 'inherit') {
                $full = $globalFull;
            } elseif ($candidate === 'true' || $candidate === '1' || $candidate === 'on') {
                $full = true;
            } elseif ($candidate === 'false' || $candidate === '0' || $candidate === 'off') {
                $full = false;
            } else {
                $errors[] = 'log.fullOutput 只能是 inherit/true/false';
            }
        } elseif ($rawFull !== null) {
            $errors[] = 'log.fullOutput 只能是 inherit/true/false';
        }
        // 2026-12-24：完整输出开启时至少按 info 记录。0.6.x 升级后 runtime.json 可能仍保留旧默认
        // warning，此时 ffmpeg 只输出少量告警（实测约百字节），“下载完整日志”会看起来不完整；
        // 关闭「保存完整输出」才允许降到 error/warning（界面已注明不保证完整）。
        if ($full && in_array($level, ['error', 'warning'], true)) {
            $level = 'info';
        }
        return ['level' => $level, 'full' => $full];
    }

    /**
     * @param list<array<string,mixed>> $outputs
     * @param list<array<string,mixed>> $extraInputs 多输入（角色 video/audio/data）
     * @return list<string>
     */
    private function buildArgv(RuntimeContext $context, array $input, array $outputs, array $profile, ?array $watermark, string $gpuMode, string $gpuVendor, array $extraInputs = [], int $passMode = 0, string $passLog = '', string $logLevel = '', bool $logFull = true): array
    {
        // T4-77：本次运行最终级别（频道覆盖后的结果）；非法时回落默认 info。
        $level = $logLevel !== '' ? $logLevel : $context->logFfmpegLevel;
        if (!in_array($level, \Streaming\Contract\RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $level = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        // 2026-12-24：完整输出开启时 info 为最低有效级别（保证下载到标准完整输出）。
        if ($logFull && in_array($level, ['error', 'warning'], true)) {
            $level = 'info';
        }
        // 完整输出：不传 -hide_banner/-nostats 等抑制参数（保留进度统计）；关闭时保持既有行为。
        $argv = [$context->ffmpeg];
        if (!$logFull) {
            $argv[] = '-hide_banner';
        }
        $argv[] = '-loglevel';
        $argv[] = $level;
        $audioIndex = $this->appendInputArgs($argv, $input);
        $extraIndexes = [];
        // T4-41：水印图片作为额外输入追加在业务输入之后，索引按真实输入个数顺延。
        $nextInputIndex = $this->inputCount($input);
        foreach ($extraInputs as $extra) {
            $index = $nextInputIndex;
            $this->appendInputArgs($argv, $extra);
            $extraIndexes[] = ['index' => $index, 'role' => (string)($extra['role'] ?? 'video')];
            $nextInputIndex += $this->inputCount($extra);
        }

        if ($watermark !== null) {
            $imageNo = 0;
            foreach ($watermark['items'] as $itemKey => $item) {
                if (($item['type'] ?? '') !== 'image') {
                    continue;
                }
                $indexes = [];
                foreach ($item['files'] as $file) {
                    $argv[] = '-loop';
                    $argv[] = '1';
                    $argv[] = '-i';
                    $argv[] = $file;
                    $indexes[] = $nextInputIndex + $imageNo;
                    $imageNo++;
                }
                $watermark['items'][$itemKey]['inputIndexes'] = $indexes;
            }
        }

        $map = trim((string)($outputs[0]['map'] ?? ''));
        $streams = is_array($input['streams'] ?? null) ? $input['streams'] : [];
        $videoOnly = count(array_filter($outputs, static fn (array $o): bool => $o['type'] === 'image2')) === count($outputs);
        $videoSelector = '0:v';
        $audioSelector = null;
        foreach ($streams as $stream) {
            if ($videoSelector === '0:v' && ($stream['type'] ?? '') === 'video') {
                $videoSelector = '0:' . (int)$stream['index'];
            }
            if ($audioSelector === null && ($stream['type'] ?? '') === 'audio') {
                $audioSelector = '0:' . (int)$stream['index'];
            }
        }
        // ABR（T4-35 第二步）：一个 ffmpeg 进程、一组 -var_stream_map 出多档，不走 tee/普通 map 流程。
        if (count($outputs) === 1 && $this->isAbrEnabled($outputs[0])) {
            return $this->appendAbrOutputArgs(
                $argv,
                $input,
                $outputs[0],
                $profile,
                $watermark,
                $audioIndex,
                $videoSelector,
                $audioSelector,
            );
        }
        if ($watermark !== null) {
            // 图的最终输出标签由生成器返回，-map 用同一个值，避免两边写死字符串导致引用错位。
            [$graph, $graphLabel] = $this->buildWatermarkGraph($profile, $watermark, $videoSelector);
            $argv[] = '-filter_complex';
            $argv[] = $graph;
            $argv[] = '-map';
            $argv[] = '[' . $graphLabel . ']';
            if (!$videoOnly) {
                $argv[] = '-map';
                $argv[] = $audioSelector ?? ($audioIndex . ':a:0?');
            }
        } elseif ($streams !== []) {
            // T4-38：显式 PID/流选择，按解析得到的流索引映射。
            foreach ($streams as $stream) {
                if ($videoOnly && ($stream['type'] ?? '') !== 'video') {
                    continue;
                }
                $argv[] = '-map';
                $argv[] = '0:' . (int)$stream['index'];
            }
        } elseif ($map !== '') {
            foreach (preg_split('/[\s,]+/', $map) ?: [] as $spec) {
                if ($spec !== '') {
                    $argv[] = '-map';
                    $argv[] = $spec;
                }
            }
        } else {
            $argv[] = '-map';
            $argv[] = '0:v:0?';
            $videoOnly = count(array_filter($outputs, static fn (array $o): bool => $o['type'] === 'image2')) === count($outputs);
            if (!$videoOnly) {
                $argv[] = '-map';
                $argv[] = $audioIndex . ':a:0?';
            }
            foreach ($extraIndexes as $extra) {
                $stream = match ($extra['role']) {
                    'audio' => 'a',
                    'data' => 'd',
                    default => 'v',
                };
                $argv[] = '-map';
                $argv[] = $extra['index'] . ':' . $stream . ':0?';
            }
        }

        $video = is_array($profile['video'] ?? null) ? $profile['video'] : [];
        $audio = is_array($profile['audio'] ?? null) ? $profile['audio'] : [];
        $filters = is_array($profile['filters'] ?? null) ? $profile['filters'] : [];
        $allImage2 = count(array_filter($outputs, static fn (array $o): bool => $o['type'] === 'image2')) === count($outputs);

        $argv = array_merge($argv, $allImage2 ? $this->imageArgs($video) : $this->videoArgs($video));
        if (!$allImage2) {
            $argv = array_merge($argv, $this->gopArgs($video, $outputs));
            // W68：首段短切片的关键帧对齐（仅 HLS 且 initTime 生效；copy 无法强制关键帧）。
            $argv = array_merge($argv, $this->forceKeyFramesArgs($video, $outputs));
        }
        if (!$allImage2) {
            $argv = array_merge($argv, $this->audioArgs($audio));
        }
        if ($watermark === null && $filters !== []) {
            $argv[] = '-vf';
            $argv[] = implode(',', array_map('strval', $filters));
        }

        if ($passMode === 1) {
            // T6-03/0.6.1：第一遍只做统计分析，不产出文件。
            // 注意不要再加 -an：pass1 与 pass2 的输出流集合必须一致，否则当音频/视频起始
            // 时间不同（TS/RTMP 采集常见）时，-r 的 CFR 时间基准在两遍之间会差一帧，
            // 导致 x264 在末帧读 mbtree 统计时越界（Incomplete MB-tree stats file，退出码 187）。
            $argv[] = '-pass';
            $argv[] = '1';
            $argv[] = '-passlogfile';
            $argv[] = $passLog;
            $argv[] = '-f';
            $argv[] = 'null';
            $argv[] = '-';
            return $argv;
        }
        if ($passMode === 2) {
            $argv[] = '-pass';
            $argv[] = '2';
            $argv[] = '-passlogfile';
            $argv[] = $passLog;
        }

        if (count($outputs) === 1) {
            return $this->appendOutputArgs($argv, $outputs[0]);
        }

        $slaves = [];
        foreach ($outputs as $output) {
            $slaves[] = $this->teeSlave($output);
        }
        $argv[] = '-f';
        $argv[] = 'tee';
        $argv[] = implode('|', $slaves);
        return $argv;
    }

    /**
     * ABR 输出（T4-35 第二步）：filter split 出多路视频 + -var_stream_map，一个 ffmpeg 进程直接产出
     * 多档 playlist 与真实 master.m3u8；分段与 variant 列表都用 %v 模板。
     *
     * @param list<string> $argv
     * @param array<string,mixed> $input
     * @param array<string,mixed> $output
     * @param array<string,mixed> $profile 输出级编码参数（公共滤镜/水印）
     * @param array<string,mixed>|null $watermark
     * @return list<string>
     */
    private function appendAbrOutputArgs(
        array $argv,
        array $input,
        array $output,
        array $profile,
        ?array $watermark,
        int $audioIndex,
        string $videoSelector,
        ?string $audioSelector,
    ): array {
        $renditions = is_array($output['abr']['renditions'] ?? null) ? $output['abr']['renditions'] : [];
        $count = count($renditions);
        if ($count < 2) {
            // 校验阶段已经拒绝；这里兜底，避免拼出没有 -var_stream_map 的残缺 ABR 输出。
            return $argv;
        }

        $filters = is_array($profile['filters'] ?? null) ? $profile['filters'] : [];
        $graph = [];
        $base = $videoSelector;
        if ($watermark !== null) {
            [$wmGraph, $wmLabel] = $this->buildWatermarkGraph($profile, $watermark, $videoSelector);
            $graph[] = $wmGraph;
            $base = $wmLabel;
        } elseif ($filters !== []) {
            $graph[] = '[' . $videoSelector . ']' . implode(',', array_map('strval', $filters)) . '[vbase]';
            $base = 'vbase';
        }

        // split=N：只解码一路视频再分发，避免多个 -map 引用同一个输入流。
        $splitLabels = [];
        for ($i = 0; $i < $count; $i++) {
            $splitLabels[] = 'v' . $i . 'in';
        }
        $graph[] = '[' . $base . ']split=' . $count . '[' . implode('][', $splitLabels) . ']';

        // 每个档位的独立滤镜（如果有）也放在 filter_complex 里，输出标签供 -map 使用。
        $branchLabels = [];
        foreach (array_values($renditions) as $i => $rendition) {
            $resolved = is_array($rendition['resolved'] ?? null) ? $rendition['resolved'] : [];
            $renditionFilters = is_array($resolved['filters'] ?? null) ? $resolved['filters'] : [];
            if ($renditionFilters === []) {
                $branchLabels[] = $splitLabels[$i];
                continue;
            }
            $out = 'v' . $i . 'out';
            $graph[] = '[' . $splitLabels[$i] . ']' . implode(',', array_map('strval', $renditionFilters)) . '[' . $out . ']';
            $branchLabels[] = $out;
        }

        $hasAudio = $this->inputHasAudio($input, $audioSelector);
        // 音频不做 asplit：audio.codec=copy 时同一输入流可被多个输出复用，每档仍各自编码。
        $audioSource = $audioSelector ?? ($audioIndex . ':a:0');
        $argv[] = '-filter_complex';
        $argv[] = implode(';', $graph);
        foreach ($branchLabels as $i => $label) {
            $argv[] = '-map';
            $argv[] = '[' . $label . ']';
            if ($hasAudio) {
                $argv[] = '-map';
                $argv[] = $audioSource;
            }
        }

        $variants = [];
        foreach (array_values($renditions) as $i => $rendition) {
            $resolved = is_array($rendition['resolved'] ?? null) ? $rendition['resolved'] : [];
            $video = is_array($resolved['video'] ?? null) ? $resolved['video'] : ['codec' => 'copy'];
            $audio = is_array($resolved['audio'] ?? null) ? $resolved['audio'] : ['codec' => 'copy'];
            // bandwidth 是可选的码率覆盖（kbps）；显式 rateControl=crf/cq 时仍以编码参数为准。
            if (($rendition['bandwidth'] ?? null) !== null) {
                $video['bitrate'] = (string)(int)$rendition['bandwidth'] . 'k';
            }
            $argv = array_merge($argv, $this->withStreamSpecifier($this->videoArgs($video), 'v', $i));
            $argv = array_merge($argv, $this->withStreamSpecifier($this->gopArgs($video, [$output]), 'v', $i));
            // W68：ABR 每档同样在首段窗口按 initTime 强制关键帧。
            $argv = array_merge($argv, $this->withStreamSpecifier($this->forceKeyFramesArgs($video, [$output]), 'v', $i));
            if ($hasAudio) {
                $argv = array_merge($argv, $this->withStreamSpecifier($this->audioArgs($audio), 'a', $i));
            }

            $variant = 'v:' . $i;
            if ($hasAudio) {
                $variant .= ',a:' . $i;
            }
            $name = trim((string)($rendition['name'] ?? ''));
            if ($name !== '') {
                // var_stream_map 的 name 会替换 %v，让文件名带上可读档位名。
                $variant .= ',name:' . $name;
            }
            $variants[] = $variant;
        }

        $dir = rtrim((string)$output['path'], '/\\');
        $fmp4 = strtolower((string)($output['segmentType'] ?? 'mpegts')) === 'fmp4';
        $fastStart = $this->hlsFastStart($output);
        $argv[] = '-f';
        $argv[] = 'hls';
        $argv[] = '-hls_time';
        $argv[] = (string)$output['segment'];
        if ($fastStart) {
            // W68：ABR 与单路一致的首段短切片。
            $argv[] = '-hls_init_time';
            $argv[] = $this->formatSeconds((float)$output['initTime']);
        }
        $argv[] = '-hls_list_size';
        $argv[] = (string)$output['list'];
        $argv[] = '-hls_flags';
        // W65：ABR 与单路一致的过期切片删除策略；T4-83 标志；W68：initTime 生效时去掉 append_list。
        $argv[] = $this->hlsFlagsValue($output, $fastStart);
        $argv[] = '-hls_delete_threshold';
        $argv[] = (string)max(0, (int)($output['deleteThreshold'] ?? 3));
        $argv[] = '-hls_start_number_source';
        $argv[] = 'epoch';
        if ($fmp4) {
            $argv[] = '-hls_segment_type';
            $argv[] = 'fmp4';
            $argv[] = '-hls_fmp4_init_filename';
            $argv[] = 'init.mp4';
        }
        if (!empty($output['lowLatency'])) {
            $argv[] = '-hls_part';
            $argv[] = rtrim(rtrim(number_format((float)($output['partDuration'] ?? 0.5), 3, '.', ''), '0'), '.');
        }
        $argv[] = '-hls_segment_filename';
        $argv[] = $dir . ($fmp4 ? '/rendition_%v/seg_%06d.m4s' : '/rendition_%v/seg_%06d.ts');
        $argv[] = '-master_pl_name';
        $argv[] = 'master.m3u8';
        $argv[] = '-var_stream_map';
        $argv[] = implode(' ', $variants);
        $argv[] = $dir . '/rendition_%v.m3u8';
        return $argv;
    }

    /**
     * 给编码选项加流索引：-b:v → -b:v:0，-preset → -preset:v:0，-af → -filter:a:0。
     *
     * @param list<string> $args
     * @return list<string>
     */
    private function withStreamSpecifier(array $args, string $type, int $stream): array
    {
        $result = [];
        foreach ($args as $arg) {
            $arg = (string)$arg;
            if ($arg === '' || $arg[0] !== '-' || $arg === '-') {
                $result[] = $arg;
                continue;
            }
            $result[] = $this->addStreamSpecifier($arg, $type, $stream);
        }
        return $result;
    }

    private function addStreamSpecifier(string $option, string $type, int $stream): string
    {
        // -c:v / -b:a / -profile:v / -level:v 本身已指定类型，只需补索引。
        if (preg_match('/^-(?:c|b|profile|level):(v|a)$/', $option) === 1) {
            return $option . ':' . $stream;
        }
        // -vf/-af 是 -filter:v/-filter:a 的简写；按流过滤必须用完整写法。
        if ($option === '-vf' || $option === '-af') {
            return '-filter:' . $option[1] . ':' . $stream;
        }
        return $option . ':' . $type . ':' . $stream;
    }

    /**
     * ABR 是否带音频：显式流列表按解析结果判断；测试信号按 test.audio；
     * 直接写 URL 且未解析流时默认有音频（纯视频源需用 streams 显式声明，否则 a:N 会引用不存在的流）。
     *
     * @param array<string,mixed> $input
     */
    private function inputHasAudio(array $input, ?string $audioSelector): bool
    {
        if ($audioSelector !== null) {
            return true;
        }
        if (($input['kind'] ?? 'url') === 'test') {
            return (string)($input['test']['audio'] ?? 'none') !== 'none';
        }
        $streams = is_array($input['streams'] ?? null) ? $input['streams'] : [];
        return $streams === [];
    }

    /**
     * 追加一个输入及其协议参数（T4-33）：返回该输入的音频流索引口径（0 或 lavfi sine 的 1）。
     *
     * @param list<string> $argv
     * @param array<string,mixed> $input
     */
    private function appendInputArgs(array &$argv, array $input): int
    {
        if (($input['kind'] ?? 'url') === 'test') {
            $test = is_array($input['test'] ?? null) ? $input['test'] : [];
            $argv[] = '-re';
            $argv[] = '-f';
            $argv[] = 'lavfi';
            $argv[] = '-i';
            $argv[] = $this->buildTestSource($test);
            if (($test['audio'] ?? 'none') !== 'none') {
                $argv[] = '-f';
                $argv[] = 'lavfi';
                $argv[] = '-i';
                $argv[] = 'sine=frequency=' . (int)($test['frequency'] ?? 1000) . ':sample_rate=48000';
                return 1;
            }
            return 0;
        }

        $protocol = (string)($input['protocol'] ?? $this->detectProtocol($input['url']));
        if ($protocol === 'rtsp') {
            $argv[] = '-rtsp_transport';
            $argv[] = (string)($input['rtspTransport'] ?? 'tcp');
        }
        if ($protocol === 'file' || $protocol === 'lavfi') {
            if (!empty($input['loop'])) {
                $argv[] = '-stream_loop';
                $argv[] = '-1';
            }
            $argv[] = '-re';
        }
        if ((int)($input['bufferSize'] ?? 0) > 0 && in_array($protocol, ['udp', 'rtp'], true)) {
            $argv[] = '-buffer_size';
            $argv[] = (string)(int)$input['bufferSize'];
        }
        if ((int)($input['timeout'] ?? 0) > 0 && !in_array($protocol, ['file', 'lavfi'], true)) {
            $argv[] = '-rw_timeout';
            $argv[] = (string)((int)$input['timeout'] * 1000000);
        }
        $argv[] = '-i';
        $argv[] = (string)$input['url'];
        return 0;
    }

    /**
     * 一个输入实际占用的 ffmpeg 输入个数（测试信号带音频时会多一个 lavfi 输入）。
     *
     * @param array<string,mixed> $input
     */
    private function inputCount(array $input): int
    {
        if (($input['kind'] ?? 'url') === 'test') {
            $test = is_array($input['test'] ?? null) ? $input['test'] : [];
            return ($test['audio'] ?? 'none') !== 'none' ? 2 : 1;
        }
        return 1;
    }

    /**
     * @param list<string> $argv
     * @param array<string,mixed> $output
     * @return list<string>
     */
    private function appendOutputArgs(array $argv, array $output): array
    {
        $type = $output['type'];
        if ($type === 'hls') {
            $dir = rtrim($output['path'], '/');
            return $this->appendHlsArgs($argv, $output, $dir, $dir . '/playlist.m3u8');
        } elseif ($type === 'dash') {
            $dir = rtrim($output['path'], '/');
            $argv[] = '-f';
            $argv[] = 'dash';
            $argv[] = '-seg_duration';
            $argv[] = (string)$output['segment'];
            $argv[] = $dir . '/manifest.mpd';
        } elseif ($type === 'image2') {
            $dir = rtrim($output['path'], '/');
            $argv[] = '-f';
            $argv[] = 'image2';
            $argv[] = '-strftime';
            $argv[] = '1';
            // 图片序列必须是图片编码；前面按 profile 下发的 -c:v libx264 要覆盖掉。
            $argv[] = '-c:v';
            $argv[] = 'mjpeg';
            $argv[] = '-q:v';
            $argv[] = '3';
            $argv[] = $dir . '/%Y%m%d%H%M%S.jpg';
        } elseif ($type === 'flv' || $type === 'rtmp') {
            $argv[] = '-f';
            $argv[] = 'flv';
            $argv[] = $output['url'] !== '' ? $output['url'] : $output['target'];
        } elseif ($type === 'udp' || $type === 'srt') {
            $argv[] = '-f';
            $argv[] = 'mpegts';
            $argv[] = $output['url'] !== '' ? $output['url'] : $output['target'];
        } else {
            $argv[] = '-f';
            $argv[] = 'matroska';
            $argv[] = $output['target'];
        }
        return $argv;
    }

    private function teeSlave(array $output): string
    {
        $type = (string)$output['type'];
        $target = (string)($output['url'] !== '' ? $output['url'] : $output['target']);
        if ($type === 'hls') {
            $dir = rtrim((string)$output['path'], '/');
            $fastStart = $this->hlsFastStart($output);
            $options = [
                'f=hls',
                'hls_time=' . (int)$output['segment'],
            ];
            if ($fastStart) {
                // W68：tee 分支同样首段短切片。
                $options[] = 'hls_init_time=' . $this->formatSeconds((float)$output['initTime']);
            }
            $options = array_merge($options, [
                'hls_list_size=' . (int)$output['list'],
                // W65：tee 分支同样删除过期切片；tee 选项用冒号分隔，整数选项直接内联。
                // W68：initTime 生效时去掉 append_list；T4-83：默认 temp_file+independent_segments。
                'hls_flags=' . $this->hlsFlagsValue($output, $fastStart),
                'hls_delete_threshold=' . max(0, (int)($output['deleteThreshold'] ?? 3)),
                'hls_start_number_source=epoch',
                'hls_segment_filename=' . $dir . '/%06d.ts',
            ]);
            return '[' . implode(':', $options) . ']' . $dir . '/playlist.m3u8';
        }
        if ($type === 'dash') {
            return '[f=dash]' . rtrim((string)$output['path'], '/') . '/manifest.mpd';
        }
        if ($type === 'flv' || $type === 'rtmp') {
            return '[f=flv]' . $this->teeEscape($target);
        }
        if ($type === 'udp' || $type === 'srt') {
            return '[f=mpegts]' . $this->teeEscape($target);
        }
        return '[f=matroska]' . $this->teeEscape($target);
    }

    private function teeEscape(string $value): string
    {
        return str_replace('|', '\\|', $value);
    }

    /**
     * 解析水印：支持 items[] 图片/文字混排（T4-41），并兼容旧的单组 files 写法。
     * 图片项按顺序占用额外输入；文字项用 drawtext 直接叠加。
     *
     * @return array{items:list<array<string,mixed>>,files:list<string>}|null
     */
    private function resolveWatermark(array $profile, RuntimeContext $context, int $index, array &$errors, array &$warnings): ?array
    {
        $watermark = $profile['watermark'] ?? null;
        if (!is_array($watermark) || !(bool)($watermark['enabled'] ?? false)) {
            return null;
        }

        $videoCodec = (string)($profile['video']['codec'] ?? 'copy');
        if ($videoCodec === 'copy') {
            $errors[] = "outputs.{$index}: 水印模式不能使用视频 copy";
            return null;
        }

        $rawItems = $watermark['items'] ?? null;
        if (!is_array($rawItems) || $rawItems === []) {
            $legacy = $this->legacyWatermarkItem($watermark);
            $rawItems = $legacy === null ? [] : [$legacy];
        }
        if ($rawItems === []) {
            $errors[] = "outputs.{$index}: watermark.items 不能为空";
            return null;
        }

        $capabilities = $context->capabilities;
        $hasCaps = $capabilities !== null && $capabilities->available;
        $items = [];
        $images = [];
        foreach ($rawItems as $itemIndex => $raw) {
            if (!is_array($raw)) {
                $errors[] = "outputs.{$index}: watermark.items.{$itemIndex} 必须是对象";
                continue;
            }
            $type = strtolower(trim((string)($raw['type'] ?? 'image')));
            if ($type === 'text') {
                $item = $this->resolveTextWatermark($raw, $context, $index, $itemIndex, $hasCaps, $capabilities, $errors);
                if ($item !== null) {
                    $items[] = $item;
                }
                continue;
            }
            if ($type !== 'image') {
                $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.type 只能是 image 或 text";
                continue;
            }
            $item = $this->resolveImageWatermark($raw, $context, $index, $itemIndex, $hasCaps, $capabilities, $errors);
            if ($item === null) {
                continue;
            }
            foreach ($item['files'] as $file) {
                $images[] = $file;
            }
            $items[] = $item;
        }
        if ($items === []) {
            return null;
        }

        return ['items' => $items, 'files' => $images];
    }

    /**
     * 旧写法（watermark.files / mode / interval …）转成一条图片项。
     *
     * @param array<string,mixed> $watermark
     * @return array<string,mixed>|null
     */
    private function legacyWatermarkItem(array $watermark): ?array
    {
        if (!isset($watermark['files'])) {
            return null;
        }
        return [
            'type' => 'image',
            'files' => $watermark['files'],
            'mode' => $watermark['mode'] ?? 'static',
            'interval' => $watermark['interval'] ?? '10s',
            'margin' => $watermark['margin'] ?? 24,
            'opacity' => $watermark['opacity'] ?? 0.8,
            'scale' => $watermark['scale'] ?? '',
            'seed' => $watermark['seed'] ?? 1,
            'position' => $watermark['position'] ?? 'top-right',
        ];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    private function resolveImageWatermark(array $raw, RuntimeContext $context, int $index, int $itemIndex, bool $hasCaps, ?\Streaming\Kernel\CapabilityIndex $capabilities, array &$errors): ?array
    {
        $mode = strtolower(trim((string)($raw['mode'] ?? 'static')));
        $mode = match ($mode) {
            'rotate+random', 'rotate-random' => 'rotate-random',
            'random-position', 'random' => 'random',
            default => $mode,
        };
        if (!in_array($mode, ['static', 'rotate', 'random', 'rotate-random'], true)) {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.mode 必须是 static/rotate/random-position/rotate+random";
            return null;
        }

        $files = $raw['files'] ?? [];
        if (is_string($files)) {
            $files = [$files];
        }
        if (!is_array($files) || $files === []) {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.files 不能为空";
            return null;
        }
        $resolved = [];
        foreach ($files as $file) {
            if (!is_string($file) || trim($file) === '') {
                continue;
            }
            $path = $this->resolveAssetPath($context, $file);
            if ($path === null) {
                $errors[] = "outputs.{$index}: 水印文件不存在: {$file}";
                continue;
            }
            $resolved[] = $path;
        }
        if ($resolved === []) {
            return null;
        }
        if (in_array($mode, ['static', 'random'], true) && count($resolved) > 1) {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex} {$mode} 模式只允许一个水印文件";
        }

        $scale = (string)($raw['scale'] ?? '');
        $opacity = max(0.0, min(1.0, (float)($raw['opacity'] ?? 0.8)));
        if ($hasCaps) {
            if (!$capabilities->hasFilter('overlay')) {
                $errors[] = "outputs.{$index}: overlay 滤镜不可用";
            }
            if ($scale !== '' && !$capabilities->hasFilter('scale')) {
                $errors[] = "outputs.{$index}: scale 滤镜不可用";
            }
            if ($opacity < 1.0 && !$capabilities->hasFilter('colorchannelmixer')) {
                $errors[] = "outputs.{$index}: colorchannelmixer 滤镜不可用";
            }
        }

        return [
            'type' => 'image',
            'files' => $resolved,
            'mode' => $mode,
            'interval' => max(1, $this->parseDuration($raw['interval'] ?? '10s', 10)),
            'margin' => max(0, (int)($raw['margin'] ?? 24)),
            'opacity' => $opacity,
            'scale' => $scale,
            'seed' => (int)($raw['seed'] ?? 1),
            'position' => (string)($raw['position'] ?? 'top-right'),
        ];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    private function resolveTextWatermark(array $raw, RuntimeContext $context, int $index, int $itemIndex, bool $hasCaps, ?\Streaming\Kernel\CapabilityIndex $capabilities, array &$errors): ?array
    {
        $text = trim((string)($raw['text'] ?? ''));
        if ($text === '') {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.text 不能为空";
            return null;
        }
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length > 200) {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.text 超过 200 字";
            return null;
        }

        $font = trim((string)($raw['fontFile'] ?? ''));
        if ($font === '') {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.fontFile 不能为空";
            return null;
        }
        $fontPath = $this->resolveFontPath($context, $font);
        if ($fontPath === null) {
            $errors[] = "outputs.{$index}: 字体文件不存在: {$font}";
            return null;
        }

        if ($hasCaps && !$capabilities->hasFilter('drawtext')) {
            $errors[] = "outputs.{$index}: drawtext 滤镜不可用";
        }

        $enable = trim((string)($raw['enable'] ?? ''));
        if ($enable !== '' && preg_match('/^between\(t,\s*\d+(?:\.\d+)?,\s*\d+(?:\.\d+)?\)$/', $enable) !== 1) {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.enable 需要形如 between(t,0,10)";
            return null;
        }

        $fontSize = (int)($raw['fontSize'] ?? 28);
        if ($fontSize < 8 || $fontSize > 200) {
            $errors[] = "outputs.{$index}: watermark.items.{$itemIndex}.fontSize 超出 8-200";
            return null;
        }

        return [
            'type' => 'text',
            'text' => $text,
            'fontFile' => $fontPath,
            'fontSize' => $fontSize,
            'fontColor' => (string)($raw['fontColor'] ?? 'white'),
            'box' => filter_var($raw['box'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'boxColor' => (string)($raw['boxColor'] ?? 'black@0.5'),
            'opacity' => max(0.0, min(1.0, (float)($raw['opacity'] ?? 1.0))),
            'position' => (string)($raw['position'] ?? 'bottom-right'),
            'lineSpacing' => max(0, (int)($raw['lineSpacing'] ?? 4)),
            'enable' => $enable,
        ];
    }

    /**
     * @return array{0:string,1:string} [filter_complex 字符串, 最终输出标签]
     */
    private function buildWatermarkGraph(array $profile, array $watermark, string $videoSelector = '0:v'): array
    {
        $filters = is_array($profile['filters'] ?? null) ? $profile['filters'] : [];
        $graph = [];
        $base = $videoSelector;
        $finalLabel = $videoSelector;
        if ($filters !== []) {
            $graph[] = '[' . $videoSelector . ']' . implode(',', array_map('strval', $filters)) . '[vbase]';
            $base = 'vbase';
            $finalLabel = 'vbase';
        }

        $step = 0;
        $itemCount = count($watermark['items']);
        foreach ($watermark['items'] as $itemIndex => $item) {
            $step++;
            $lastItem = $itemIndex === $itemCount - 1;
            $out = $lastItem ? 'vout' : ('v' . $step);
            if (($item['type'] ?? '') === 'text') {
                $graph[] = '[' . $base . ']' . $this->drawTextFilter($item) . '[' . $out . ']';
                $base = $out;
                $finalLabel = $out;
                continue;
            }

            $files = $item['files'];
            $indexes = $item['inputIndexes'] ?? [];
            $count = count($files);
            $interval = max(1, (int)$item['interval']);
            $total = max(1, $interval * $count);
            foreach ($files as $i => $_file) {
                $label = 'wm' . $step . '_' . $i;
                $ops = [];
                if ((string)$item['scale'] !== '') {
                    $ops[] = 'scale=' . $this->scaleExpr((string)$item['scale']);
                }
                $ops[] = 'format=rgba';
                if ((float)$item['opacity'] < 1.0) {
                    $ops[] = 'colorchannelmixer=aa=' . (float)$item['opacity'];
                }
                $inputIndex = (int)($indexes[$i] ?? 0);
                $graph[] = '[' . $inputIndex . ':v]' . implode(',', $ops) . '[' . $label . ']';

                [$x, $y] = $this->watermarkPosition($item, $i);
                $enable = '';
                if (str_contains((string)$item['mode'], 'rotate') && $count > 1) {
                    $start = $i * $interval;
                    $end = ($i + 1) * $interval;
                    $enable = ":enable='between(mod(t,{$total}),{$start},{$end})'";
                }
                $last = $i === $count - 1;
                $next = $last ? $out : ('v' . $step . '_' . $i);
                $graph[] = '[' . $base . '][' . $label . ']overlay=' . $x . ':' . $y . ':format=auto' . $enable . '[' . $next . ']';
                $base = $next;
                $finalLabel = $next;
            }
        }

        return [implode(';', $graph), $finalLabel];
    }

    /**
     * 文字水印滤镜：text/fontfile/fontsize/fontcolor/背景框/透明度/位置/行距/时间窗。
     *
     * @param array<string,mixed> $item
     */
    private function drawTextFilter(array $item): string
    {
        $parts = [
            "text='" . $this->escapeDrawtext((string)$item['text']) . "'",
            'fontfile=' . $this->escapeFilterValue((string)$item['fontFile']),
            'fontsize=' . (int)$item['fontSize'],
            'fontcolor=' . $this->escapeFilterValue((string)$item['fontColor']),
        ];
        if ((float)$item['opacity'] < 1.0) {
            $parts[] = 'alpha=' . (float)$item['opacity'];
        }
        if (!empty($item['box'])) {
            $parts[] = 'box=1';
            $parts[] = 'boxcolor=' . $this->escapeFilterValue((string)$item['boxColor']);
            $parts[] = 'boxborderw=6';
        }
        [$x, $y] = $this->watermarkPosition($item, 0, true);
        $parts[] = 'x=' . $x;
        $parts[] = 'y=' . $y;
        if ((int)$item['lineSpacing'] > 0) {
            $parts[] = 'line_spacing=' . (int)$item['lineSpacing'];
        }
        if ((string)$item['enable'] !== '') {
            $parts[] = "enable='" . (string)$item['enable'] . "'";
        }
        return 'drawtext=' . implode(':', $parts);
    }

    /**
     * 位置表达式。overlay 用 w/h 表示水印图尺寸；drawtext 里 w/h 是输入画面尺寸，
     * 文字尺寸必须用 tw/th（T4-41 实测踩过：写成 w 会把文字顶到左上角）。
     *
     * @return array{0:string,1:string}
     */
    private function watermarkPosition(array $item, int $index, bool $text = false): array
    {
        $margin = (int)($item['margin'] ?? 0);
        $position = strtolower(trim((string)($item['position'] ?? 'top-right')));
        if ($position === '') {
            $position = 'top-right';
        }
        $w = $text ? 'tw' : 'w';
        $h = $text ? 'th' : 'h';
        if (str_contains((string)($item['mode'] ?? ''), 'random')) {
            $interval = max(1, (int)($item['interval'] ?? 10));
            $slot = 'floor(t/' . $interval . ')';
            $seed = (int)($item['seed'] ?? 1) + $index * 17;
            $x = $margin . '+(W-' . $w . '-2*' . $margin . ')*abs(sin(' . $slot . '*12.9898+' . $seed . '))';
            $y = $margin . '+(H-' . $h . '-2*' . $margin . ')*abs(cos(' . $slot . '*78.233+' . $seed . '))';
            return [$x, $y];
        }

        if (preg_match('/^([^,]+),\s*([^,]+)$/', $position, $m) === 1
            && preg_match('/^[0-9WwHh*+\-/(). %]+$/', $m[1]) === 1
            && preg_match('/^[0-9WwHh*+\-/(). %]+$/', $m[2]) === 1) {
            return [trim($m[1]), trim($m[2])];
        }

        return match ($position) {
            'top-left' => [(string)$margin, (string)$margin],
            'top' => ['(W-' . $w . ')/2', (string)$margin],
            'left' => [(string)$margin, '(H-' . $h . ')/2'],
            'center' => ['(W-' . $w . ')/2', '(H-' . $h . ')/2'],
            'right' => ['W-' . $w . '-' . $margin, '(H-' . $h . ')/2'],
            'bottom-left' => [(string)$margin, 'H-' . $h . '-' . $margin],
            'bottom' => ['(W-' . $w . ')/2', 'H-' . $h . '-' . $margin],
            'bottom-right' => ['W-' . $w . '-' . $margin, 'H-' . $h . '-' . $margin],
            default => ['W-' . $w . '-' . $margin, (string)$margin],
        };
    }

    /**
     * drawtext 文本转义：保留 %{...} 时间变量，其余 \ : ' , ; [ ] 全部转义。
     */
    private function escapeDrawtext(string $text): string
    {
        $placeholders = [];
        $text = preg_replace_callback('/%\{[^}]*\}/', static function (array $m) use (&$placeholders): string {
            $key = '@@TVAPTS' . count($placeholders) . '@@';
            $placeholders[$key] = $m[0];
            return $key;
        }, $text) ?? $text;
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace("'", "\\\\\\'", $text);
        $text = str_replace([':', ',', ';', '[', ']'], ['\\:', '\\,', '\\;', '\\[', '\\]'], $text);
        foreach ($placeholders as $key => $value) {
            $text = str_replace($key, $value, $text);
        }
        return $text;
    }

    /**
     * 滤镜参数值转义（字体路径、颜色等）：路径里的反斜杠统一成 /，冒号转义。
     */
    private function escapeFilterValue(string $value): string
    {
        $value = str_replace('\\', '/', $value);
        return str_replace([':', ',', "'"], ['\\:', '\\,', "\\\\\\'"], $value);
    }

    /**
     * 字体文件：绝对路径直接用；相对路径依次找 config/fonts、config/watermarks。
     */
    private function resolveFontPath(RuntimeContext $context, string $file): ?string
    {
        $file = trim($file);
        if ($file === '') {
            return null;
        }
        $isAbsolute = preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $file) === 1;
        $configDir = rtrim((string)($context->paths['config'] ?? ''), '/\\');
        $candidates = $isAbsolute
            ? [$file]
            : [$configDir . '/fonts/' . $file, $configDir . '/watermarks/' . $file];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function scaleExpr(string $scale): string
    {
        if (preg_match('/^(\d+(?:\.\d+)?)%$/', $scale, $m) === 1) {
            return 'iw*' . ((float)$m[1] / 100) . ':-1';
        }
        if (str_contains($scale, ':')) {
            return $scale;
        }
        if (is_numeric($scale)) {
            return $scale . ':-1';
        }
        return $scale;
    }

    private function resolveAssetPath(RuntimeContext $context, string $file): ?string
    {
        $file = trim($file);
        $isAbsolute = preg_match('/^(?:[A-Za-z]:[\\\\\/]|\/)/', $file) === 1;
        $path = $isAbsolute ? $file : rtrim((string)($context->paths['config'] ?? ''), '/\\') . '/watermarks/' . $file;
        return is_file($path) ? $path : null;
    }

    private function parseDuration(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(\d+)([smhd])$/', $value, $m) === 1) {
            $n = (int)$m[1];
            return match ($m[2]) {
                's' => $n,
                'm' => $n * 60,
                'h' => $n * 3600,
                'd' => $n * 86400,
                default => $default,
            };
        }
        return $default;
    }

    /** T4-83：HLS 输出标志值（基础 flags + temp_file + independent_segments [+ program_date_time]）。 */
    private function hlsFlagsValue(array $output, bool $fastStart): string
    {
        $flags = $fastStart
            ? 'omit_endlist+delete_segments'
            : 'append_list+omit_endlist+delete_segments';
        $flags .= '+temp_file+independent_segments';
        $extra = is_array($output['flags'] ?? null) ? $output['flags'] : [];
        if (in_array('program_date_time', $extra, true)) {
            $flags .= '+program_date_time';
        }
        return $flags;
    }

    /** W68：秒数格式化（去掉多余小数位；用于 -hls_init_time 与关键帧表达式）。 */
    private function formatSeconds(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        return $text === '' ? '0' : $text;
    }

    /**
     * W68：首段短切片是否生效——hls.initTime>0 且小于 hls_time。
     *
     * @param array<string,mixed> $output
     */
    private function hlsFastStart(array $output): bool
    {
        $init = (float)($output['initTime'] ?? 0);
        $segment = max(1, (int)($output['segment'] ?? 10));
        return $init > 0 && $init < $segment;
    }

    /**
     * W68：首段短切片的关键帧对齐（-force_key_frames 表达式）。
     *
     * 前 list 个切片在 initTime 边界被切开，之后回到 segment 间隔：
     *   if(lt(n_forced,list),gte(t,n_forced*init),gte(t,list*init+(n_forced-list)*segment))
     * 实测（ffmpeg 8.0.1，list=3、init=1、segment=6）：强制关键帧 0,1,2,3,9,15… → 切片 1,1,1,6,6…
     * 说明：
     * - 视频 copy 无法强制关键帧，返回空（此时 -hls_init_time 仍会加上，源关键帧够密时也有效）；
     * - 显式 video.gop 仍保留用户的 -g/-keyint_min（不覆盖）；gop 是最大关键帧间隔，
     *   本表达式只额外增加首段/切片边界的关键帧，不改变 -g 上限。
     *
     * @param array<string,mixed> $video
     * @param list<array<string,mixed>> $outputs
     * @return list<string>
     */
    private function forceKeyFramesArgs(array $video, array $outputs): array
    {
        $codec = (string)($video['codec'] ?? 'copy');
        if ($codec === '' || $codec === 'copy') {
            return [];
        }
        foreach ($outputs as $output) {
            if (($output['type'] ?? '') !== 'hls' || !$this->hlsFastStart($output)) {
                continue;
            }
            $init = (float)$output['initTime'];
            $segment = max(1, (int)($output['segment'] ?? 10));
            $list = max(1, (int)($output['list'] ?? 6));
            $expr = sprintf(
                'if(lt(n_forced,%d),gte(t,n_forced*%s),gte(t,%s+(n_forced-%d)*%s))',
                $list,
                $this->formatSeconds($init),
                $this->formatSeconds($list * $init),
                $list,
                $this->formatSeconds((float)$segment)
            );
            return ['-force_key_frames', 'expr:' . $expr];
        }
        return [];
    }

    /**
     * GOP 必须跟随切片时长，否则编码器默认关键帧间隔（如 250 帧）会决定实际切片长度，
     * 配置里的 segment 就形同虚设（实测 segment=2 却切出 10 秒）。
     *
     * @param array<string,mixed> $video
     * @param list<array<string,mixed>> $outputs
     * @return list<string>
     */
    private function gopArgs(array $video, array $outputs): array
    {
        $codec = (string)($video['codec'] ?? 'copy');
        if ($codec === '' || $codec === 'copy') {
            return [];
        }
        // 显式 GOP（帧）优先；否则跟随切片时长，避免编码器默认关键帧间隔把切片拉长。
        $explicit = (int)($video['gop'] ?? 0);
        if ($explicit > 0) {
            return ['-g', (string)$explicit, '-keyint_min', (string)$explicit];
        }
        $segment = null;
        foreach ($outputs as $output) {
            $type = (string)($output['type'] ?? '');
            if (!in_array($type, ['hls', 'dash'], true)) {
                continue;
            }
            $value = max(1, (int)($output['segment'] ?? 10));
            $segment = $segment === null ? $value : min($segment, $value);
        }
        if ($segment === null) {
            return [];
        }
        $fps = (int)($video['fps'] ?? 25);
        if ($fps <= 0) {
            $fps = 25;
        }
        $gop = max(1, $segment * $fps);
        return ['-g', (string)$gop, '-keyint_min', (string)$gop];
    }

    /**
     * 视频编码参数（T4-40）：码控细分 + preset/profile/level/GOP/tune/x264-x265。
     *
     * @return list<string>
     */
    private function videoArgs(array $video): array
    {
        $codec = (string)($video['codec'] ?? 'copy');
        if ($codec === 'copy') {
            return ['-c:v', 'copy'];
        }
        $args = ['-c:v', $codec];
        $family = EncoderCatalog::family($codec);

        if (isset($video['preset']) && $video['preset'] !== '') {
            $args[] = '-preset';
            $args[] = (string)$video['preset'];
        }
        if (isset($video['profile']) && $video['profile'] !== '') {
            $args[] = '-profile:v';
            $args[] = (string)$video['profile'];
        }
        if (isset($video['level']) && $video['level'] !== '') {
            $args[] = '-level:v';
            $args[] = (string)$video['level'];
        }
        if (isset($video['tune']) && $video['tune'] !== '') {
            $args[] = '-tune';
            $args[] = (string)$video['tune'];
        }
        if (isset($video['x264Params']) && trim((string)$video['x264Params']) !== '') {
            $option = EncoderCatalog::x264ParamsOption($codec);
            if ($option !== null) {
                $args[] = $option;
                $args[] = (string)$video['x264Params'];
            }
        }

        $args = array_merge($args, $this->rateControlArgs($video, $family));

        if (isset($video['resolution']) && $video['resolution'] !== '') {
            $args[] = '-s';
            $args[] = (string)$video['resolution'];
        }
        if (isset($video['fps']) && $video['fps'] !== '') {
            $args[] = '-r';
            $args[] = (string)$video['fps'];
        }
        if (isset($video['pixFmt']) && $video['pixFmt'] !== '') {
            $args[] = '-pix_fmt';
            $args[] = (string)$video['pixFmt'];
        }
        return $args;
    }

    /**
     * 码控参数：bitrate / CBR / VBR / CRF / CQ。
     *
     * @param array<string,mixed> $video
     * @return list<string>
     */
    private function rateControlArgs(array $video, string $family): array
    {
        $mode = strtolower(trim((string)($video['rateControl'] ?? '')));
        $bitrate = trim((string)($video['bitrate'] ?? ''));
        $maxBitrate = trim((string)($video['maxBitrate'] ?? ''));
        $bufSize = trim((string)($video['bufSize'] ?? ''));
        $crf = trim((string)($video['crf'] ?? ''));
        $cq = trim((string)($video['cq'] ?? ''));
        $args = [];

        if ($mode === 'crf' || ($mode === '' && $crf !== '')) {
            $value = $crf !== '' ? $crf : '23';
            if (in_array($family, ['x264', 'x265', 'svtav1', 'vpx'], true)) {
                $args[] = '-crf';
                $args[] = $value;
            } else {
                $args[] = '-cq';
                $args[] = $value;
            }
            return $args;
        }
        if ($mode === 'cq' || $cq !== '') {
            $value = $cq !== '' ? $cq : '23';
            $args = match ($family) {
                'nvenc' => ['-rc', 'vbr', '-cq', $value],
                'qsv' => ['-global_quality', $value],
                'amf' => ['-rc', 'cqp', '-qp_i', $value, '-qp_p', $value, '-qp_b', $value],
                'vaapi' => ['-qp', $value],
                'videotoolbox' => ['-q:v', $value],
                default => ['-crf', $value],
            };
            return $args;
        }

        if ($bitrate !== '') {
            $args[] = '-b:v';
            $args[] = $bitrate;
        }
        if ($mode === 'cbr') {
            $max = $maxBitrate !== '' ? $maxBitrate : $bitrate;
            if ($max !== '') {
                $args[] = '-minrate';
                $args[] = $max;
                $args[] = '-maxrate';
                $args[] = $max;
                $args[] = '-bufsize';
                $args[] = $bufSize !== '' ? $bufSize : $max;
            }
            if (in_array($family, ['x264', 'x265'], true)) {
                $args[] = '-x264-params';
                $args[] = 'nal-hrd=cbr';
            }
            return $args;
        }
        if ($mode === 'vbr') {
            if ($maxBitrate !== '') {
                $args[] = '-maxrate';
                $args[] = $maxBitrate;
            }
            if ($bufSize !== '') {
                $args[] = '-bufsize';
                $args[] = $bufSize;
            }
            return $args;
        }
        return $args;
    }

    /**
     * 图片序列输出（C12）：只保留画面尺寸/帧率/像素格式，不混入视频码控参数；
     * 编码器由 appendOutputArgs 固定为 mjpeg（`-c:v mjpeg` 恰好一次）。
     *
     * @return list<string>
     */
    private function imageArgs(array $video): array
    {
        $args = [];
        if (isset($video['resolution']) && $video['resolution'] !== '') {
            $args[] = '-s';
            $args[] = (string)$video['resolution'];
        }
        if (isset($video['fps']) && $video['fps'] !== '') {
            $args[] = '-r';
            $args[] = (string)$video['fps'];
        }
        if (isset($video['pixFmt']) && $video['pixFmt'] !== '') {
            $args[] = '-pix_fmt';
            $args[] = (string)$video['pixFmt'];
        }
        return $args;
    }

    /**
     * @return list<string>
     */
    private function audioArgs(array $audio): array
    {
        $codec = (string)($audio['codec'] ?? 'copy');
        if ($codec === 'copy') {
            return ['-c:a', 'copy'];
        }
        $args = ['-c:a', $codec];
        if (isset($audio['bitrate']) && $audio['bitrate'] !== '') {
            $args[] = '-b:a';
            $args[] = (string)$audio['bitrate'];
        }
        if (isset($audio['samplerate']) && $audio['samplerate'] !== '') {
            $args[] = '-ar';
            $args[] = (string)$audio['samplerate'];
        }
        if (isset($audio['channels']) && $audio['channels'] !== '') {
            $args[] = '-ac';
            $args[] = (string)$audio['channels'];
        }
        $filters = [];
        if (isset($audio['layout']) && trim((string)$audio['layout']) !== '') {
            $filters[] = 'aformat=channel_layouts=' . trim((string)$audio['layout']);
        }
        $loudness = strtolower(trim((string)($audio['loudness'] ?? '')));
        if ($loudness !== '' && $loudness !== 'off') {
            // T6-03：ebu = EBU R128 目标（-23 LUFS）；dialnorm = 编码器选项（AC3/EAC3）。
            if ($loudness === 'ebu') {
                $filters[] = 'loudnorm=I=-23:TP=-2:LRA=7';
            } elseif ($loudness === 'dialnorm') {
                $args[] = '-dialnorm';
                $args[] = '-23';
            } else {
                // 兼容既有数值写法：loudnorm=I=<数值>。
                $filters[] = 'loudnorm=I=' . $loudness . ':TP=-1.5:LRA=11';
            }
        }
        if ($filters !== []) {
            $args[] = '-af';
            $args[] = implode(',', $filters);
        }
        return $args;
    }

    /**
     * T6-04 缩略图 BATCH：从 HLS 入口按 preview.interval 抽 count 帧，落在 <hls>/preview/。
     * 复用 preview.size/format/interval；batch=1 让运行时按批处理处理（EXITED_OK、不进频道状态）。
     *
     * @param list<array<string,mixed>> $outputs
     */
    private function buildThumbnailProcess(ChannelConfig $config, RuntimeContext $context, array $outputs, array &$warnings, string $previewDir = ''): ?ProcessSpec
    {
        $hls = null;
        foreach ($outputs as $output) {
            if ($output['type'] === 'hls') {
                $hls = $output;
                break;
            }
        }
        if ($hls === null) {
            $warnings[] = ['code' => 'thumbnail.no_hls', 'field' => 'thumbnail.enabled', 'message' => '缩略图需要至少一个 HLS 输出'];
            return null;
        }
        $interval = $this->durationToSeconds((string)$config->get('preview.interval', '60s'));
        $size = (string)$config->get('preview.size', '320x180');
        $format = strtolower((string)$config->get('preview.format', 'jpg'));
        $count = max(1, min(120, (int)$config->get('thumbnail.count', 12)));
        $dir = $previewDir !== '' ? rtrim($previewDir, '/\\') : rtrim((string)$hls['path'], '/') . '/preview';
        $playlist = rtrim((string)$hls['path'], '/') . ($this->isAbrEnabled($hls) ? '/master.m3u8' : '/playlist.m3u8');
        $argv = [
            $context->ffmpeg, '-hide_banner', '-loglevel', 'error',
            '-i', $playlist,
            '-vf', 'fps=1/' . max(1, $interval) . ',scale=' . $size,
            '-frames:v', (string)$count,
            '-q:v', '3',
            '-f', 'image2',
            '-strftime', '1',
            $dir . '/%Y%m%d%H%M%S.' . $format,
        ];
        return new ProcessSpec(
            role: 'thumbnail',
            binary: $context->ffmpeg,
            argv: $argv,
            prepare: [['kind' => 'mkdir', 'target' => $dir]],
            health: [],
            restart: new RestartPolicy('on-failure', 2000, 30000, 2, 600000, 900000),
            stop: new StopPolicy(15, 2000, 9, 1000),
            resources: new ResourceLimits(null, null, null, 10, 20),
            log: new LogPolicy(),
            outputs: [['kind' => 'thumbnail', 'target' => $dir]],
            singletonKey: $config->name . ':thumbnail',
            dependsOn: ['main'],
            labels: [
                'channel' => $config->name,
                'role' => 'thumbnail',
                'protocol' => 'file',
                'output' => 'thumbnail',
                'profile' => '',
                'mergeUnit' => '',
                'batch' => '1',
                'outputKind' => '',
                'outputTarget' => $dir,
                'thumbnailCount' => (string)$count,
                'thumbnailInterval' => (string)$interval,
                'storageType' => ($dir !== '' && \Streaming\Infrastructure\StorageGuard::isTmpfs($dir) === true) ? 'tmpfs' : 'disk',
                'storageMaxBytes' => (string)$this->storageMaxBytesInt($config),
                'storageMaxAge' => (string)$this->storageMaxAgeSeconds($config),
                'storageRoot' => trim((string)$config->get('storage.root', '')),
                'awaitPlaylist' => $playlist,
            ],
            // T4-77：缩略图/预览类进程固定 error 级、不参与完整输出（保持既有行为）。
            logLevel: 'error',
            logFull: false,
        );
    }

    /**
     * T6-04 雪碧图 BATCH：等缩略图批处理完成后，把预览帧拼成雪碧图并写描述文件。
     *
     * @param list<array<string,mixed>> $outputs
     */
    private function buildSpriteProcess(ChannelConfig $config, RuntimeContext $context, array $outputs, array &$warnings, string $previewDir = ''): ?ProcessSpec
    {
        $hls = null;
        foreach ($outputs as $output) {
            if ($output['type'] === 'hls') {
                $hls = $output;
                break;
            }
        }
        if ($hls === null) {
            $warnings[] = ['code' => 'sprite.no_hls', 'field' => 'sprite.enabled', 'message' => '雪碧图需要至少一个 HLS 输出'];
            return null;
        }
        $previewOn = (bool)$config->get('preview.enabled', false);
        $thumbnailOn = (bool)$config->get('thumbnail.enabled', false);
        if (!$previewOn && !$thumbnailOn) {
            $warnings[] = [
                'code' => 'sprite.no_frames',
                'field' => 'sprite.enabled',
                'message' => '雪碧图需要 preview.enabled 或 thumbnail.enabled 之一来产生帧',
            ];
            return null;
        }
        $dir = $previewDir !== '' ? rtrim($previewDir, '/\\') : rtrim((string)$hls['path'], '/') . '/preview';
        $sprite = $dir . '/sprite.jpg';
        $json = $dir . '/sprite.json';
        $cols = max(1, min(20, (int)$config->get('sprite.cols', 5)));
        $rows = max(1, min(20, (int)$config->get('sprite.rows', 4)));
        $tile = (string)$config->get('sprite.tile', '160x90');
        $interval = max(1, $this->durationToSeconds((string)$config->get('sprite.interval', '60s')));
        $script = rtrim((string)($context->root ?? ''), '/\\') . '/bin/tva-sprite';
        $php = $context->php !== '' ? $context->php : 'php';
        $argv = [
            $php, $script,
            '--dir', $dir,
            '--cols', (string)$cols,
            '--rows', (string)$rows,
            '--tile', $tile,
            '--interval', (string)$interval,
            '--out', $sprite,
            '--json', $json,
            '--ffmpeg', $context->ffmpeg,
        ];
        // 有缩略图批处理时等它 EXITED_OK；否则跟随常驻预览进程。
        $dependsOn = $thumbnailOn ? ['thumbnail'] : ['preview'];
        $labels = [
            'channel' => $config->name,
            'role' => 'sprite',
            'protocol' => 'file',
            'output' => 'sprite',
            'profile' => '',
            'mergeUnit' => '',
            'batch' => '1',
            'outputKind' => '',
            'outputTarget' => $sprite,
            'spriteImage' => $sprite,
            'spriteDescriptor' => $json,
            'spriteCols' => (string)$cols,
            'spriteRows' => (string)$rows,
            'spriteTile' => $tile,
            'storageType' => ($dir !== '' && \Streaming\Infrastructure\StorageGuard::isTmpfs($dir) === true) ? 'tmpfs' : 'disk',
            'storageMaxBytes' => (string)$this->storageMaxBytesInt($config),
            'storageMaxAge' => (string)$this->storageMaxAgeSeconds($config),
            'storageRoot' => trim((string)$config->get('storage.root', '')),
        ];
        if ($thumbnailOn) {
            $labels['afterBatch'] = 'thumbnail';
        }
        // T6-04：周期刷新——批处理成功后按该间隔重新排队（默认 off 不写标签，行为与原来一致）。
        // 注意 durationToSeconds() 对无法解析的值回落 60，这里必须显式识别 off，否则默认就变成每 60s 刷新。
        $refreshRaw = strtolower(trim((string)$config->get('sprite.refresh', 'off')));
        $refresh = preg_match('/^\d+[smhd]$/', $refreshRaw) === 1
            ? $this->durationToSeconds($refreshRaw)
            : 0;
        if ($refresh > 0) {
            $labels['batchRefresh'] = (string)$refresh;
        }
        return new ProcessSpec(
            role: 'sprite',
            binary: $php,
            argv: $argv,
            prepare: [['kind' => 'mkdir', 'target' => $dir]],
            health: [],
            restart: new RestartPolicy('on-failure', 2000, 30000, 2, 600000, 900000),
            stop: new StopPolicy(15, 2000, 9, 1000),
            resources: new ResourceLimits(null, null, null, 5, 20),
            log: new LogPolicy(),
            outputs: [['kind' => 'sprite', 'target' => $sprite]],
            singletonKey: $config->name . ':sprite',
            dependsOn: $dependsOn,
            labels: $labels,
            logLevel: 'error',
            logFull: false,
        );
    }

    /**
     * @param list<array<string,mixed>> $outputs
     * @return ProcessSpec|null
     */
    private function buildPreviewProcess(ChannelConfig $config, RuntimeContext $context, array $outputs, array &$warnings, array &$todos, string $previewDir = ''): ?ProcessSpec
    {
        $hls = null;
        foreach ($outputs as $output) {
            if ($output['type'] === 'hls') {
                $hls = $output;
                break;
            }
        }
        if ($hls === null) {
            $warnings[] = ['code' => 'preview.no_hls', 'field' => 'preview.enabled', 'message' => '预览图需要至少一个 HLS 输出'];
            return null;
        }

        $interval = $this->durationToSeconds((string)$config->get('preview.interval', '60s'));
        $size = (string)$config->get('preview.size', '320x180');
        $format = (string)$config->get('preview.format', 'jpg');
        $dir = $previewDir !== '' ? rtrim($previewDir, '/\\') : rtrim((string)$hls['path'], '/') . '/preview';
        $pattern = $dir . '/%Y%m%d%H%M%S.' . $format;
        // ABR 的入口是 master.m3u8；单码率仍是 playlist.m3u8。
        $playlist = rtrim((string)$hls['path'], '/') . ($this->isAbrEnabled($hls) ? '/master.m3u8' : '/playlist.m3u8');

        $argv = [
            $context->ffmpeg, '-hide_banner', '-loglevel', 'error',
            '-i', $playlist,
            '-vf', 'fps=1/' . max(1, $interval) . ',scale=' . $size,
            '-q:v', '3',
            '-f', 'image2',
            '-strftime', '1',
            $pattern,
        ];

        return new ProcessSpec(
            role: 'preview',
            binary: $context->ffmpeg,
            argv: $argv,
            prepare: [['kind' => 'mkdir', 'target' => $dir]],
            health: [new HealthProbe('process', 2000, 1500, 3)],
            restart: new RestartPolicy('on-failure', 3000, 60000, 3, 600000, 900000),
            stop: new StopPolicy(15, 3000, 9, 1000),
            resources: new ResourceLimits(null, null, null, 10, 20),
            log: new LogPolicy(),
            outputs: [['kind' => 'preview', 'target' => $dir]],
            singletonKey: $config->name . ':preview',
            dependsOn: ['main'],
            labels: [
                'channel' => $config->name,
                'role' => 'preview',
                'protocol' => 'file',
                'output' => 'preview',
                'profile' => '',
                'mergeUnit' => '',
                'outputKind' => 'preview',
                'outputTarget' => $dir,
                'previewInterval' => (string)$interval,
                'previewRetention' => (string)$this->previewRetentionSeconds($config),
                'storageType' => ($dir !== '' && \Streaming\Infrastructure\StorageGuard::isTmpfs($dir) === true) ? 'tmpfs' : 'disk',
                'storageMaxBytes' => (string)$this->storageMaxBytesInt($config),
                'storageMaxAge' => (string)$this->storageMaxAgeSeconds($config),
                'storageRoot' => trim((string)$config->get('storage.root', '')),
                // 预览读取的是 HLS 入口；主任务还没切出切片就启动会立即失败（exit 254）。
                'awaitPlaylist' => $playlist,
            ],
            // T4-77：预览图进程固定 error 级、不参与完整输出（保持既有行为）。
            logLevel: 'error',
            logFull: false,
        );
    }

    /**
     * @return list<PreflightCheck>
     */
    private function buildPreflight(RuntimeContext $context, array $output, array $profile, array $errors): array
    {
        $checks = [];
        $target = $output['target'];
        $checks[] = new PreflightCheck('output-target', $target, true, '输出目标不能为空');

        if (in_array($output['type'], ['hls', 'dash', 'file'], true)) {
            $dir = $output['path'] !== '' ? $output['path'] : dirname($target);
            $checks[] = new PreflightCheck('dir-writable', $dir, true, '输出目录的父目录必须可写');
        }
        $checks[] = new PreflightCheck('template', (string)$profile['reference'], true, '编码参数必须存在');
        return $checks;
    }

    private function detectProtocol(string $url): string
    {
        // Windows 盘符路径（测试机）：C:\x 或 C:/x 都按本地文件处理，不能当成 scheme "c"。
        if (preg_match('#^[A-Za-z]:[\\\\/]#', $url) === 1) {
            return 'file';
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            return 'file';
        }
        return strtolower($scheme);
    }

    /**
     * 测试信号源表达式（lavfi）：彩条/测试图 + 可选时间码。
     *
     * @param array<string,mixed> $test
     */
    private function buildTestSource(array $test): string
    {
        $pattern = (string)($test['pattern'] ?? 'smptebars');
        $source = $pattern . '=size=' . (string)($test['size'] ?? '1280x720')
            . ':rate=' . (int)($test['rate'] ?? 25);
        $duration = trim((string)($test['duration'] ?? ''));
        if ($duration !== '') {
            $source .= ':duration=' . $duration;
        }
        if (!empty($test['timecode'])) {
            $source .= ",drawtext=text='%{pts\\:hms}':x=20:y=20:fontsize=32:fontcolor=white:box=1:boxcolor=black@0.6";
            $font = trim((string)($test['fontFile'] ?? ''));
            if ($font !== '') {
                $source .= ':fontfile=' . $font;
            }
        }
        return $source;
    }

    private function durationToSeconds(string $value): int
    {
        if (preg_match('/^(\d+)([smhd])$/', $value, $m) !== 1) {
            return 60;
        }
        $n = (int)$m[1];
        return match ($m[2]) {
            's' => $n,
            'm' => $n * 60,
            'h' => $n * 3600,
            'd' => $n * 86400,
            default => 60,
        };
    }

    /**
     * W67：预览/缩略图保留秒数（preview.retention，默认 6h）。
     * off/0 表示不做定时清理（返回 0）；无法解析时回落 6h。
     */
    private function previewRetentionSeconds(ChannelConfig $config): int
    {
        $raw = strtolower(trim((string)$config->get('preview.retention', '6h')));
        if ($raw === '' || in_array($raw, ['off', '0', 'false', 'no', 'disabled'], true)) {
            return 0;
        }
        if (preg_match('/^(\d+)([smhd])$/', $raw, $m) === 1) {
            return $this->durationToSeconds($raw);
        }
        return 21600;
    }

    /**
     * T4-46/W70：存储配置归一与校验（storage.type/root/maxBytes/maxAge）。
     *
     * - storage.type=tmpfs 时必须 storage.maxBytes>0（字段级错误，保存/计划阶段 422）；
     * - storage.root 若设置必须是绝对路径、不含 ..，tmpfs 时目录必须存在且可写（允许符号链接到内存盘）；
     * - storage.maxAge 支持 off/0 或 30s/10m/1h/1d，默认 0（不限）。
     *
     * @return array{type:string,root:string,maxBytes:int,maxAge:int}
     */
    private function normalizeStorageOptions(ChannelConfig $config, RuntimeContext $context, array &$errors, array &$warnings): array
    {
        $type = strtolower(trim((string)$config->get('storage.type', 'disk')));
        if (!in_array($type, ['disk', 'tmpfs'], true)) {
            $errors[] = 'storage.type 只能是 disk/tmpfs';
            $type = 'disk';
        }
        $storageRawData = is_array($config->data['storage'] ?? null) ? $config->data['storage'] : [];
        $maxBytesExplicit = array_key_exists('maxBytes', $storageRawData);
        $rawMax = $config->get('storage.maxBytes', 0);
        $maxBytes = 0;
        if (is_bool($rawMax) || $rawMax === null) {
            $maxBytes = 0;
        } elseif (is_int($rawMax) || is_float($rawMax)) {
            $maxBytes = (int)$rawMax;
        } else {
            $text = trim((string)$rawMax);
            if ($text !== '') {
                if (preg_match('/^\d+$/', $text) === 1) {
                    $maxBytes = (int)$text;
                } else {
                    $errors[] = 'storage.maxBytes 必须是非负整数（字节）';
                }
            }
        }
        if ($maxBytes < 0) {
            $errors[] = 'storage.maxBytes 不能为负数';
            $maxBytes = 0;
        }
        if ($type === 'tmpfs' && $maxBytes <= 0) {
            $errors[] = 'storage.maxBytes 必须大于 0（storage.type=tmpfs 时必填，用于配额与准入）';
        }
        $rawAge = $config->get('storage.maxAge', '0');
        $maxAge = 0;
        if (is_bool($rawAge) || $rawAge === null) {
            $maxAge = 0;
        } elseif (is_int($rawAge) || is_float($rawAge)) {
            $maxAge = max(0, (int)$rawAge);
        } else {
            $ageText = strtolower(trim((string)$rawAge));
            if ($ageText === '' || in_array($ageText, ['off', '0', 'false', 'no', 'disabled'], true)) {
                $maxAge = 0;
            } elseif (preg_match('/^(\d+)([smhd])$/', $ageText) === 1) {
                $maxAge = $this->durationToSeconds($ageText);
            } else {
                $errors[] = 'storage.maxAge 只能是 off、0 或时长（如 30s/10m/1h/1d）';
            }
        }
        $root = trim((string)$config->get('storage.root', ''));
        if ($root !== '') {
            if (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $root) !== 1) {
                $errors[] = 'storage.root 必须是绝对路径（例如 /dev/shm/live）';
            } elseif (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $root) === 1) {
                $errors[] = 'storage.root 不能包含 ..';
            } elseif ($type === 'tmpfs') {
                if (!is_dir($root)) {
                    $errors[] = "storage.root 目录不存在: {$root}";
                } elseif (!is_writable($root)) {
                    $errors[] = "storage.root 目录不可写: {$root}";
                }
            }
        }
        return ['type' => $type, 'root' => $root, 'maxBytes' => $maxBytes, 'maxAge' => $maxAge, 'maxBytesExplicit' => $maxBytesExplicit];
    }

    private function storageMaxBytesInt(ChannelConfig $config): int
    {
        $raw = $config->get('storage.maxBytes', 0);
        if (is_int($raw) || is_float($raw)) {
            return max(0, (int)$raw);
        }
        $text = trim((string)$raw);
        return preg_match('/^\d+$/', $text) === 1 ? (int)$text : 0;
    }

    private function storageMaxAgeSeconds(ChannelConfig $config): int
    {
        $raw = $config->get('storage.maxAge', '0');
        if (is_bool($raw) || $raw === null) {
            return 0;
        }
        if (is_int($raw) || is_float($raw)) {
            return max(0, (int)$raw);
        }
        $text = strtolower(trim((string)$raw));
        if ($text === '' || in_array($text, ['off', '0', 'false', 'no', 'disabled'], true)) {
            return 0;
        }
        return preg_match('/^(\d+)([smhd])$/', $text) === 1 ? $this->durationToSeconds($text) : 0;
    }

    /** 目录（或最近的已存在祖先）是否可写；与 PreflightRunner 的 dir-writable 口径一致。 */
    private function dirWritable(string $dir): bool
    {
        $current = $dir;
        while ($current !== '' && $current !== '.' && $current !== DIRECTORY_SEPARATOR) {
            if (is_dir($current)) {
                return is_writable($current);
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }
        return false;
    }
}
