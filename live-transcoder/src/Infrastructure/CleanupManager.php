<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class CleanupManager
{
    /** W66：过期切片兜底清理的最小保留窗口（秒）。 */
    public const SEGMENT_SWEEP_MIN_WINDOW = 60;

    /** @var array<string,int> channel => 上次告警时间 */
    private array $lastStorageAlert = [];

    public function __construct(private readonly StateStore $store) {}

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
     * - 实际删除才写 storage.preview_sweep 事件（频道 + deleted/bytes/retention）。
     *
     * @return array{checked:int,deleted:int,bytes:int,channels:list<string>}
     */
    public function sweepPreviews(?int $now = null): array
    {
        $now ??= time();
        $checked = 0;
        $deleted = 0;
        $bytes = 0;
        $channels = [];

        // 汇总预览目录：dir => ['retention' => 秒, 'channel' => 频道, 'task' => 任务 id]
        $dirs = [];
        foreach ($this->store->listTasks() as $task) {
            $kind = strtolower((string)($task['output_kind'] ?? ''));
            $target = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($target === '') {
                continue;
            }
            if ($kind === 'preview') {
                $dir = $target;
            } elseif (in_array($kind, ['hls', 'dash'], true)) {
                $dir = $target . DIRECTORY_SEPARATOR . 'preview';
            } else {
                continue;
            }
            if (!is_dir($dir)) {
                continue;
            }
            $retention = max(0, (int)($task['preview_retention'] ?? 0));
            if (!isset($dirs[$dir])) {
                $dirs[$dir] = [
                    'retention' => $retention,
                    'channel' => (string)($task['channel'] ?? ''),
                    'task' => (string)($task['id'] ?? ''),
                ];
            } elseif ($retention > $dirs[$dir]['retention']) {
                $dirs[$dir]['retention'] = $retention;
            }
        }

        foreach ($dirs as $dir => $meta) {
            $checked++;
            $retention = (int)$meta['retention'];
            if ($retention <= 0) {
                continue; // preview.retention=off/0：不清理该频道
            }
            $cutoff = $now - $retention;
            $images = [];
            $sprites = [];
            foreach (glob(rtrim($dir, '/\\') . '/*') ?: [] as $file) {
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

            $removed = 0;
            $removedBytes = 0;
            // 雪碧图：每个扩展名保留最新一份（不删），仅清理同扩展名的较旧份（且超过 retention）。
            $newestSprite = [];
            foreach ($sprites as $file) {
                $ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
                $mtime = @filemtime($file) ?: 0;
                if (!isset($newestSprite[$ext]) || $mtime > $newestSprite[$ext]['mtime']) {
                    $newestSprite[$ext] = ['file' => $file, 'mtime' => $mtime];
                }
            }
            foreach ($sprites as $file) {
                $ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
                if (($newestSprite[$ext]['file'] ?? '') === $file) {
                    continue;
                }
                $mtime = @filemtime($file) ?: 0;
                if ($mtime > $cutoff) {
                    continue;
                }
                $size = @filesize($file) ?: 0;
                if (@unlink($file)) {
                    $removed++;
                    $removedBytes += $size;
                }
            }
            foreach ($images as $file) {
                $mtime = @filemtime($file) ?: 0;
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
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            foreach (preg_split('/\R/', $raw) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $line) === 1) {
                    continue;
                }
                $path = str_starts_with($line, '/') ? $line : $dir . '/' . $line;
                $real = realpath($path);
                if ($real !== false) {
                    $active[$real] = true;
                }
                $active[$dir . '/' . basename($line)] = true;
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
    public function sweepSegments(?int $now = null): array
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
            $dir = rtrim((string)($task['output_target'] ?? ''), '/\\');
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }
            $checked++;
            $segment = (int)($task['segment_duration'] ?? 0);
            $segment = $segment > 0 ? $segment : 2;
            $list = (int)($task['list_size'] ?? 0);
            $list = $list > 0 ? $list : 6;
            $threshold = max(0, (int)($task['delete_threshold'] ?? 0));
            $window = max(self::SEGMENT_SWEEP_MIN_WINDOW, ($list + $threshold) * $segment);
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

            foreach ($this->mediaFiles($dir, ['ts', 'm4s', 'mp4']) as $file) {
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
}
