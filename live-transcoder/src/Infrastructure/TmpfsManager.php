<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

/**
 * T4-80~T4-82：系统 tmpfs 探测、服务子目录初始化与内存输出生命周期。
 *
 * - 探测：读 /proc/mounts 找 fstype=tmpfs，再用 statfs 魔数 0x01021994（stat -f -c %t 输出 1021994）复核；
 *   过滤只读/不可写、根挂载 `/` 与系统保留挂载；/dev/shm 优先，其次按可用空间降序；Docker 小容量 /dev/shm 跳过并提示 --shm-size。
 * - 服务目录：<mount>/<serviceRoot>（默认 streaming2026/live-transcoder）；频道目录 <mount>/<serviceRoot>/<channelId>/（0750、幂等、
 *   realpath 必须在挂载点/serviceRoot 内、拒绝符号链接穿越）。
 * - 生命周期：保存时创建并写 storage.tmpfs.prepared；启动复检/自动重建；频道删除删目录；停止/禁用清空目录内容；sweep 清理未引用目录。
 */
final class TmpfsManager
{
    /** 自动推荐内存盘的最小可用空间（Docker 默认 64MiB /dev/shm 会被跳过并提示 --shm-size）。 */
    public const RECOMMEND_MIN_FREE = 134217728; // 128 MiB
    public const DEFAULT_SERVICE_ROOT = 'streaming2026/live-transcoder';
    public const MEMORY_SWEEP_DEFAULT = 15;
    public const MEMORY_SWEEP_MIN = 5;
    public const MEMORY_SWEEP_MAX = 60;
    public const MEMORY_HOT_DEFAULT = 1;
    public const MEMORY_HOT_MIN = 1;
    public const MEMORY_HOT_MAX = 5;

    /** 系统保留挂载（不列为候选；/dev/shm 作为独立挂载点允许）。 */
    private const RESERVED_MOUNTS = ['/', '/proc', '/sys', '/dev', '/dev/pts', '/dev/mqueue', '/sys/fs/cgroup', '/run', '/run/lock', '/run/user'];

    /**
     * 全局配置：serviceRoot / preferMount / 清理间隔。
     *
     * @param array<string,mixed> $config
     * @return array{serviceRoot:string,preferMount:string,memorySweepSeconds:int,memoryHotInterval:int}
     */
    public static function settings(array $config): array
    {
        $storage = is_array($config['storage'] ?? null) ? $config['storage'] : [];
        $tmpfs = is_array($storage['tmpfs'] ?? null) ? $storage['tmpfs'] : [];
        $serviceRoot = trim((string)($tmpfs['serviceRoot'] ?? self::DEFAULT_SERVICE_ROOT), '/');
        if ($serviceRoot === '' || preg_match('#(^|/)\.\.?(/|$)#', $serviceRoot) === 1 || preg_match('/^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/', $serviceRoot) !== 1) {
            $serviceRoot = self::DEFAULT_SERVICE_ROOT;
        }
        $preferMount = trim((string)($tmpfs['preferMount'] ?? ''));
        $sweep = (int)($storage['memorySweepSeconds'] ?? self::MEMORY_SWEEP_DEFAULT);
        if ($sweep < self::MEMORY_SWEEP_MIN || $sweep > self::MEMORY_SWEEP_MAX) {
            $sweep = self::MEMORY_SWEEP_DEFAULT;
        }
        $hot = (int)($storage['memoryHotInterval'] ?? self::MEMORY_HOT_DEFAULT);
        if ($hot < self::MEMORY_HOT_MIN || $hot > self::MEMORY_HOT_MAX) {
            $hot = self::MEMORY_HOT_DEFAULT;
        }
        return ['serviceRoot' => $serviceRoot, 'preferMount' => $preferMount, 'memorySweepSeconds' => $sweep, 'memoryHotInterval' => $hot];
    }

    /**
     * 探测系统中的可写 tmpfs。
     *
     * @param array<string,mixed> $config
     * @return array{mounts:list<array<string,mixed>>,default:?string,serviceRoot:string,hint:string,recommended:bool}
     */
    public static function detect(array $config): array
    {
        $settings = self::settings($config);
        $serviceRoot = $settings['serviceRoot'];
        $mounts = [];
        $tmpfsCfg = is_array($config['storage']['tmpfs'] ?? null) ? $config['storage']['tmpfs'] : [];
        $procMounts = (string)($tmpfsCfg['procMounts'] ?? '/proc/mounts');
        $raw = @file_get_contents($procMounts);
        if (!is_string($raw) || $raw === '') {
            return ['mounts' => [], 'default' => null, 'serviceRoot' => $serviceRoot, 'hint' => '当前系统无法读取挂载信息（非 Linux 或受限环境），默认使用磁盘输出', 'recommended' => false];
        }
        $seen = [];
        $hint = '';
        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (!is_array($parts) || count($parts) < 3) {
                continue;
            }
            if ((string)$parts[2] !== 'tmpfs') {
                continue;
            }
            $mount = self::unescapeMount((string)$parts[1]);
            $mount = rtrim($mount, '/');
            if ($mount === '') {
                continue;
            }
            if (in_array($mount, self::RESERVED_MOUNTS, true) || isset($seen[$mount])) {
                continue;
            }
            $seen[$mount] = true;
            if (!is_dir($mount) || !self::isTmpfsMagic($mount)) {
                continue;
            }
            $writable = is_writable($mount);
            if (!$writable) {
                $mounts[] = [
                    'mount' => $mount, 'total' => 0, 'free' => 0, 'writable' => false, 'recommended' => false,
                    'serviceRoot' => $mount . '/' . $serviceRoot, 'serviceRootExists' => false,
                    'channelDirs' => 0, 'used' => 0, 'reason' => '只读或不可写',
                ];
                continue;
            }
            $total = (int)@disk_total_space($mount);
            $free = (int)@disk_free_space($mount);
            $sizeOk = $free >= self::RECOMMEND_MIN_FREE;
            $rootPath = $mount . '/' . $serviceRoot;
            $exists = is_dir($rootPath) && !is_link($rootPath);
            $channelDirs = 0;
            $used = 0;
            if ($exists) {
                foreach (glob($rootPath . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                    if (is_link($dir)) {
                        continue;
                    }
                    $channelDirs++;
                    $used += self::dirSize($dir);
                }
            }
            $entry = [
                'mount' => $mount, 'total' => $total, 'free' => $free, 'writable' => true,
                'recommended' => $sizeOk, 'serviceRoot' => $rootPath, 'serviceRootExists' => $exists,
                'channelDirs' => $channelDirs, 'used' => $used, 'reason' => $sizeOk ? '' : '容量过小（< 128 MiB）',
            ];
            $mounts[] = $entry;
            if ($mount === '/dev/shm' && !$sizeOk) {
                $hint = '检测到 /dev/shm 共享内存较小，容器部署可通过 --shm-size 预留足够容量；否则将使用其它内存盘或磁盘';
            }
        }
        usort($mounts, static function (array $a, array $b): int {
            $ra = (int)$a['recommended'];
            $rb = (int)$b['recommended'];
            if ($ra !== $rb) {
                return $rb <=> $ra;
            }
            $sa = (int)(($a['mount'] ?? '') === '/dev/shm');
            $sb = (int)(($b['mount'] ?? '') === '/dev/shm');
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            return ((int)$b['free']) <=> ((int)$a['free']);
        });
        $default = null;
        $prefer = $settings['preferMount'];
        if ($prefer !== '') {
            foreach ($mounts as $entry) {
                if ($entry['mount'] === $prefer && $entry['writable']) {
                    $default = $entry['mount'];
                    break;
                }
            }
        }
        if ($default === null) {
            foreach ($mounts as $entry) {
                if ($entry['writable'] && $entry['recommended']) {
                    $default = $entry['mount'];
                    break;
                }
            }
        }
        return [
            'mounts' => $mounts, 'default' => $default, 'serviceRoot' => $serviceRoot,
            'hint' => $hint, 'recommended' => $default !== null,
            'memorySweepSeconds' => $settings['memorySweepSeconds'],
            'memoryHotInterval' => $settings['memoryHotInterval'],
        ];
    }

    /**
     * 选择挂载点：显式 mount → 优先；否则自动（preferMount → /dev/shm → 其它可用且容量满足的 tmpfs）。
     * 显式指定不存在/非 tmpfs/不可写 → error code storage.tmpfs.invalid；自动无可用 → storage.tmpfs.unavailable。
     *
     * @param array<string,mixed> $config
     * @return array{ok:bool,mount:?string,free:int,total:int,code:string,error:string}
     */
    public static function selectMount(array $config, string $explicitMount = ''): array
    {
        $detect = self::detect($config);
        $mounts = $detect['mounts'];
        if ($explicitMount !== '') {
            $explicit = rtrim($explicitMount, '/');
            foreach ($mounts as $entry) {
                if ($entry['mount'] === $explicit) {
                    if (!$entry['writable']) {
                        return ['ok' => false, 'mount' => null, 'free' => 0, 'total' => 0, 'code' => 'storage.tmpfs.invalid', 'error' => "指定挂载点不可写: {$explicitMount}"];
                    }
                    return ['ok' => true, 'mount' => $explicit, 'free' => (int)$entry['free'], 'total' => (int)$entry['total'], 'code' => '', 'error' => ''];
                }
            }
            return ['ok' => false, 'mount' => null, 'free' => 0, 'total' => 0, 'code' => 'storage.tmpfs.invalid', 'error' => "指定挂载点不存在或不是可写的内存盘: {$explicitMount}"];
        }
        $default = (string)($detect['default'] ?? '');
        if ($default !== '') {
            foreach ($mounts as $entry) {
                if ($entry['mount'] === $default) {
                    return ['ok' => true, 'mount' => $default, 'free' => (int)$entry['free'], 'total' => (int)$entry['total'], 'code' => '', 'error' => ''];
                }
            }
        }
        $hint = (string)($detect['hint'] ?? '');
        return [
            'ok' => false, 'mount' => null, 'free' => 0, 'total' => 0,
            'code' => 'storage.tmpfs.unavailable',
            'error' => '当前未检测到可用的内存盘（tmpfs）' . ($hint !== '' ? '；' . $hint : '；容器部署可预留共享内存 --shm-size')
                . '；请改用磁盘输出',
        ];
    }

    /** statfs 魔数复核（0x01021994）；stat 不可用时退回 /proc/mounts 判定。 */
    public static function isTmpfsMagic(string $mount): bool
    {
        $out = @shell_exec('stat -f -c %t ' . escapeshellarg($mount) . ' 2>/dev/null');
        if (!is_string($out)) {
            return true;
        }
        $out = strtolower(trim($out));
        if ($out === '') {
            return true;
        }
        return ltrim($out, '0x') === '1021994';
    }

    public static function isTmpfsPath(string $path): ?bool
    {
        return StorageGuard::isTmpfs($path);
    }

    /** 路径是否在给定目录内（字符串前缀 + 禁止 ..）。 */
    public static function pathWithin(string $path, string $base): bool
    {
        $path = rtrim($path, '/');
        $base = rtrim($base, '/');
        if ($base === '') {
            return false;
        }
        return $path === $base || str_starts_with($path, $base . '/');
    }

    /** 相对路径安全校验（serviceRoot 段）。 */
    public static function validRelative(string $relative): bool
    {
        $relative = trim($relative, '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return false;
        }
        return preg_match('/^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/', $relative) === 1;
    }

    /**
     * 初始化 <mount>/<serviceRoot>（幂等；不跟随符号链接）。
     *
     * @param array<string,mixed> $config
     * @return array{ok:bool,dir:?string,code:string,error:string}
     */
    public static function prepareServiceRoot(array $config, string $mount, ?string $serviceRoot = null): array
    {
        $settings = self::settings($config);
        $serviceRoot = $serviceRoot !== null && $serviceRoot !== '' ? trim($serviceRoot, '/') : $settings['serviceRoot'];
        if (!self::validRelative($serviceRoot)) {
            return ['ok' => false, 'dir' => null, 'code' => 'storage.tmpfs.invalid', 'error' => '服务子目录配置不合法'];
        }
        $mount = rtrim($mount, '/');
        if ($mount === '' || !is_dir($mount) || !is_writable($mount)) {
            return ['ok' => false, 'dir' => null, 'code' => 'storage.tmpfs.unavailable', 'error' => "内存盘不可用: {$mount}"];
        }
        if (StorageGuard::isTmpfs($mount) !== true) {
            return ['ok' => false, 'dir' => null, 'code' => 'storage.tmpfs.invalid', 'error' => "指定路径不是内存盘（tmpfs）: {$mount}"];
        }
        $dir = $mount . '/' . $serviceRoot;
        $probe = $mount;
        foreach (explode('/', $serviceRoot) as $segment) {
            $probe .= '/' . $segment;
            if (is_link($probe)) {
                return ['ok' => false, 'dir' => null, 'code' => 'storage.tmpfs.invalid', 'error' => "内存盘服务目录包含符号链接: {$probe}"];
            }
            if (!is_dir($probe) && !@mkdir($probe, 0750) && !is_dir($probe)) {
                return ['ok' => false, 'dir' => null, 'code' => 'storage.tmpfs.invalid', 'error' => "无法创建内存盘服务目录: {$probe}"];
            }
        }
        $realMount = realpath($mount);
        $realDir = realpath($dir);
        if ($realMount === false || $realDir === false || !self::pathWithin($realDir, $realMount) || $realDir === $realMount) {
            return ['ok' => false, 'dir' => null, 'code' => 'storage.tmpfs.invalid', 'error' => '内存盘服务目录越界'];
        }
        return ['ok' => true, 'dir' => $dir, 'code' => '', 'error' => ''];
    }

    /**
     * 初始化频道内存输出目录 <mount>/<serviceRoot>/<channelId>/（0750；幂等；自动重建）。
     * 返回 created=true 表示本次新建/重建（启动复检时用于事件 note）。
     *
     * @param array<string,mixed> $config
     * @return array{ok:bool,dir:?string,created:bool,code:string,error:string}
     */
    public static function prepareChannelDir(array $config, string $mount, string $channelId): array
    {
        $settings = self::settings($config);
        $channelId = strtolower(trim($channelId));
        if (preg_match('/^[a-z0-9]{4,12}$/', $channelId) !== 1) {
            return ['ok' => false, 'dir' => null, 'created' => false, 'code' => 'storage.tmpfs.invalid', 'error' => '频道 ID 不合法，无法初始化内存输出目录'];
        }
        $root = self::prepareServiceRoot($config, $mount, $settings['serviceRoot']);
        if (!$root['ok']) {
            return ['ok' => false, 'dir' => null, 'created' => false, 'code' => $root['code'], 'error' => $root['error']];
        }
        $serviceDir = (string)$root['dir'];
        $dir = $serviceDir . '/' . $channelId;
        if (is_link($dir)) {
            return ['ok' => false, 'dir' => null, 'created' => false, 'code' => 'storage.tmpfs.invalid', 'error' => "内存输出目录是符号链接: {$dir}"];
        }
        $created = false;
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0750) && !is_dir($dir)) {
                return ['ok' => false, 'dir' => null, 'created' => false, 'code' => 'storage.tmpfs.unavailable', 'error' => "无法创建内存输出目录: {$dir}"];
            }
            @chmod($dir, 0750);
            $created = true;
        }
        $realService = realpath($serviceDir);
        $realDir = realpath($dir);
        if ($realService === false || $realDir === false || !self::pathWithin($realDir, $realService) || $realDir === $realService) {
            return ['ok' => false, 'dir' => null, 'created' => false, 'code' => 'storage.tmpfs.invalid', 'error' => '内存输出目录越界'];
        }
        return ['ok' => true, 'dir' => $dir, 'created' => $created, 'code' => '', 'error' => ''];
    }

    /**
     * 清空频道内存输出目录内容（保留目录本身；用于停止/禁用）。
     *
     * @param array<string,mixed> $config
     * @param string|null $root 规划阶段解析出的实际输出根（follow 显式服务根时可能不在 serviceRoot 下）
     * @return array{ok:bool,removed:int,bytes:int,error:string}
     */
    public static function clearChannelDir(array $config, string $mount, string $channelId, ?string $root = null): array
    {
        $explicit = self::explicitCleanupTarget($mount, $channelId, $root);
        if ($explicit !== null) {
            $realTarget = $explicit['target'];
            $serviceDir = $explicit['boundary'];
        } else {
            $target = self::channelDir($config, $mount, $channelId);
            if ($target === null || !is_dir($target)) {
                return ['ok' => true, 'removed' => 0, 'bytes' => 0, 'error' => ''];
            }
            $serviceDir = realpath(rtrim($mount, '/') . '/' . self::settings($config)['serviceRoot']);
            $realTarget = realpath($target);
        }
        if ($serviceDir === false || $realTarget === false || !self::pathWithin($realTarget, $serviceDir) || $realTarget === $serviceDir) {
            return ['ok' => false, 'removed' => 0, 'bytes' => 0, 'error' => '内存输出目录越界，拒绝清理'];
        }
        $removed = 0;
        $bytes = 0;
        $items = @scandir($realTarget) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $realTarget . '/' . $item;
            if (is_link($path)) {
                @unlink($path);
                continue;
            }
            if (is_dir($path)) {
                [$r, $b] = self::removeTree($path);
                $removed += $r;
                $bytes += $b;
                continue;
            }
            $size = (int)@filesize($path);
            if (@unlink($path)) {
                $removed++;
                $bytes += $size;
            }
        }
        return ['ok' => true, 'removed' => $removed, 'bytes' => $bytes, 'error' => ''];
    }

    /**
     * 删除频道内存输出目录（频道删除时调用；默认仅删 <serviceRoot>/<channelId>）。
     *
     * @param array<string,mixed> $config
     * @param string|null $root 规划阶段解析出的实际输出根（follow 显式服务根时可能不在 serviceRoot 下）
     * @return array{ok:bool,removed:int,bytes:int,error:string}
     */
    public static function removeChannelDir(array $config, string $mount, string $channelId, ?string $root = null): array
    {
        $explicit = self::explicitCleanupTarget($mount, $channelId, $root);
        if ($explicit !== null) {
            $realTarget = $explicit['target'];
            $serviceDir = $explicit['boundary'];
        } else {
            $target = self::channelDir($config, $mount, $channelId);
            if ($target === null || !is_dir($target)) {
                return ['ok' => true, 'removed' => 0, 'bytes' => 0, 'error' => ''];
            }
            if (is_link($target)) {
                return ['ok' => false, 'removed' => 0, 'bytes' => 0, 'error' => '内存输出目录是符号链接，拒绝删除'];
            }
            $serviceDir = realpath(rtrim($mount, '/') . '/' . self::settings($config)['serviceRoot']);
            $realTarget = realpath($target);
        }
        if ($serviceDir === false || $realTarget === false || !self::pathWithin($realTarget, $serviceDir) || $realTarget === $serviceDir) {
            return ['ok' => false, 'removed' => 0, 'bytes' => 0, 'error' => '内存输出目录越界，拒绝删除'];
        }
        [$removed, $bytes] = self::removeTree($realTarget);
        return ['ok' => true, 'removed' => $removed, 'bytes' => $bytes, 'error' => ''];
    }

    /**
     * 校验调用方传入的实际输出根（仅允许 <mount>/…/<channelId>，拒绝符号链接与越界）。
     *
     * @return array{target:string,boundary:string}|null
     */
    private static function explicitCleanupTarget(string $mount, string $channelId, ?string $root): ?array
    {
        $channelId = strtolower(trim($channelId));
        $root = $root !== null ? trim($root) : '';
        if ($root === '' || preg_match('/^[a-z0-9]{4,12}$/', $channelId) !== 1) {
            return null;
        }
        $mountReal = realpath(rtrim($mount, '/'));
        if ($mountReal === false || !is_dir($mountReal)) {
            return null;
        }
        $candidate = rtrim($root, '/\\');
        if ($candidate === '' || basename($candidate) !== $channelId || is_link($candidate) || !is_dir($candidate)) {
            return null;
        }
        $real = realpath($candidate);
        if ($real === false || $real === $mountReal || !self::pathWithin($real, $mountReal)) {
            return null;
        }
        return ['target' => $real, 'boundary' => $mountReal];
    }

    /**
     * 清理 serviceRoot 下无对应频道的残留目录（只删形如频道 ID 的目录；不跟随符号链接）。
     *
     * @param array<string,mixed> $config
     * @param list<string> $activeChannelIds
     * @return array{removed:list<string>,bytes:int,dirs:int}
     */
    public static function cleanupUnreferenced(array $config, array $activeChannelIds, string $mount = ''): array
    {
        $settings = self::settings($config);
        $active = array_fill_keys($activeChannelIds, true);
        $removed = [];
        $bytes = 0;
        $detect = self::detect($config);
        foreach ($detect['mounts'] as $entry) {
            if (!$entry['writable']) {
                continue;
            }
            if ($mount !== '' && $entry['mount'] !== rtrim($mount, '/')) {
                continue;
            }
            $serviceDir = rtrim((string)$entry['mount'], '/') . '/' . $settings['serviceRoot'];
            if (!is_dir($serviceDir) || is_link($serviceDir)) {
                continue;
            }
            foreach (glob($serviceDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $name = basename($dir);
                if (is_link($dir) || preg_match('/^[a-z0-9]{4,12}$/', $name) !== 1) {
                    continue;
                }
                if (isset($active[$name])) {
                    continue;
                }
                $serviceReal = realpath($serviceDir);
                $dirReal = realpath($dir);
                if ($serviceReal === false || $dirReal === false || !self::pathWithin($dirReal, $serviceReal) || $dirReal === $serviceReal) {
                    continue;
                }
                [$r, $b] = self::removeTree($dirReal);
                $removed[] = $entry['mount'] . '/' . $settings['serviceRoot'] . '/' . $name;
                $bytes += $b;
            }
        }
        return ['removed' => $removed, 'bytes' => $bytes, 'dirs' => count($removed)];
    }

    /** 频道内存输出目录路径（不创建）。 */
    public static function channelDir(array $config, string $mount, string $channelId): ?string
    {
        $channelId = strtolower(trim($channelId));
        if ($mount === '' || preg_match('/^[a-z0-9]{4,12}$/', $channelId) !== 1) {
            return null;
        }
        return rtrim($mount, '/') . '/' . self::settings($config)['serviceRoot'] . '/' . $channelId;
    }

    /**
     * 从频道配置数据（tvlist 解析结果）解析内存输出目录（HLS/DASH 输出 storage.mode=memory 或频道级 storage.type=tmpfs 兼容）。
     *
     * @param array<string,mixed> $config 应用配置（含 storage 段）
     * @param array<string,mixed> $data 频道配置数据
     * @return list<array{mount:string,root:string,legacy:bool}>
     */
    public static function channelMemoryOutputs(array $config, array $data, string $channelId): array
    {
        $settings = self::settings($config);
        $storage = is_array($data['storage'] ?? null) ? $data['storage'] : [];
        $legacyTmpfs = strtolower(trim((string)($storage['type'] ?? 'disk'))) === 'tmpfs';
        $channelId = strtolower(trim($channelId));
        if (preg_match('/^[a-z0-9]{4,12}$/', $channelId) !== 1) {
            $channelId = '';
        }
        $out = [];
        foreach ((array)($data['outputs'] ?? []) as $output) {
            if (!is_array($output)) {
                continue;
            }
            $type = strtolower((string)($output['type'] ?? ''));
            if (!in_array($type, ['hls', 'dash'], true)) {
                continue;
            }
            $st = is_array($output['storage'] ?? null) ? $output['storage'] : [];
            $declaredMode = strtolower(trim((string)($st['mode'] ?? '')));
            $declaredPathMode = strtolower(trim((string)($output['pathMode'] ?? '')));
            $follow = null;
            // 2026-12-28：pathMode=follow 与规划阶段同源解析（默认根可能是内存盘）。
            // 仅看显式 storage.mode 会漏掉 follow memory，导致停止清空/删除目录都成为空操作。
            if ($declaredPathMode === 'follow' && $channelId !== '') {
                $follow = \Streaming\Kernel\PublishSettings::followTarget(
                    [
                        'paths' => is_array($config['paths'] ?? null) ? $config['paths'] : [],
                        'storage' => is_array($config['storage'] ?? null) ? $config['storage'] : [],
                    ],
                    self::publishSettings($config),
                    $channelId
                );
                $mode = (string)($follow['mode'] ?? 'disk');
                $legacy = false;
            } else {
                $mode = $declaredMode !== '' ? $declaredMode : ($legacyTmpfs ? 'memory' : 'disk');
                $legacy = $declaredMode === '' && $legacyTmpfs;
            }
            if ($mode !== 'memory') {
                continue;
            }
            $root = '';
            $mount = '';
            if ($follow !== null) {
                $root = trim((string)($follow['root'] ?? ''));
                $mount = trim((string)($follow['mount'] ?? ''));
            } else {
                $root = trim((string)($st['root'] ?? ''));
                if ($root === '') {
                    $path = trim((string)($output['path'] ?? ''));
                    if ($path !== '') {
                        $root = $path;
                    } elseif ($legacy && trim((string)($storage['root'] ?? '')) !== '') {
                        $root = rtrim((string)$storage['root'], '/\\') . ($channelId !== '' ? '/' . $channelId : '');
                    }
                }
                if ($root === '') {
                    $mountCfg = trim((string)($st['mount'] ?? ''));
                    $sel = self::selectMount($config, $mountCfg);
                    if ($sel['ok'] && $channelId !== '') {
                        $root = (string)$sel['mount'] . '/' . $settings['serviceRoot'] . '/' . $channelId;
                    }
                }
                if ($root === '') {
                    continue;
                }
                $mount = trim((string)($st['mount'] ?? ''));
            }
            if ($root === '') {
                continue;
            }
            if ($mount === '' || !self::pathWithin($root, $mount)) {
                $mount = StorageGuard::mountPoint($root);
            }
            $out[] = ['mount' => $mount, 'root' => $root, 'legacy' => $legacy];
        }
        return $out;
    }

    /**
     * 读取服务访问映射设置（publish.json）；缺路径或文件不存在时按默认设置（root=auto）处理。
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private static function publishSettings(array $config): array
    {
        $paths = is_array($config['paths'] ?? null) ? $config['paths'] : [];
        $configDir = rtrim((string)($paths['config'] ?? ''), '/\\');
        if ($configDir === '') {
            return [];
        }
        $file = $configDir . '/publish.json';
        return is_file($file) ? (new \Streaming\Kernel\PublishRegistry($file))->settings() : [];
    }

    /** 默认内存盘候选（用于快速配置/向导默认）：返回 ['mount'=>?string,'free'=>int,'root'=>string,'quota'=>int] */
    public static function defaultChoice(array $config, string $channelId = ''): array
    {
        $detect = self::detect($config);
        $mount = (string)($detect['default'] ?? '');
        if ($mount === '') {
            return ['mount' => null, 'free' => 0, 'root' => '', 'quota' => 0, 'hint' => (string)($detect['hint'] ?? '')];
        }
        $free = 0;
        foreach ($detect['mounts'] as $entry) {
            if ($entry['mount'] === $mount) {
                $free = (int)$entry['free'];
                break;
            }
        }
        $settings = self::settings($config);
        $root = $mount . '/' . $settings['serviceRoot'] . ($channelId !== '' ? '/' . strtolower($channelId) : '');
        // 默认配额：可用空间的 50%，上限 1 GiB，下限 16 MiB（且不超过可用空间 80%）。
        $quota = (int)min(1073741824, floor($free * 0.5));
        $quota = max(min($quota, (int)floor($free * 0.8)), min(16777216, (int)floor($free * 0.8)));
        return ['mount' => $mount, 'free' => $free, 'root' => $root, 'quota' => max(0, $quota), 'hint' => (string)($detect['hint'] ?? '')];
    }

    /**
     * @return array{0:int,1:int} [files, bytes]
     */
    private static function removeTree(string $dir): array
    {
        $files = 0;
        $bytes = 0;
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                if (@unlink($path)) {
                    $files++;
                }
                continue;
            }
            if (is_dir($path)) {
                [$r, $b] = self::removeTree($path);
                $files += $r;
                $bytes += $b;
                continue;
            }
            $size = (int)@filesize($path);
            if (@unlink($path)) {
                $files++;
                $bytes += $size;
            }
        }
        @rmdir($dir);
        return [$files, $bytes];
    }

    private static function dirSize(string $dir): int
    {
        $size = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO)
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                    $size += (int)@filesize($file->getPathname());
                }
            }
        } catch (\Throwable $e) {
            return $size;
        }
        return $size;
    }

    private static function unescapeMount(string $value): string
    {
        return str_replace(['\\040', '\\011', '\\012', '\\134'], [' ', "\t", "\n", '\\'], $value);
    }
}
