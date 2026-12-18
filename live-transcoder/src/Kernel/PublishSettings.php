<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * T4-87：服务访问「前缀 → 存储根」映射配置（config/publish.json 的 settings 段）。
 *
 * - publish.defaultPath 默认 `/`（频道 abc → /abc/playlist.m3u8）；可设 /live → /live/abc/playlist.m3u8；
 * - publish.root 默认 auto（跟随各频道输出存储），或显式绝对目录（磁盘/自定义/内存盘目录）；
 * - publish.aliases[] 额外前缀 → 根（auto 或显式目录）；
 * - publish.port 可选独立流端口（0 = 不启用）。
 *
 * 只做规范化/校验/URL 计算；站点片段与发布应用仍由 PublishFragment/PublishAccessSync 完成。
 */
final class PublishSettings
{
    /** 首段保留名（/live 可作为前缀；admin/api/assets/legacy 不可）。 */
    public const RESERVED_SEGMENTS = ['admin', 'api', 'assets', 'legacy'];

    /** @return array{defaultPath:string,root:string,aliases:list<array{prefix:string,root:string}>,port:int} */
    public static function defaults(): array
    {
        return ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 0];
    }

    /**
     * 规范化前缀；非法抛 \InvalidArgumentException（消息带字段名）。
     */
    public static function normalizePrefix(string $raw, string $field = 'publish.defaultPath'): string
    {
        $prefix = trim($raw);
        if ($prefix === '') {
            return '/';
        }
        if (!str_starts_with($prefix, '/')) {
            throw new \InvalidArgumentException($field . ' 必须以 / 开头');
        }
        if (str_contains($prefix, '..') || str_contains($prefix, '//') || str_contains($prefix, '\\')) {
            throw new \InvalidArgumentException($field . ' 含非法路径片段');
        }
        $prefix = rtrim($prefix, '/');
        if ($prefix === '') {
            return '/';
        }
        $segments = explode('/', ltrim($prefix, '/'));
        foreach ($segments as $seg) {
            if ($seg === '' || preg_match('/^[a-z0-9_-]+$/', $seg) !== 1) {
                throw new \InvalidArgumentException($field . ' 段只能包含小写字母、数字、下划线或连字符');
            }
        }
        if (in_array($segments[0], self::RESERVED_SEGMENTS, true)) {
            throw new \InvalidArgumentException($field . ' 不能使用保留名（admin/api/assets/legacy）');
        }
        return '/' . implode('/', $segments);
    }

    /**
     * @param mixed $raw
     */
    public static function normalizeRoot($raw, string $field = 'publish.root'): string
    {
        $root = is_string($raw) ? trim($raw) : '';
        if ($root === '' || strtolower($root) === 'auto') {
            return 'auto';
        }
        if (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $root) !== 1) {
            throw new \InvalidArgumentException($field . ' 只能是 auto 或绝对路径');
        }
        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $root) === 1) {
            throw new \InvalidArgumentException($field . ' 不能包含 ..');
        }
        $root = rtrim($root, '/\\');
        if ($root === '' || $root === '/') {
            throw new \InvalidArgumentException($field . ' 不能为系统根目录');
        }
        return $root;
    }

    /**
     * 校验显式根目录：存在/可写；若位于内存盘（tmpfs）则必须落在探测到的可写 tmpfs 挂载点内。
     *
     * @param array<string,mixed> $appConfig
     */
    public static function assertRootUsable(string $root, array $appConfig, string $field): void
    {
        if ($root === 'auto') {
            return;
        }
        if (!is_dir($root)) {
            throw new \InvalidArgumentException($field . ' 目录不存在');
        }
        if (!is_writable($root)) {
            throw new \InvalidArgumentException($field . ' 目录不可写');
        }
        if (\Streaming\Infrastructure\StorageGuard::isTmpfs($root) === true) {
            $detect = \Streaming\Infrastructure\TmpfsManager::detect($appConfig);
            $ok = false;
            foreach ((array)($detect['mounts'] ?? []) as $entry) {
                if (!is_array($entry) || empty($entry['writable'])) {
                    continue;
                }
                if (\Streaming\Infrastructure\TmpfsManager::pathWithin($root, (string)$entry['mount'])) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                throw new \InvalidArgumentException($field . ' 位于内存盘但不在已探测到的可写内存盘挂载点内');
            }
        }
    }

    /**
     * 校验并规范化设置（字段级 422 信息）。
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $appConfig
     * @return array{defaultPath:string,root:string,aliases:list<array{prefix:string,root:string}>,port:int}
     */
    public static function validate(array $input, array $appConfig): array
    {
        $settings = self::defaults();
        if (array_key_exists('defaultPath', $input) && $input['defaultPath'] !== null) {
            $settings['defaultPath'] = self::normalizePrefix((string)$input['defaultPath'], 'publish.defaultPath');
        }
        if (array_key_exists('root', $input) && $input['root'] !== null) {
            $settings['root'] = self::normalizeRoot($input['root'], 'publish.root');
        } elseif (array_key_exists('storage', $input) && $input['storage'] !== null) {
            // 兼容设计里的 publish.storage 别名。
            $settings['root'] = self::normalizeRoot($input['storage'], 'publish.storage');
        }
        if (array_key_exists('port', $input) && $input['port'] !== null && $input['port'] !== '') {
            $port = (int)$input['port'];
            if ($port !== 0 && ($port < 1024 || $port > 65535)) {
                throw new \InvalidArgumentException('publish.port 需在 1024-65535（0 关闭）');
            }
            $settings['port'] = $port;
        }
        $aliases = [];
        $rawAliases = $input['aliases'] ?? [];
        if (!is_array($rawAliases)) {
            throw new \InvalidArgumentException('publish.aliases 必须是数组');
        }
        foreach (array_values($rawAliases) as $i => $rawAlias) {
            if (!is_array($rawAlias)) {
                throw new \InvalidArgumentException("publish.aliases.{$i} 必须是对象 {prefix, root}");
            }
            $aliasPrefix = self::normalizePrefix((string)($rawAlias['prefix'] ?? ''), "publish.aliases.{$i}.prefix");
            if ($aliasPrefix === '/') {
                throw new \InvalidArgumentException("publish.aliases.{$i}.prefix 不能为 /（缺省路径已占用）");
            }
            $aliasRoot = self::normalizeRoot($rawAlias['root'] ?? 'auto', "publish.aliases.{$i}.root");
            $aliases[] = ['prefix' => $aliasPrefix, 'root' => $aliasRoot];
        }
        // 重复/重叠校验：别名之间不得相同或互为前缀；不得与缺省路径相同；缺省路径非 / 时别名不能是其子路径。
        $seen = [];
        foreach ($aliases as $i => $alias) {
            if ($alias['prefix'] === $settings['defaultPath']) {
                throw new \InvalidArgumentException("publish.aliases.{$i}.prefix 与缺省路径重复");
            }
            if (isset($seen[$alias['prefix']])) {
                throw new \InvalidArgumentException("publish.aliases.{$i}.prefix 重复");
            }
            $seen[$alias['prefix']] = true;
            foreach ($aliases as $j => $other) {
                if ($i >= $j) {
                    continue;
                }
                if (str_starts_with($alias['prefix'] . '/', $other['prefix'] . '/')
                    || str_starts_with($other['prefix'] . '/', $alias['prefix'] . '/')) {
                    throw new \InvalidArgumentException("publish.aliases.{$i}.prefix 与 publish.aliases.{$j}.prefix 重叠");
                }
            }
            if ($settings['defaultPath'] !== '/'
                && (str_starts_with($alias['prefix'] . '/', $settings['defaultPath'] . '/')
                    || str_starts_with($settings['defaultPath'] . '/', $alias['prefix'] . '/'))) {
                throw new \InvalidArgumentException("publish.aliases.{$i}.prefix 与缺省路径重叠");
            }
        }
        $settings['aliases'] = $aliases;
        self::assertRootUsable($settings['root'], $appConfig, 'publish.root');
        foreach ($settings['aliases'] as $i => $alias) {
            self::assertRootUsable($alias['root'], $appConfig, "publish.aliases.{$i}.root");
        }
        return $settings;
    }

    /**
     * 读取已保存设置（默认值补齐；保留 aliases 形状）。
     *
     * @param array<string,mixed> $stored
     * @return array{defaultPath:string,root:string,aliases:list<array{prefix:string,root:string}>,port:int}
     */
    public static function resolve(array $stored): array
    {
        $settings = self::defaults();
        if (isset($stored['defaultPath']) && is_string($stored['defaultPath']) && $stored['defaultPath'] !== '') {
            $candidate = str_starts_with($stored['defaultPath'], '/') ? rtrim($stored['defaultPath'], '/') : '';
            $settings['defaultPath'] = $candidate === '' ? '/' : $candidate;
        }
        if (isset($stored['root']) && is_string($stored['root']) && $stored['root'] !== '') {
            $settings['root'] = $stored['root'];
        }
        if (isset($stored['port'])) {
            $settings['port'] = (int)$stored['port'];
        }
        $aliases = [];
        foreach ((array)($stored['aliases'] ?? []) as $alias) {
            if (is_array($alias) && isset($alias['prefix']) && is_string($alias['prefix']) && $alias['prefix'] !== '' && $alias['prefix'] !== '/') {
                $aliases[] = ['prefix' => rtrim($alias['prefix'], '/'), 'root' => (string)($alias['root'] ?? 'auto') ?: 'auto'];
            }
        }
        $settings['aliases'] = array_values($aliases);
        return $settings;
    }

    /** @param array<string,mixed> $settings */
    public static function digest(array $settings): string
    {
        $resolved = self::resolve($settings);
        return hash('sha256', (string)json_encode($resolved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** 前缀 + 频道 ID 的访问基路径（前缀 `/` → `/abc`，`/live` → `/live/abc`）。 */
    public static function basePath(string $prefix, string $channelId): string
    {
        $prefix = rtrim($prefix, '/');
        return ($prefix === '' ? '' : $prefix) . '/' . $channelId;
    }

    /**
     * T4-98：输出「跟随服务访问」时，缺省根下 <channelId>/ 的解析结果。
     * publish.root=auto 按内存盘优先/磁盘默认；显式根时落在该根下（tmpfs 根为内存输出，其余为磁盘输出）。
     *
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $settings
     * @return array{mode:string,mount:string,root:string,type:string}
     */
    public static function followTarget(array $appConfig, array $settings, string $channelId): array
    {
        $resolved = self::resolve($settings);
        $rootConfig = $resolved['root'];
        if ($rootConfig !== 'auto') {
            $rootDir = rtrim($rootConfig, '/\\');
            $dir = $rootDir . '/' . $channelId;
            $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
            $inMedia = $media !== '' && \Streaming\Infrastructure\TmpfsManager::pathWithin($rootDir, $media);
            $isTmpfs = !$inMedia && \Streaming\Infrastructure\StorageGuard::isTmpfs($rootDir) === true;
            $type = $inMedia ? 'disk' : ($isTmpfs ? 'memory' : 'custom');
            return [
                'mode' => $isTmpfs ? 'memory' : 'disk',
                'mount' => $isTmpfs ? \Streaming\Infrastructure\StorageGuard::mountPoint($rootDir) : '',
                'root' => $dir,
                'type' => $type,
            ];
        }
        $storageConfig = ['storage' => is_array($appConfig['storage'] ?? null) ? $appConfig['storage'] : []];
        $choice = \Streaming\Infrastructure\TmpfsManager::defaultChoice($storageConfig, $channelId);
        if (($choice['mount'] ?? null) !== null) {
            return ['mode' => 'memory', 'mount' => (string)$choice['mount'], 'root' => (string)$choice['root'], 'type' => 'memory'];
        }
        $media = rtrim((string)($appConfig['paths']['media'] ?? ''), '/\\');
        return ['mode' => 'disk', 'mount' => '', 'root' => ($media !== '' ? $media . '/hls/' . $channelId : ''), 'type' => 'disk'];
    }

    /**
     * 各前缀示例 URL。
     *
     * @param array<string,mixed> $settings
     * @return list<array{prefix:string,root:string,base:string,url:string}>
     */
    public static function exampleUrls(array $settings, string $channelId, string $kind = 'HLS', bool $abr = false): array
    {
        $resolved = self::resolve($settings);
        $suffix = strtoupper($kind) === 'DASH' ? 'manifest.mpd' : ($abr ? 'master.m3u8' : 'playlist.m3u8');
        $out = [];
        $entries = [['prefix' => $resolved['defaultPath'], 'root' => $resolved['root']]];
        foreach ($resolved['aliases'] as $alias) {
            $entries[] = $alias;
        }
        foreach ($entries as $entry) {
            $base = self::basePath((string)$entry['prefix'], $channelId);
            $out[] = ['prefix' => (string)$entry['prefix'], 'root' => (string)$entry['root'], 'base' => $base, 'url' => $base . '/' . $suffix];
        }
        return $out;
    }
}
