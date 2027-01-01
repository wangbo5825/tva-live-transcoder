<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 预览（HLS 播放与预览图）目录解析（1.0.5）。
 *
 * HTTP 预览读取、手动清理与停止/删除生命周期清理共用同一口径，避免各自解析不一致：
 * - HLS 预览输出：优先主任务解析后的 output_target（含内存盘/follow），否则配置首个 HLS 输出 path；
 *   playlist.m3u8 优先，旧目录回落 master.m3u8。
 * - 预览图目录：显式 preview.path → 内存盘输出 <media>/preview/<channel_id> →
 *   HLS 输出目录下 preview/ → 旧 <media>/<name>/preview 只读回落。
 */
final class PreviewPaths
{
    public const DEFAULT_RETENTION = '6h';
    public const DEFAULT_RETENTION_SECONDS = 21600;

    /**
     * 解析频道 HLS 预览输出目录与入口。
     *
     * @param array<string,mixed> $configData 频道配置数据（ConfigLoader->data）
     * @param list<array<string,mixed>> $tasks 状态库任务行（可为空）
     * @return array{dir:string,entry:string}
     */
    public static function hlsStream(array $configData, array $tasks): array
    {
        $main = null;
        foreach ($tasks as $task) {
            if (is_array($task) && (string)($task['role'] ?? '') === 'main') {
                $main = $task;
                break;
            }
        }
        if ($main === null && $tasks !== []) {
            $first = reset($tasks);
            $main = is_array($first) ? $first : null;
        }
        $dir = '';
        if ($main !== null) {
            $resolved = StreamSummary::outputDir($configData, $main);
            if (strtolower((string)($resolved['kind'] ?? '')) === 'hls') {
                $dir = rtrim((string)($resolved['dir'] ?? ''), '/\\');
            }
        }
        if ($dir === '') {
            foreach ((array)($configData['outputs'] ?? []) as $output) {
                if (is_array($output) && strtolower((string)($output['type'] ?? '')) === 'hls') {
                    $path = trim((string)($output['path'] ?? ''));
                    if ($path !== '') {
                        $dir = rtrim($path, '/\\');
                        break;
                    }
                }
            }
        }
        $entry = '';
        if ($dir !== '') {
            if (is_file($dir . '/playlist.m3u8')) {
                $entry = 'playlist.m3u8';
            } elseif (is_file($dir . '/master.m3u8')) {
                $entry = 'master.m3u8';
            }
        }
        return ['dir' => $dir, 'entry' => $entry];
    }

    /**
     * 1.0.5：显式路径词法规范化：折叠重复分隔符与 `.` 段，保留 `..`（由调用方拒绝）。
     * POSIX 以 `/` 为分隔符；Windows 盘符与 UNC 路径以 `\` 为分隔符（`X:` 根保留为 `X:\`）。
     */
    public static function normalizeExplicitPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        // 盘符根（C: / C:\ / C:/）直接归一为 C:\
        if (preg_match('/^([A-Za-z]):[\\\\\/]?$/', $path, $m) === 1) {
            return strtoupper($m[1]) . ':\\';
        }
        $isWindows = preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 || str_starts_with($path, '\\\\');
        if ($isWindows) {
            $work = str_replace('/', '\\', $path);
            if (preg_match('/^([A-Za-z]):/', $work, $m) === 1) {
                $prefix = strtoupper($m[1]) . ':\\';
                $rest = substr($work, strlen($m[0]));
                $out = [];
                foreach (explode('\\', $rest) as $seg) {
                    if ($seg === '' || $seg === '.') {
                        continue;
                    }
                    $out[] = $seg;
                }
                return $prefix . implode('\\', $out);
            }
            $out = [];
            foreach (explode('\\', substr($work, 2)) as $seg) {
                if ($seg === '' || $seg === '.') {
                    continue;
                }
                $out[] = $seg;
            }
            return '\\\\' . implode('\\', $out);
        }
        $out = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            $out[] = $seg;
        }
        return '/' . implode('/', $out);
    }

    /**
     * 1.0.5：是否文件系统根目录（Unix `/`、Windows 盘符根 `X:\`、UNC 共享根 `\\server\share`）。
     * 用于配置校验与 realpath 后的防御纵深判断。
     */
    public static function isFilesystemRoot(string $path): bool
    {
        $path = trim($path);
        if ($path === '') {
            return false;
        }
        if (preg_match('#^[A-Za-z]:[\\\\/]?$#', $path) === 1) {
            return true;
        }
        $normalized = self::normalizeExplicitPath($path);
        if ($normalized === '/') {
            return true;
        }
        if (preg_match('#^[A-Za-z]:\\\\$#', $normalized) === 1) {
            return true;
        }
        if (str_starts_with($normalized, '\\\\')) {
            $rest = trim(substr($normalized, 2), '\\');
            if ($rest === '') {
                return true;
            }
            $segs = array_values(array_filter(
                explode('\\', $rest),
                static fn (string $seg): bool => $seg !== ''
            ));
            return count($segs) <= 2; // \\server 或 \\server\share（共享根）
        }
        return false;
    }

    /**
     * 显式 preview.path 合法性：绝对路径、不含 ..、规范化后不能是文件系统根目录。
     * 1.0.5：词法规范化后拒绝 `/`、`/.`、`/./`、`//`、`C:\.`、UNC 共享根等绕过形式；
     * 正常路径（如 `/tmp/./preview` 归一化后 `/tmp/preview`）仍允许。
     */
    public static function validExplicitPath(string $path): bool
    {
        $path = trim($path);
        if ($path === '') {
            return false;
        }
        $absolute = preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) === 1 || str_starts_with($path, '\\\\');
        if (!$absolute) {
            return false;
        }
        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path) === 1) {
            return false;
        }
        $normalized = self::normalizeExplicitPath($path);
        if ($normalized === '' || self::isFilesystemRoot($normalized)) {
            return false;
        }
        return true;
    }

    /**
     * 读取 config/publish.json 的发布设置（不存在/读取失败时返回 []，按默认 auto 解析 follow 目录）。
     *
     * @param array<string,mixed> $appConfig
     * @return array<string,mixed>
     */
    public static function publishSettingsFor(array $appConfig): array
    {
        $configDir = rtrim((string)($appConfig['paths']['config'] ?? ''), '/\\');
        if ($configDir === '') {
            return [];
        }
        $file = $configDir . '/publish.json';
        if (!is_file($file)) {
            return [];
        }
        try {
            return (new \Streaming\Kernel\PublishRegistry($file))->settings();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 解析频道全部 HLS/DASH 输出目录（含 follow 默认、memory/disk 默认与显式路径）。
     * 复用 PublishMapping::outputs（与规划/发布同一解析规则），解决 follow 输出在原始配置里无 path 的问题。
     *
     * @param array<string,mixed> $configData
     * @param array<string,mixed> $appConfig 至少含 paths（media/config 等）与 storage（可空）
     * @param array<string,mixed> $publishSettings 发布设置（空表示默认 auto）
     * @return list<array{type:string,target:string,mode:string}>
     */
    public static function resolvedOutputs(
        string $channelId,
        array $configData,
        array $appConfig,
        array $publishSettings = [],
    ): array {
        if ($channelId === '') {
            return [];
        }
        $app = [
            'paths' => is_array($appConfig['paths'] ?? null) ? $appConfig['paths'] : [],
            'storage' => is_array($appConfig['storage'] ?? null) ? $appConfig['storage'] : [],
        ];
        try {
            $settings = \Streaming\Kernel\PublishSettings::resolve($publishSettings);
            $outs = \Streaming\Kernel\PublishMapping::outputs($app, $configData, $channelId, $settings);
        } catch (\Throwable $e) {
            return [];
        }
        $resolved = [];
        foreach ($outs as $out) {
            $type = strtolower((string)($out['type'] ?? ''));
            $target = rtrim((string)($out['target'] ?? ''), '/\\');
            if ($target === '' || !in_array($type, ['hls', 'dash'], true)) {
                continue;
            }
            $resolved[] = ['type' => $type, 'target' => $target, 'mode' => strtolower((string)($out['mode'] ?? ''))];
        }
        return $resolved;
    }

    /**
     * 是否内存盘输出（决定预览图默认落 <media>/preview/<channel_id>）。
     * 传入 appConfig 时会同时识别 follow/memory 解析后的内存输出。
     *
     * @param array<string,mixed> $configData
     */
    public static function isMemoryOutput(array $configData): bool
    {
        if (strtolower((string)($configData['storage']['type'] ?? 'disk')) === 'tmpfs') {
            return true;
        }
        foreach ((array)($configData['outputs'] ?? []) as $output) {
            if (is_array($output) && strtolower((string)($output['storage']['mode'] ?? '')) === 'memory') {
                return true;
            }
        }
        return false;
    }

    /**
     * 预览图候选目录（按优先级）：显式 preview.path → 内存盘 <media>/preview/<channel_id> →
     * 已解析任务/HLS 输出目录/preview（含 follow 默认与 memory/disk）→ 旧 <media>/<name>/preview 只读回落。
     *
     * @param array<string,mixed> $configData
     * @param list<array<string,mixed>> $tasks
     * @param array<string,mixed> $appConfig 应用配置（paths/storage；用于解析 follow 默认目录）
     * @param array<string,mixed> $publishSettings 发布设置（空表示默认 auto）
     * @return list<string>
     */
    public static function imageCandidates(
        string $name,
        string $channelId,
        array $configData,
        array $tasks,
        string $mediaRoot,
        array $appConfig = [],
        array $publishSettings = [],
    ): array {
        $mediaRoot = rtrim($mediaRoot, '/\\');
        $app = $appConfig;
        $paths = is_array($app['paths'] ?? null) ? $app['paths'] : [];
        if ($mediaRoot !== '' && trim((string)($paths['media'] ?? '')) === '') {
            $paths['media'] = $mediaRoot;
        }
        $app['paths'] = $paths;
        $candidates = [];
        $explicit = trim((string)($configData['preview']['path'] ?? ''));
        if ($explicit !== '' && self::validExplicitPath($explicit)) {
            $normalizedExplicit = self::normalizeExplicitPath($explicit);
            if ($normalizedExplicit !== '' && !self::isFilesystemRoot($normalizedExplicit)) {
                $candidates[] = rtrim($normalizedExplicit, '/\\');
            }
        }
        $resolvedOutputs = self::resolvedOutputs($channelId, $configData, $app, $publishSettings);
        $hasMemory = self::isMemoryOutput($configData);
        if (!$hasMemory) {
            foreach ($resolvedOutputs as $out) {
                if ($out['mode'] === 'memory') {
                    $hasMemory = true;
                    break;
                }
            }
        }
        if ($hasMemory && $mediaRoot !== '' && $channelId !== '') {
            $candidates[] = $mediaRoot . '/preview/' . $channelId;
        }
        // 已解析任务行（含停用后保留的任务）：preview 任务 output_target 即实际预览目录，
        // HLS 任务的 preview_dir/output_target 给出实际输出目录。
        foreach ($tasks as $task) {
            if (!is_array($task)) {
                continue;
            }
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            $previewDir = trim((string)($task['preview_dir'] ?? ''));
            $target = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($previewDir !== '') {
                $candidates[] = rtrim($previewDir, '/\\');
            }
            if ($kind === 'preview' && $target !== '') {
                $candidates[] = $target;
            } elseif (in_array($kind, ['hls', 'dash'], true) && $target !== '') {
                $candidates[] = $target . '/preview';
            }
        }
        // 配置级解析（无任务行/停用频道）：follow 默认目录与显式/memory/disk 输出统一由 PublishMapping 解析。
        $stream = self::hlsStream($configData, $tasks);
        if ($stream['dir'] !== '') {
            $candidates[] = rtrim($stream['dir'], '/\\') . '/preview';
        }
        foreach ($resolvedOutputs as $out) {
            if ($out['type'] === 'hls') {
                $candidates[] = $out['target'] . '/preview';
            }
        }
        if ($mediaRoot !== '' && $name !== '') {
            $candidates[] = $mediaRoot . '/' . $name . '/preview';
        }
        return array_values(array_unique($candidates));
    }

    /**
     * 解析实际存在的预览图目录（第一个存在的候选；不存在返回 ''）。
     *
     * @param array<string,mixed> $configData
     * @param list<array<string,mixed>> $tasks
     */
    public static function resolveImageDir(
        string $name,
        string $channelId,
        array $configData,
        array $tasks,
        string $mediaRoot,
        array $appConfig = [],
        array $publishSettings = [],
    ): string {
        foreach (self::imageCandidates($name, $channelId, $configData, $tasks, $mediaRoot, $appConfig, $publishSettings) as $candidate) {
            if (!is_dir($candidate)) {
                continue;
            }
            // 1.0.5 防御纵深：解析后的真实目录若为文件系统根（如符号链接指向 /），拒绝使用。
            $real = realpath($candidate);
            if ($real !== false && self::isFilesystemRoot($real)) {
                continue;
            }
            if (self::isFilesystemRoot($candidate)) {
                continue;
            }
            return $candidate;
        }
        return '';
    }

    /**
     * preview.retention 解析为秒：默认 6h；off/0/false/no/disabled 返回 0（关闭定时清理）；无法解析回落 6h。
     *
     * @param array<string,mixed> $configData
     */
    public static function retentionSeconds(array $configData): int
    {
        $raw = strtolower(trim((string)($configData['preview']['retention'] ?? self::DEFAULT_RETENTION)));
        if ($raw === '' || in_array($raw, ['off', '0', 'false', 'no', 'disabled'], true)) {
            return 0;
        }
        if (preg_match('/^(\d+)([smhd])$/', $raw, $m) === 1) {
            $n = (int)$m[1];
            return match ($m[2]) {
                's' => $n,
                'm' => $n * 60,
                'h' => $n * 3600,
                'd' => $n * 86400,
                default => self::DEFAULT_RETENTION_SECONDS,
            };
        }
        return self::DEFAULT_RETENTION_SECONDS;
    }

    /**
     * 目录顶层是否存在可清理的预览图片（图片白名单或雪碧图产物）。避免对空目录反复做共享归属扫描。
     */
    public static function hasPreviewImages(string $dir): bool
    {
        $dir = rtrim($dir, '/\\');
        if ($dir === '' || !is_dir($dir)) {
            return false;
        }
        $root = realpath($dir);
        if ($root === false) {
            return false;
        }
        foreach (glob($root . '/*') ?: [] as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }
            $base = basename($file);
            if (preg_match('/^sprite/i', $base) === 1) {
                return true;
            }
            $ext = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
            if (in_array($ext, \Streaming\Infrastructure\CleanupManager::PREVIEW_IMAGE_EXTENSIONS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 规范化目录比较键：存在则用 realpath，否则去掉末尾分隔符。
     */
    public static function normalizeDir(string $dir): string
    {
        $dir = rtrim($dir, '/\\');
        if ($dir === '') {
            return '';
        }
        $real = realpath($dir);
        return $real !== false ? rtrim($real, '/\\') : $dir;
    }

    /**
     * 频道配置是否声明了 HLS 输出（含 path 留空的 follow 模式；仅看 outputs.type）。
     *
     * @param array<string,mixed> $configData
     */
    public static function hasHlsOutput(array $configData): bool
    {
        foreach ((array)($configData['outputs'] ?? []) as $output) {
            if (is_array($output) && strtolower((string)($output['type'] ?? '')) === 'hls') {
                return true;
            }
        }
        return false;
    }

    /**
     * 返回引用目标预览目录的其它频道列表（完整判定：显式 preview.path、任务已解析目录、
     * 配置解析的 follow/HLS/memory 默认目录、旧默认路径；统一判定，供手动/生命周期/自动清理共用）。
     *
     * @param list<string> $otherChannels
     * @param callable(string):array<string,mixed> $configDataFor
     * @param callable(string):string $channelIdFor
     * @param array<string,mixed> $appConfig 应用配置（paths/storage；用于解析 follow 目录）
     * @param array<string,mixed> $publishSettings 发布设置（空表示默认 auto）
     * @param ?callable(string):list<array<string,mixed>> $tasksFor 其它频道任务行（含已解析 preview_dir/output_target）
     * @return list<string>
     */
    public static function sharedChannels(
        string $channel,
        string $targetDir,
        array $otherChannels,
        callable $configDataFor,
        callable $channelIdFor,
        string $mediaRoot,
        array $appConfig = [],
        array $publishSettings = [],
        ?callable $tasksFor = null,
    ): array {
        $target = self::normalizeDir($targetDir);
        if ($target === '') {
            return [];
        }
        $shared = [];
        foreach ($otherChannels as $other) {
            if ($other === $channel || $other === '') {
                continue;
            }
            $data = $configDataFor($other);
            $tasks = $tasksFor !== null ? $tasksFor($other) : [];
            if (!is_array($tasks)) {
                $tasks = [];
            }
            if (!is_array($data) || $data === []) {
                continue;
            }
            $id = $channelIdFor($other);
            foreach (self::imageCandidates($other, $id, $data, $tasks, $mediaRoot, $appConfig, $publishSettings) as $candidate) {
                if (self::normalizeDir($candidate) === $target) {
                    $shared[] = $other;
                    break;
                }
            }
        }
        return $shared;
    }

    /**
     * 检查目标预览目录是否与其它频道共用以避免误删。
     *
     * @param list<string> $otherChannels
     * @param callable(string):array<string,mixed> $configDataFor
     * @param callable(string):string $channelIdFor
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $publishSettings
     * @param ?callable(string):list<array<string,mixed>> $tasksFor
     * @return string 共用该目录的其它频道名；无共用返回 ''。
     */
    public static function sharedWith(
        string $channel,
        string $targetDir,
        array $otherChannels,
        callable $configDataFor,
        callable $channelIdFor,
        string $mediaRoot,
        array $appConfig = [],
        array $publishSettings = [],
        ?callable $tasksFor = null,
    ): string {
        $shared = self::sharedChannels(
            $channel,
            $targetDir,
            $otherChannels,
            $configDataFor,
            $channelIdFor,
            $mediaRoot,
            $appConfig,
            $publishSettings,
            $tasksFor
        );
        return $shared[0] ?? '';
    }

    /**
     * 构造自动 sweep 使用的共享目录探测回调：fn(string $dir, string $channel): string。
     * 返回值是共用该目录的其它频道名（无共用返回 ''）；每次调用重新扫描 tvlist 配置、store 任务行与
     * 并读取发布设置（publish.json 可在运行期修改，不缓存）。与手动/生命周期清理共用 sharedChannels 判定。
     *
     * @param array<string,mixed> $appConfig 应用配置（paths/storage；用于解析 follow 默认目录）
     * @param ?array<string,mixed> $publishSettings 显式发布设置；null 时按 config/publish.json 实时读取
     * @return \Closure(string,string):string
     */
    public static function sharedDirProbe(
        string $tvlistDir,
        string $mediaRoot,
        ?\Streaming\Infrastructure\StateStore $store = null,
        array $appConfig = [],
        ?array $publishSettings = null,
    ): \Closure {
        $loader = new ConfigLoader();
        return static function (string $dir, string $channel) use ($tvlistDir, $mediaRoot, $store, $appConfig, $publishSettings, $loader): string {
            if (trim($dir) === '') {
                return '';
            }
            $others = [];
            foreach (ChannelName::tvlistFiles($tvlistDir) as $file) {
                $other = basename($file, '.tvlist');
                if ($other !== '' && $other !== $channel) {
                    $others[] = $other;
                }
            }
            if ($others === []) {
                return '';
            }
            $app = $appConfig;
            $paths = is_array($app['paths'] ?? null) ? $app['paths'] : [];
            if (trim((string)($paths['tvlist'] ?? '')) === '') {
                $paths['tvlist'] = $tvlistDir;
            }
            if (trim((string)($paths['media'] ?? '')) === '') {
                $paths['media'] = $mediaRoot;
            }
            $app['paths'] = $paths;
            $settings = $publishSettings ?? self::publishSettingsFor($app);
            $cache = [];
            $dataFor = static function (string $other) use ($tvlistDir, $loader, &$cache): array {
                if (isset($cache[$other])) {
                    return $cache[$other];
                }
                try {
                    $cfg = $loader->loadFile(rtrim($tvlistDir, '/\\') . DIRECTORY_SEPARATOR . $other . '.tvlist');
                    return $cache[$other] = (is_array($cfg->data) ? $cfg->data : []);
                } catch (\Throwable $e) {
                    return $cache[$other] = [];
                }
            };
            $idCache = [];
            $idFor = static function (string $other) use ($store, &$idCache): string {
                if (isset($idCache[$other])) {
                    return $idCache[$other];
                }
                if ($store !== null) {
                    $row = $store->getChannel($other);
                    $id = is_array($row) ? (string)($row['channel_id'] ?? '') : '';
                    if ($id !== '') {
                        return $idCache[$other] = $id;
                    }
                }
                return $idCache[$other] = ChannelId::derive($other, static fn (string $candidate): bool => false);
            };
            $tasksFor = $store !== null
                ? static fn (string $other): array => $store->listTasks($other)
                : null;
            $shared = self::sharedChannels($channel, $dir, $others, $dataFor, $idFor, $mediaRoot, $app, $settings, $tasksFor);
            return $shared[0] ?? '';
        };
    }
}
