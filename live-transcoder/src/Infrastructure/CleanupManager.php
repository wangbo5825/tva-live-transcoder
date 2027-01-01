<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class CleanupManager
{
    /** W66：过期切片兜底清理的最小保留窗口（秒）。 */
    public const SEGMENT_SWEEP_MIN_WINDOW = 60;
    /** T4-82：内存输出（memory）兜底清理的最小保留窗口（秒）与兜底临时文件清理。 */
    public const MEMORY_SEGMENT_SWEEP_MIN_WINDOW = 15;

    /** W70/T4-46：内存盘（tmpfs）阈值——80% 预警、90% 清理、95% 保护；清理到 88% 以下留余量。 */
    public const TMPFS_WARN_RATIO = 0.80;
    public const TMPFS_HIGH_RATIO = 0.90;
    public const TMPFS_EMERGENCY_RATIO = 0.95;
    public const TMPFS_CLEAN_TARGET = 0.88;
    public const TMPFS_ALERT_COOLDOWN = 300;
    /** tmpfs 热清理的写入保护窗口（秒）：最近写入的文件不删。 */
    public const HOT_GRACE_SECONDS = 5;

    /** @var array<string,int> channel|mount => 上次告警时间 */
    private array $lastStorageAlert = [];

    /**
     * @param ?\Closure $usageProbe fn(string $dir): ?array{total:int,free?:int,used?:int,ratio?:float,mount?:string}（测试注入）
     * @param ?\Closure $fsTypeProbe fn(string $dir): ?string（测试注入）
     * @param ?\Closure $sharedDirProbe fn(string $dir, string $channel): string（配置级共享目录探测；返回共用频道名，空=唯一归属）
     */
    public function __construct(
        private readonly StateStore $store,
        private readonly ?\Closure $usageProbe = null,
        private readonly ?\Closure $fsTypeProbe = null,
        private readonly ?\Closure $sharedDirProbe = null,
    ) {}

    private function probeUsage(string $dir): ?array
    {
        $usage = $this->usageProbe !== null ? ($this->usageProbe)($dir) : \Streaming\Infrastructure\StorageGuard::usage($dir);
        return is_array($usage) ? $usage : null;
    }

    private function probeFsType(string $dir): ?string
    {
        $fs = $this->fsTypeProbe !== null ? ($this->fsTypeProbe)($dir) : \Streaming\Infrastructure\StorageGuard::fsType($dir);
        return is_string($fs) ? $fs : null;
    }

    /**
     * W66：过期切片兜底清理间隔（秒）。
     * 配置键 runtime.segment_sweep_seconds（默认 300；0 或 off 关闭）。
     *
     * @param array<string,mixed> $config
     */
    public static function sweepIntervalSeconds(array $config): int
    {
        $raw = $config['runtime']['segment_sweep_seconds'] ?? 300;
        if (is_string($raw)) {
            $raw = strtolower(trim($raw));
            if (in_array($raw, ['off', 'false', 'no', 'disabled'], true)) {
                return 0;
            }
        }
        if (!is_numeric($raw)) {
            return 300;
        }
        $seconds = (int)$raw;
        return $seconds > 0 ? $seconds : 0;
    }

    /** W67：预览/缩略图定期清理只处理的图片扩展名（其它文件一律不动）。 */
    public const PREVIEW_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'bmp', 'gif'];

    /**
     * 兼容旧入口：等价于 sweepPreviews()（W67 起按图片白名单清理，并保护雪碧图最新一份）。
     *
     * @return array{checked:int,deleted:int,bytes:int,channels:list<string>}
     */
    public function cleanupPreviews(?int $now = null): array
    {
        return $this->sweepPreviews($now);
    }

    /**
     * W67：预览/缩略图与雪碧图定期清理（与 W66 的过期切片兜底清理同一个周期任务调用）。
     *
     * 规则：
     * - 目录：output_kind=preview 的 output_target，以及 hls/dash 输出目录下的 preview/ 子目录（同目录去重）；
     * - 保留期：任务的 preview_retention（秒，来自 preview.retention；0/off 关闭该频道清理），同目录取最大非零值；
     * - 只删 preview 目录顶层的图片文件（jpg/jpeg/png/webp/bmp/gif），且 mtime < now - retention；
     *   非图片文件、子目录、符号链接不动；不递归到 preview 之外；
     * - 雪碧图产物（文件名以 sprite 开头）：每个扩展名永远保留最新一份（UI/API 引用的当前产物，可能正被刷新写入），
     *   只有同一扩展名存在多份时才按 retention 清掉较旧的份；
     * - 共享目录保护（1.0.5）：目录被多个频道引用（任务归属多个频道，或配置级解析后目录 realpath/归一相同）
     *   视为共享目录，自动清理跳过，不删除任何图片（与手动 409、生命周期跳过同一判定口径）；
     * - 实际删除才写 storage.preview_sweep 事件（频道 + deleted/bytes/retention）。
     *
     * @return array{checked:int,deleted:int,bytes:int,channels:list<string>}
     */
    public function sweepPreviews(?int $now = null, bool $tmpfsOnly = false): array
    {
        $now ??= time();
        $checked = 0;
        $deleted = 0;
        $bytes = 0;
        $channels = [];

        // 汇总预览目录：dir => ['retention' => 秒, 'channel' => 频道, 'task' => 任务 id]
        // 同时记录每个目录被哪些频道引用（多频道即共享目录，自动清理跳过）。
        $dirs = [];
        $dirChannels = [];
        foreach ($this->store->listTasks() as $task) {
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            $target = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($target === '') {
                continue;
            }
            if ($kind === 'preview') {
                $dir = $target;
            } elseif (in_array($kind, ['hls', 'dash'], true)) {
                $taskPreviewDir = trim((string)($task['preview_dir'] ?? ''));
                $dir = $taskPreviewDir !== '' ? $taskPreviewDir : $target . DIRECTORY_SEPARATOR . 'preview';
            } else {
                continue;
            }
            if (!is_dir($dir)) {
                continue;
            }
            if ($tmpfsOnly
                && strtolower((string)($task['storage_type'] ?? '')) !== 'tmpfs'
                && $this->probeFsType($dir) !== 'tmpfs') {
                continue; // T4-82：内存 sweep 内只清理落 tmpfs 的预览/雪碧图
            }
            $retention = max(0, (int)($task['preview_retention'] ?? 0));
            $taskChannel = (string)($task['channel'] ?? '');
            if (!isset($dirs[$dir])) {
                $dirs[$dir] = [
                    'retention' => $retention,
                    'channel' => $taskChannel,
                    'task' => (string)($task['id'] ?? ''),
                ];
            } elseif ($retention > $dirs[$dir]['retention']) {
                $dirs[$dir]['retention'] = $retention;
            }
            if ($taskChannel !== '') {
                $dirChannels[$dir][$taskChannel] = true;
            }
        }

        foreach ($dirs as $dir => $meta) {
            $checked++;
            // 共享目录：任务归属多个频道即跳过；否则再用配置级探测（含未运行/无任务频道引用同一 preview.path 等）。
            $isShared = count($dirChannels[$dir] ?? []) > 1;
            if (!$isShared && $this->sharedDirProbe !== null) {
                $metaChannel = (string)$meta['channel'];
                $isShared = (string)($this->sharedDirProbe)($dir, $metaChannel) !== '';
            }
            if ($isShared) {
                continue; // 共享预览目录：自动清理不删除任何图片
            }
            $retention = (int)$meta['retention'];
            if ($retention <= 0) {
                continue; // preview.retention=off/0：不清理该频道
            }
            $cleaned = $this->cleanPreviewDirectory($dir, $retention, $now, false, true);
            $removed = $cleaned['deleted'];
            $removedBytes = $cleaned['bytes'];
            if ($removed === 0) {
                continue;
            }
            $deleted += $removed;
            $bytes += $removedBytes;
            $channel = (string)$meta['channel'];
            if ($channel !== '' && !in_array($channel, $channels, true)) {
                $channels[] = $channel;
            }
            $this->store->addEvent(
                (string)$meta['task'],
                $channel,
                'storage.preview_sweep',
                null,
                null,
                'preview_sweep',
                sprintf('deleted=%d bytes=%d retention=%ds', $removed, $removedBytes, $retention)
            );
        }

        return ['checked' => $checked, 'deleted' => $deleted, 'bytes' => $bytes, 'channels' => $channels];
    }

    /**
     * 1.0.5：清理单个预览目录（手动清理、停止/删除生命周期清理与自动 sweep 共用同一规则）。
     *
     * - 只处理目录顶层普通文件：图片白名单 jpg/jpeg/png/webp/bmp/gif；非图片、子目录、符号链接不动；
     * - $ignoreRetention=false：仅删除 mtime 早于 now-retention 的图片；$ignoreRetention=true：忽略保留期清理全部图片；
     * - 雪碧图（文件名以 sprite 开头）：$keepNewestSprite=true 时每个扩展名永远保留最新一份（停止/自动清理），
     *   较旧份按保留期/忽略保留期删除；$keepNewestSprite=false（删除频道）时全部清理；
     * - 返回实际删除的文件名列表（basename）供接口/前端更新相册。
     *
     * @return array{deleted:int,bytes:int,files:list<string>}
     */
    public function cleanPreviewDirectory(
        string $dir,
        int $retention,
        ?int $now = null,
        bool $ignoreRetention = false,
        bool $keepNewestSprite = true,
    ): array {
        $now ??= time();
        $dir = rtrim($dir, '/\\');
        if ($dir === '' || !is_dir($dir)) {
            return ['deleted' => 0, 'bytes' => 0, 'files' => []];
        }
        if (!$ignoreRetention && $retention <= 0) {
            return ['deleted' => 0, 'bytes' => 0, 'files' => []];
        }
        $cutoff = $now - max(0, $retention);
        // 目录本身可能是符号链接（显式 preview.path 指向挂载点）：边界按真实目录判断，只清其顶层文件。
        $root = realpath($dir);
        if ($root === false) {
            return ['deleted' => 0, 'bytes' => 0, 'files' => []];
        }
        // 1.0.5 防御纵深：realpath 落到文件系统根（/、盘符根、UNC 共享根）时拒绝清理，不删任何文件。
        if (\Streaming\Kernel\PreviewPaths::isFilesystemRoot($root)) {
            return ['deleted' => 0, 'bytes' => 0, 'files' => []];
        }
        $images = [];
        $sprites = [];
        foreach (glob($root . '/*') ?: [] as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }
            $base = basename($file);
            if (preg_match('/^sprite[^\/\\\\]*$/i', $base) === 1) {
                $sprites[] = $file;
                continue;
            }
            $ext = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
            if (in_array($ext, self::PREVIEW_IMAGE_EXTENSIONS, true)) {
                $images[] = $file;
            }
        }

        $deleted = 0;
        $bytes = 0;
        $files = [];
        $remove = static function (string $file) use (&$deleted, &$bytes, &$files): void {
            $size = @filesize($file) ?: 0;
            if (@unlink($file)) {
                $deleted++;
                $bytes += $size;
                $files[] = basename($file);
            }
        };

        // 雪碧图：每个扩展名保留最新一份（旧规则：只删同扩展名的较旧份）。
        $newestSprite = [];
        if ($keepNewestSprite) {
            foreach ($sprites as $file) {
                $ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
                $mtime = @filemtime($file) ?: 0;
                if (!isset($newestSprite[$ext]) || $mtime > $newestSprite[$ext]['mtime']) {
                    $newestSprite[$ext] = ['file' => $file, 'mtime' => $mtime];
                }
            }
        }
        foreach ($sprites as $file) {
            if ($keepNewestSprite) {
                $ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
                if (($newestSprite[$ext]['file'] ?? '') === $file) {
                    continue;
                }
            }
            if (!$ignoreRetention) {
                $mtime = @filemtime($file) ?: 0;
                if ($mtime > $cutoff) {
                    continue;
                }
            }
            $remove($file);
        }
        foreach ($images as $file) {
            if (!$ignoreRetention) {
                $mtime = @filemtime($file);
                if ($mtime === false || $mtime > $cutoff) {
                    continue;
                }
            }
            $remove($file);
        }
        return ['deleted' => $deleted, 'bytes' => $bytes, 'files' => $files];
    }

    /**
     * T3-05/T3-11：存储配额热清理。
     * 阈值 80% 预警、90% 热清理、95% 紧急；只删除过期切片（不删当前 playlist 引用、
     * 最新切片与 5s 内仍在写的文件），清理到 90% 以下即停。
     *
     * @return array{checked:int,alerted:int,deleted:int,bytes:int}
     */
    public function enforceQuota(?int $now = null): array
    {
        $now ??= time();
        $checked = 0;
        $alerted = 0;
        $deleted = 0;
        $bytes = 0;

        foreach ($this->store->listTasks() as $task) {
            $max = (int)($task['storage_max_bytes'] ?? 0);
            $target = (string)($task['output_target'] ?? '');
            $kind = (string)($task['output_kind'] ?? '');
            // 预览图走保留期清理；无配额或无目录的任务跳过。
            if ($max <= 0 || $target === '' || $kind === 'preview' || !is_dir($target)) {
                continue;
            }
            $checked++;
            $used = $this->recursiveSize($target);
            $ratio = $used / $max;
            if ($ratio >= 0.8) {
                $level = $ratio >= 0.95 ? 'storage.emergency' : ($ratio >= 0.9 ? 'storage.high' : 'storage.warn');
                $alerted += $this->storageAlert($task, $now, $level, $used, $max);
            }
            if ($ratio < 0.9) {
                continue;
            }
            $trim = $this->trimDirectory($target, (int)floor($max * 0.9));
            if ($trim['deleted'] > 0) {
                $deleted += $trim['deleted'];
                $bytes += $trim['bytes'];
                $this->store->addEvent(
                    (string)$task['id'],
                    (string)$task['channel'],
                    'storage.cleaned',
                    null,
                    null,
                    'storage.cleaned',
                    sprintf('deleted=%d bytes=%d used=%d max=%d', $trim['deleted'], $trim['bytes'], $used, $max),
                );
            }
        }

        return ['checked' => $checked, 'alerted' => $alerted, 'deleted' => $deleted, 'bytes' => $bytes];
    }

    /**
     * @return array{checked:int,high:int}
     */
    public function storageCheck(?int $now = null): array
    {
        $result = $this->enforceQuota($now);
        return ['checked' => $result['checked'], 'high' => $result['alerted']];
    }

    /**
     * @param array<string,mixed> $task
     */
    private function storageAlert(array $task, int $now, string $kind, int $used, int $max): int
    {
        $channel = (string)($task['channel'] ?? '');
        $key = $channel . '|' . $kind;
        $last = $this->lastStorageAlert[$key] ?? 0;
        if ($now - $last < 300) {
            return 0;
        }
        $this->lastStorageAlert[$key] = $now;
        $this->store->addEvent(
            (string)($task['id'] ?? ''),
            $channel,
            $kind,
            null,
            null,
            $kind,
            sprintf('used=%d max=%d ratio=%.1f%%', $used, $max, $max > 0 ? $used / $max * 100 : 0),
        );
        return 1;
    }

    /**
     * 删除目录中最旧的、非活动的文件，直到目录大小不超过 targetBytes。
     *
     * @return array{deleted:int,bytes:int}
     */
    private function trimDirectory(string $dir, int $targetBytes): array
    {
        $dir = rtrim($dir, '/\\');
        $files = [];
        $iterator = @new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }
            $path = $file->getPathname();
            $real = realpath($path);
            $files[] = $real !== false ? $real : $path;
        }
        $active = $this->activeFiles($dir, $files);
        $total = 0;
        $candidates = [];
        $newest = '';
        $newestMtime = -1;
        foreach ($files as $file) {
            $size = @filesize($file) ?: 0;
            $total += $size;
            $mtime = @filemtime($file) ?: 0;
            if ($mtime > $newestMtime) {
                $newestMtime = $mtime;
                $newest = $file;
            }
        }
        $cutoff = time() - 5;
        foreach ($files as $file) {
            if (isset($active[$file]) || $file === $newest) {
                continue;
            }
            $mtime = @filemtime($file) ?: 0;
            if ($mtime > $cutoff) {
                continue;
            }
            $candidates[$file] = $mtime;
        }
        asort($candidates);
        $deleted = 0;
        $bytes = 0;
        foreach (array_keys($candidates) as $file) {
            if ($total <= $targetBytes) {
                break;
            }
            $size = @filesize($file) ?: 0;
            if (@unlink($file)) {
                $total -= $size;
                $deleted++;
                $bytes += $size;
            }
        }
        return ['deleted' => $deleted, 'bytes' => $bytes];
    }

    /**
     * 当前 playlist/manifest 引用的文件、以及清单文件本身，都视为活动文件。
     * 除切片行外也解析 `URI="..."` 属性（fMP4 的 EXT-X-MAP、HLS 子清单、DASH 的 SegmentURL 等）。
     *
     * @param list<string> $files
     * @return array<string,true>
     */
    private function activeFiles(string $dir, array $files): array
    {
        $active = [];
        foreach ($files as $file) {
            $base = basename($file);
            if (preg_match('/\.(m3u8|mpd)$/i', $base) !== 1) {
                continue;
            }
            $active[$file] = true;
            foreach ($this->manifestReferences($file) as $ref) {
                $active[$ref] = true;
            }
        }
        return $active;
    }

    private function directorySize(string $dir): int
    {
        $size = 0;
        foreach (glob(rtrim($dir, '/\\') . '/*') ?: [] as $file) {
            if (is_file($file)) {
                $size += @filesize($file) ?: 0;
            }
        }
        return $size;
    }

    private function recursiveSize(string $dir): int
    {
        $size = 0;
        $iterator = @new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                $size += @filesize($file->getPathname()) ?: 0;
            }
        }
        return $size;
    }

    /**
     * W66：过期切片兜底清理（正常由 HLS 复用器的 delete_segments 负责；崩溃/被强杀/断电/升级中断后可能残留）。
     *
     * 判定（保守，宁可少删）：
     * - 只处理 output_kind=hls|dash 的输出目录；
     * - 分片候选只含 *.ts / *.m4s / *.mp4（跳过 init.mp4、preview/ 子目录、符号链接与其它文件）；
     * - 任何保留中的 *.m3u8 / *.mpd 清单里引用的文件不删（相对清单所在目录解析，含 EXT-X-MAP 等 URI 属性）；
     * - 未被引用且 mtime 早于 now - window 才删：
     *   window = max(60, (list_size + delete_threshold) × segment_duration) 秒
     *   （默认 6 + 3 个 × 2s → 60s 下限；segment 10s 时 90s）；
     * - 频道不在运行（停止/失败/退避）且清单本身 mtime 早于窗口时，清单也一并删除（真正过期）；
     * - 清单不存在（频道停止/空闲、输出未清）时同样按年龄清理，只保留最近窗口内的分片；
     * - 每个频道只在实际删除时写一条 storage.sweep 事件（deleted / bytes / window）。
     *
     * @return array{checked:int,deleted:int,bytes:int,channels:list<string>}
     */
    public function sweepSegments(?int $now = null, ?string $channel = null, bool $memoryOnly = false): array
    {
        $now ??= time();
        $checked = 0;
        $deleted = 0;
        $bytes = 0;
        $channels = [];

        foreach ($this->store->listTasks() as $task) {
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            if (!in_array($kind, ['hls', 'dash'], true)) {
                continue;
            }
            if ($channel !== null && $channel !== '' && (string)($task['channel'] ?? '') !== $channel) {
                continue;
            }
            // T4-82：内存输出（task storage_type=tmpfs）兜底窗口下限 15s；纯磁盘仍 60s。
            $isMemory = strtolower((string)($task['storage_type'] ?? '')) === 'tmpfs';
            if ($memoryOnly && !$isMemory) {
                continue;
            }
            $dir = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }
            $checked++;
            $segment = (int)($task['segment_duration'] ?? 0);
            $segment = $segment > 0 ? $segment : 10;
            $list = (int)($task['list_size'] ?? 0);
            $list = $list > 0 ? $list : 6;
            $threshold = max(0, (int)($task['delete_threshold'] ?? 0));
            $minWindow = $isMemory ? self::MEMORY_SEGMENT_SWEEP_MIN_WINDOW : self::SEGMENT_SWEEP_MIN_WINDOW;
            $window = max($minWindow, ($list + $threshold) * $segment);
            $cutoff = $now - $window;
            $producing = in_array(strtoupper((string)($task['state'] ?? '')), ['RUNNING', 'STARTING', 'DEGRADED'], true);

            $removed = 0;
            $removedBytes = 0;
            $referenced = [];
            foreach ($this->mediaFiles($dir, ['m3u8', 'mpd']) as $manifest) {
                $mtime = @filemtime($manifest);
                if (!$producing && $mtime !== false && $mtime < $cutoff) {
                    // 频道没在跑且清单本身已过期：清掉清单（随后其引用的旧分片会按年龄清掉）。
                    $size = @filesize($manifest) ?: 0;
                    if (@unlink($manifest)) {
                        $removed++;
                        $removedBytes += $size;
                    }
                    continue;
                }
                foreach ($this->manifestReferences($manifest) as $ref) {
                    $referenced[$ref] = true;
                }
            }
            // 清理可能因上面删除 playlist 而悬空的兼容别名链接（master.m3u8 -> playlist.m3u8）。
            $alias = $dir . DIRECTORY_SEPARATOR . 'master.m3u8';
            if (is_link($alias) && !file_exists($alias) && @unlink($alias)) {
                $removed++;
            }

            // T4-83：temp_file 遗留的临时文件（*.tmp）也按同一窗口兜底清理；init.mp4 永不删。
            foreach ($this->mediaFiles($dir, ['ts', 'm4s', 'mp4', 'tmp']) as $file) {
                if (strtolower(basename($file)) === 'init.mp4') {
                    continue;
                }
                $real = realpath($file);
                $key = $real !== false ? $real : $file;
                if (isset($referenced[$key])) {
                    continue;
                }
                $mtime = @filemtime($file);
                if ($mtime === false || $mtime > $cutoff) {
                    continue;
                }
                $size = @filesize($file) ?: 0;
                if (@unlink($file)) {
                    $removed++;
                    $removedBytes += $size;
                }
            }
            if ($removed === 0) {
                continue;
            }
            $deleted += $removed;
            $bytes += $removedBytes;
            $channel = (string)($task['channel'] ?? '');
            if ($channel !== '' && !in_array($channel, $channels, true)) {
                $channels[] = $channel;
            }
            $this->store->addEvent(
                (string)($task['id'] ?? ''),
                $channel,
                'storage.sweep',
                null,
                null,
                'segment_sweep',
                sprintf('deleted=%d bytes=%d window=%ds', $removed, $removedBytes, $window)
            );
        }

        return ['checked' => $checked, 'deleted' => $deleted, 'bytes' => $bytes, 'channels' => $channels];
    }

    /**
     * 递归遍历目录下指定扩展名的文件；跳过 preview/ 子目录与符号链接。
     *
     * @param list<string> $extensions 小写、不带点
     * @return list<string>
     */
    private function mediaFiles(string $dir, array $extensions): array
    {
        $files = [];
        $stack = [$dir];
        while ($stack !== []) {
            $current = array_pop($stack);
            $items = @scandir($current);
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $current . DIRECTORY_SEPARATOR . $item;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    if (strtolower($item) === 'preview') {
                        continue;
                    }
                    $stack[] = $path;
                    continue;
                }
                if (!is_file($path)) {
                    continue;
                }
                $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                if (in_array($ext, $extensions, true)) {
                    $files[] = $path;
                }
            }
        }
        sort($files);
        return $files;
    }

    /**
     * 解析单个清单（*.m3u8 / *.mpd）引用的文件（realpath 列表）。
     *
     * @return list<string>
     */
    private function manifestReferences(string $manifest): array
    {
        $raw = @file_get_contents($manifest);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $baseDir = dirname($manifest);
        $uris = [];
        if (str_ends_with(strtolower($manifest), '.mpd')) {
            if (preg_match_all('/="([^"]+)"/', $raw, $m) > 0) {
                $uris = $m[1];
            }
        } else {
            foreach (preg_split('/\R/', $raw) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if ($line[0] === '#') {
                    if (preg_match_all('/URI="([^"]+)"/', $line, $m) > 0) {
                        foreach ($m[1] as $uri) {
                            $uris[] = $uri;
                        }
                    }
                    continue;
                }
                $uris[] = $line;
            }
        }
        $refs = [];
        foreach ($uris as $uri) {
            $uri = trim((string)$uri);
            $uri = preg_replace('/[?#].*$/', '', $uri) ?? '';
            if ($uri === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $uri) === 1) {
                continue;
            }
            if (str_starts_with($uri, './')) {
                $uri = substr($uri, 2);
            }
            $path = str_starts_with($uri, '/') ? $uri : $baseDir . '/' . $uri;
            $real = realpath($path);
            if ($real !== false) {
                $refs[] = $real;
            }
        }
        return $refs;
    }

    /**
     * W70/T4-46：内存盘（tmpfs）挂载点热检查（5s 任务 storage.hot 调用，与 enforceQuota 并行）。
     *
     * 阈值与动作：
     * - ≥80%：storage.warn 预警（每频道每级别 300s 冷却）；
     * - ≥90%：跨频道安全清理（不删 playlist/清单引用、活动文件、最新切片、5s 内写入的文件、sprite 最新产物、
     *   init.mp4；已暂停/停止频道的过期清单与旧文件可清），清理到总量 88% 以下；写 storage.cleaned；
     * - 清理后仍 ≥95%：进入保护——按优先级（输入 priority，升序=低优先级先）暂停频道（channels.storage_paused=1），
     *   写 storage.pause 事件；守护进程随后停止其进程，reconcile 不再拉起；
     *   挂载使用率回落到 <90% 后自动恢复（storage.resume），下一次 reconcile 自动拉起。
     *
     * 返回的 paused 为“本轮新暂停”的频道列表（调用方负责停进程）；resumed 为“本轮恢复”的频道列表。
     *
     * @return array{checked:int,warned:int,cleaned:int,bytes:int,paused:list<string>,resumed:list<string>,mounts:list<array<string,mixed>>}
     */
    public function guardTmpfs(?int $now = null): array
    {
        $now ??= time();
        $result = [
            'checked' => 0, 'warned' => 0, 'cleaned' => 0, 'bytes' => 0,
            'paused' => [], 'resumed' => [], 'mounts' => [],
        ];
        $tasks = $this->store->listTasks();
        $pausedMap = [];
        foreach ($this->store->listStoragePausedChannels() as $row) {
            $pausedMap[(string)($row['name'] ?? '')] = true;
        }

        // 频道信息（来自任务行）：配额、保留期、优先级
        $channelInfo = [];
        foreach ($tasks as $task) {
            $channel = (string)($task['channel'] ?? '');
            if ($channel === '') {
                continue;
            }
            if (!isset($channelInfo[$channel])) {
                $channelInfo[$channel] = ['maxBytes' => 0, 'maxAge' => 0, 'priority' => null];
            }
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            $role = (string)($task['role'] ?? '');
            $isMain = $role === 'main' || str_starts_with($role, 'unit-');
            if ($isMain && $channelInfo[$channel]['priority'] === null) {
                $channelInfo[$channel]['priority'] = (int)($task['priority'] ?? 0);
            }
            if ($isMain || in_array($kind, ['hls', 'dash', 'preview'], true)) {
                $channelInfo[$channel]['maxBytes'] = max($channelInfo[$channel]['maxBytes'], (int)($task['storage_max_bytes'] ?? 0));
                $channelInfo[$channel]['maxAge'] = max($channelInfo[$channel]['maxAge'], (int)($task['storage_max_age'] ?? 0));
            }
        }

        // 汇总挂载点：storage_type=tmpfs 的任务，或输出目录落在 tmpfs 挂载上的任务
        $mounts = [];
        foreach ($tasks as $task) {
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            if (!in_array($kind, ['hls', 'dash', 'preview'], true)) {
                continue;
            }
            $dir = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }
            $isTmpfsTask = strtolower((string)($task['storage_type'] ?? '')) === 'tmpfs';
            $fsType = $this->probeFsType($dir);
            if (!$isTmpfsTask && $fsType !== 'tmpfs') {
                continue;
            }
            $usage = $this->probeUsage($dir);
            if ($usage === null || (int)($usage['total'] ?? 0) <= 0) {
                continue;
            }
            $mountKey = (string)($usage['mount'] ?? '');
            if ($mountKey === '') {
                $mountKey = \Streaming\Infrastructure\StorageGuard::mountPoint($dir);
            }
            $channel = (string)($task['channel'] ?? '');
            if (!isset($mounts[$mountKey])) {
                $mounts[$mountKey] = [
                    'mount' => $mountKey, 'fstype' => $fsType, 'probeDir' => $dir,
                    'total' => 0, 'used' => 0, 'free' => 0, 'ratio' => 0.0,
                    'channels' => [], 'tasks' => [],
                ];
            }
            $mounts[$mountKey]['fstype'] = $mounts[$mountKey]['fstype'] ?? $fsType;
            $mounts[$mountKey]['total'] = (int)$usage['total'];
            $mounts[$mountKey]['used'] = (int)($usage['used'] ?? 0);
            $mounts[$mountKey]['free'] = (int)($usage['free'] ?? 0);
            $mounts[$mountKey]['ratio'] = (float)($usage['ratio'] ?? 0);
            if ($channel !== '' && !in_array($channel, $mounts[$mountKey]['channels'], true)) {
                $mounts[$mountKey]['channels'][] = $channel;
            }
            $mounts[$mountKey]['tasks'][] = $task;
        }

        foreach ($mounts as $mountKey => $mount) {
            $result['checked']++;
            $usage = ['total' => $mount['total'], 'used' => $mount['used'], 'free' => $mount['free'], 'ratio' => $mount['ratio']];
            $ratio = (float)$mount['ratio'];
            $channels = $mount['channels'];

            if ($ratio >= self::TMPFS_HIGH_RATIO) {
                $targetBytes = (int)floor($mount['total'] * self::TMPFS_CLEAN_TARGET);
                $wantFree = max(0, (int)$usage['used'] - $targetBytes);
                if ($wantFree > 0) {
                    $trim = $this->trimMount($mount, $wantFree, $now, $channelInfo);
                    $result['cleaned'] += $trim['files'];
                    $result['bytes'] += $trim['bytes'];
                    $after = $this->probeUsage((string)$mount['probeDir']);
                    if ($after !== null && (int)($after['total'] ?? 0) > 0) {
                        $usage = [
                            'total' => (int)$after['total'],
                            'used' => (int)($after['used'] ?? 0),
                            'free' => (int)($after['free'] ?? 0),
                            'ratio' => (float)($after['ratio'] ?? 0),
                        ];
                        $ratio = (float)$usage['ratio'];
                    }
                }
            }

            // 预警/偏高/紧急事件（每频道每级别 300s 冷却）
            if ($ratio >= self::TMPFS_WARN_RATIO) {
                $kind = $ratio >= self::TMPFS_EMERGENCY_RATIO
                    ? 'storage.emergency'
                    : ($ratio >= self::TMPFS_HIGH_RATIO ? 'storage.high' : 'storage.warn');
                $result['warned'] += $this->mountAlert($mountKey, $mount, $usage, $kind, $now);
            }

            // 95% 保护：清理后仍 ≥95% → 暂停低优先级频道（按 priority 升序，估算每个频道约占用其 maxBytes）
            if ($ratio >= self::TMPFS_EMERGENCY_RATIO) {
                $needFree = max(0, (int)$usage['used'] - (int)floor($mount['total'] * self::TMPFS_HIGH_RATIO));
                $candidates = $channels;
                usort($candidates, static function (string $a, string $b) use ($channelInfo): int {
                    $pa = $channelInfo[$a]['priority'] ?? 10;
                    $pb = $channelInfo[$b]['priority'] ?? 10;
                    return ($pa <=> $pb) ?: strcmp($a, $b);
                });
                foreach ($candidates as $channel) {
                    if ($needFree <= 0) {
                        break;
                    }
                    if (isset($pausedMap[$channel])) {
                        continue;
                    }
                    $this->store->setStoragePaused($channel, true, $now);
                    $pausedMap[$channel] = true;
                    $result['paused'][] = $channel;
                    $maxBytes = max(1, (int)($channelInfo[$channel]['maxBytes'] ?? 0));
                    $needFree -= min($maxBytes, max(1, (int)$usage['used']));
                    $this->store->addEvent(
                        $this->firstTaskId($mount, $channel),
                        $channel,
                        'storage.pause',
                        null,
                        'PAUSED',
                        'emergency',
                        sprintf(
                            'mount=%s ratio=%.1f%% used=%d total=%d priority=%d',
                            $mountKey,
                            $ratio * 100,
                            (int)$usage['used'],
                            (int)$mount['total'],
                            (int)($channelInfo[$channel]['priority'] ?? 0)
                        )
                    );
                }
            }

            $result['mounts'][] = [
                'mount' => $mountKey,
                'fstype' => (string)($mount['fstype'] ?? ''),
                'total' => (int)$mount['total'],
                'used' => (int)$usage['used'],
                'free' => (int)$usage['free'],
                'ratio' => $ratio,
                'level' => \Streaming\Infrastructure\StorageGuard::level($ratio),
                'channels' => $channels,
                'paused' => array_values(array_intersect($channels, array_keys($pausedMap))),
            ];
        }

        // 恢复：已暂停频道所在挂载使用率回落到 <90% → 清除暂停，下一次 reconcile 自动拉起
        foreach (array_keys($pausedMap) as $channel) {
            if (in_array($channel, $result['paused'], true)) {
                continue;
            }
            $ratio = null;
            foreach ($tasks as $task) {
                if ((string)($task['channel'] ?? '') !== $channel) {
                    continue;
                }
                $kind = strtolower((string)($task['output_kind'] ?? ''));
                if (!in_array($kind, ['hls', 'dash', 'preview'], true)) {
                    continue;
                }
                $dir = rtrim((string)($task['output_target'] ?? ''), '/\\');
                if ($dir === '' || !is_dir($dir)) {
                    continue;
                }
                $u = $this->probeUsage($dir);
                if ($u !== null && (int)($u['total'] ?? 0) > 0) {
                    $ratio = (float)($u['ratio'] ?? 0);
                    break;
                }
            }
            if ($ratio === null || $ratio < self::TMPFS_HIGH_RATIO) {
                $this->store->setStoragePaused($channel, false);
                $this->store->addEvent(
                    null,
                    $channel,
                    'storage.resume',
                    'PAUSED',
                    'STOPPED',
                    'recovered',
                    sprintf('ratio=%.1f%%', ($ratio ?? 0) * 100)
                );
                $result['resumed'][] = $channel;
            }
        }

        return $result;
    }

    /**
     * 挂载级告警事件（每频道每级别冷却 300s）。
     *
     * @param array<string,mixed> $mount
     * @param array<string,mixed> $usage
     */
    private function mountAlert(string $mountKey, array $mount, array $usage, string $kind, int $now): int
    {
        $written = 0;
        foreach ((array)($mount['channels'] ?? []) as $channel) {
            $key = $mountKey . '|' . (string)$channel . '|' . $kind;
            $last = $this->lastStorageAlert[$key] ?? 0;
            if ($now - $last < self::TMPFS_ALERT_COOLDOWN) {
                continue;
            }
            $this->lastStorageAlert[$key] = $now;
            $this->store->addEvent(
                $this->firstTaskId($mount, (string)$channel),
                (string)$channel,
                $kind,
                null,
                null,
                'tmpfs',
                sprintf(
                    'mount=%s used=%d total=%d ratio=%.1f%% free=%d',
                    $mountKey,
                    (int)($usage['used'] ?? 0),
                    (int)($mount['total'] ?? 0),
                    (float)($usage['ratio'] ?? 0) * 100,
                    (int)($usage['free'] ?? 0)
                )
            );
            $written++;
        }
        return $written;
    }

    /**
     * @param array<string,mixed> $mount
     */
    private function firstTaskId(array $mount, string $channel): ?string
    {
        foreach ((array)($mount['tasks'] ?? []) as $task) {
            if ((string)($task['channel'] ?? '') === $channel) {
                return (string)($task['id'] ?? '');
            }
        }
        return null;
    }

    /**
     * 跨频道清理一个 tmpfs 挂载上的安全可删文件，直到释放 wantFree 字节。
     *
     * @param array<string,mixed> $mount
     * @param array<string,array{maxBytes:int,maxAge:int,priority:?int}> $channelInfo
     * @return array{files:int,bytes:int}
     */
    private function trimMount(array $mount, int $wantFree, int $now, array $channelInfo): array
    {
        $freed = 0;
        $deleted = 0;
        $bytes = 0;
        $deletedByChannel = [];
        $dirs = [];
        foreach ((array)($mount['tasks'] ?? []) as $task) {
            $dir = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }
            $dirs[$dir][] = $task;
        }
        foreach ($dirs as $dir => $dirTasks) {
            if ($freed >= $wantFree) {
                break;
            }
            $channel = (string)($dirTasks[0]['channel'] ?? '');
            $maxAge = (int)($channelInfo[$channel]['maxAge'] ?? 0);
            $producing = false;
            foreach ($dirTasks as $task) {
                if (in_array(strtoupper((string)($task['state'] ?? '')), ['RUNNING', 'STARTING', 'DEGRADED', 'PENDING'], true)) {
                    $producing = true;
                    break;
                }
            }
            foreach ($this->hotCandidates($dir, $now, $producing, $maxAge) as $candidate) {
                if ($freed >= $wantFree) {
                    break;
                }
                $path = (string)$candidate['path'];
                if (!is_file($path)) {
                    continue;
                }
                $size = @filesize($path) ?: 0;
                if (@unlink($path)) {
                    $freed += $size;
                    $deleted++;
                    $bytes += $size;
                    $deletedByChannel[$channel][0] = ($deletedByChannel[$channel][0] ?? 0) + 1;
                    $deletedByChannel[$channel][1] = ($deletedByChannel[$channel][1] ?? 0) + $size;
                }
            }
        }
        foreach ($deletedByChannel as $channel => $stats) {
            $this->store->addEvent(
                $this->firstTaskId($mount, (string)$channel),
                (string)$channel,
                'storage.cleaned',
                null,
                null,
                'storage.cleaned',
                sprintf('deleted=%d bytes=%d mount=%s', (int)$stats[0], (int)$stats[1], (string)($mount['mount'] ?? ''))
            );
        }
        return ['files' => $deleted, 'bytes' => $bytes];
    }

    /**
     * 热清理候选文件（按最旧优先；超过 maxAge 的排在最前）：
     * - 运行中的频道：保护清单文件与其引用（含 URI 属性）、每个目录最新文件、5s 内写入、init.mp4、sprite*；
     * - 已停止/暂停的频道：只保留 5s 内写入的文件，其余（含过期清单）可删。
     *
     * @return list<array{path:string,mtime:int,expired:bool}>
     */
    private function hotCandidates(string $dir, int $now, bool $producing, int $maxAge): array
    {
        $files = [];
        $iterator = @new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }
            $base = $file->getFilename();
            if (preg_match('/^sprite/i', $base) === 1 || strtolower($base) === 'init.mp4') {
                continue; // W67 雪碧图最新产物 / fMP4 init 段永不删
            }
            $path = $file->getPathname();
            $real = realpath($path);
            $files[] = $real !== false ? $real : $path;
        }
        $grace = $now - self::HOT_GRACE_SECONDS;
        $active = $producing ? $this->activeFiles($dir, $files) : [];
        $newestPath = [];
        foreach ($files as $file) {
            $parent = dirname($file);
            // 最新文件保护只针对分片目录：清单本身由 activeFiles 保护，preview 目录按保留期/最旧优先清理。
            if (strtolower(basename($parent)) === 'preview') {
                continue;
            }
            if (preg_match('/\.(m3u8|mpd)$/i', basename($file)) === 1) {
                continue;
            }
            $mtime = @filemtime($file) ?: 0;
            if (!isset($newestPath[$parent]) || $mtime > $newestPath[$parent]['mtime']) {
                $newestPath[$parent] = ['path' => $file, 'mtime' => $mtime];
            }
        }
        $expireCutoff = $maxAge > 0 ? $now - $maxAge : null;
        $candidates = [];
        foreach ($files as $file) {
            if (isset($active[$file])) {
                continue;
            }
            $mtime = @filemtime($file) ?: 0;
            if ($mtime > $grace) {
                continue;
            }
            if ($producing && ($newestPath[dirname($file)]['path'] ?? '') === $file) {
                continue;
            }
            $candidates[] = [
                'path' => $file,
                'mtime' => $mtime,
                'expired' => $expireCutoff !== null && $mtime < $expireCutoff,
            ];
        }
        usort($candidates, static function (array $a, array $b): int {
            if ($a['expired'] !== $b['expired']) {
                return $a['expired'] ? -1 : 1;
            }
            return ($a['mtime'] <=> $b['mtime']) ?: strcmp($a['path'], $b['path']);
        });
        return $candidates;
    }
}
