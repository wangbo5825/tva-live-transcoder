<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * T4-87：服务访问「前缀 → 存储根」映射配置（config/publish.json 的 settings 段）。
 *
 * - publish.defaultPath 默认 `/`（频道 abc → /abc/playlist.m3u8）；可设 /live → /live/abc/playlist.m3u8；
 * - publish.root 默认 auto（跟随各频道输出存储），或显式绝对目录（磁盘/自定义/内存盘目录）；
 * - publish.aliases[] 额外前缀 → 根（auto 或显式目录）；
 * - publish.protocol 流访问协议：both（默认，HTTP+HTTPS）/ http / https；
 * - publish.access 访问控制：stream（流）与 admin（管理面）各自 {allow,deny} IP/CIDR 列表。
 *
 * 2026-12-28 用户新口径：18100/18443 固定为管理端口（同站点），取消独立流端口与证书管理配置；
 * 证书由管理员手工管理（默认使用本地自签证书文件）。
 *
 * 只做规范化/校验/URL 计算；站点片段与发布应用仍由 PublishFragment/PublishAccessSync 完成。
 */
final class PublishSettings
{
    /**
     * 首段保留名（/live 可作为前缀；应用路由前缀不可，避免静态默认根/别名与站点路由冲突导致 404）。
     * 与 PublishFragment::renderStaticRegion 的精确保留路径清单保持一致。
     */
    public const RESERVED_SEGMENTS = [
        'admin', 'api', 'assets', 'legacy',
        'login', 'logout', 'signin', 'account',
        'channels', 'system', 'monitor', 'profiles', 'services', 'plugins',
    ];

    /** 协议策略取值（新口径）；旧 allow/redirect/https_only 在 normalizeProtocol 中兼容映射。 */
    public const PROTOCOLS = ['both', 'http', 'https'];
    public const LEGACY_PROTOCOL_MAP = ['allow' => 'both', 'redirect' => 'https', 'https_only' => 'https'];

    /** @return array{defaultPath:string,root:string,aliases:list<array{prefix:string,root:string}>,protocol:string,access:array{stream:array{allow:list<string>,deny:list<string>},admin:array{allow:list<string>,deny:list<string>}}} */
    public static function defaults(): array
    {
        return [
            'defaultPath' => '/',
            'root' => 'auto',
            'aliases' => [],
            'protocol' => 'both',
            'access' => [
                'stream' => ['allow' => [], 'deny' => []],
                'admin' => ['allow' => [], 'deny' => []],
            ],
        ];
    }

    /** 协议归一：接受新旧值；非法抛 PublishTlsException。 */
    public static function normalizeProtocol(mixed $raw, string $default = 'both'): string
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_string($raw)) {
            throw new PublishTlsException('publish.protocol.invalid', 'publish.protocol 只能是 both/http/https（兼容 allow/redirect/https_only）');
        }
        $value = strtolower(trim($raw));
        $value = self::LEGACY_PROTOCOL_MAP[$value] ?? $value;
        if (!in_array($value, self::PROTOCOLS, true)) {
            throw new PublishTlsException('publish.protocol.invalid', 'publish.protocol 只能是 both/http/https（兼容 allow/redirect/https_only）');
        }
        return $value;
    }

    /**
     * 归一访问控制列表：allow/deny 支持数组或逗号/空白分隔字符串；IP 或 CIDR 校验。
     *
     * @return array{allow:list<string>,deny:list<string>}
     */
    public static function normalizeAccessPair(mixed $input, array $base, string $field): array
    {
        if ($input === null || $input === '') {
            return $base;
        }
        if (!is_array($input)) {
            throw new PublishTlsException('publish.access.invalid', $field . ' 必须是 {allow:[],deny:[]}');
        }
        $out = [];
        foreach (['allow', 'deny'] as $kind) {
            $raw = array_key_exists($kind, $input) ? $input[$kind] : ($base[$kind] ?? []);
            $items = [];
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (!is_scalar($item)) {
                        throw new PublishTlsException('publish.access.invalid', "{$field}.{$kind} 只能包含 IP/CIDR 字符串");
                    }
                    $items[] = ['value' => (string)$item, 'line' => 0];
                }
            } elseif (is_string($raw)) {
                // 多行 textarea：保留行号，便于错误信息定位到具体行。
                $lineNo = 0;
                foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
                    $lineNo++;
                    foreach (preg_split('/[\s,]+/', trim((string)$line)) ?: [] as $item) {
                        if (trim((string)$item) === '') {
                            continue;
                        }
                        $items[] = ['value' => (string)$item, 'line' => $lineNo];
                    }
                }
            } elseif ($raw !== null) {
                throw new PublishTlsException('publish.access.invalid', "{$field}.{$kind} 必须是数组或以逗号分隔的字符串");
            }
            $clean = [];
            foreach ($items as $item) {
                $entry = trim((string)($item['value'] ?? ''));
                if ($entry === '') {
                    continue;
                }
                if (!self::validIpCidr($entry)) {
                    $lineNo = (int)($item['line'] ?? 0);
                    $where = $lineNo > 0 ? " 第 {$lineNo} 行" : '';
                    throw new PublishTlsException('publish.access.invalid', "{$field}.{$kind}{$where} 包含无效 IP/CIDR: {$entry}");
                }
                $clean[] = $entry;
            }
            $out[$kind] = array_values(array_unique($clean));
        }
        return $out;
    }

    /** @return array{stream:array{allow:list<string>,deny:list<string>},admin:array{allow:list<string>,deny:list<string>}} */
    public static function normalizeAccess(mixed $input, array $base): array
    {
        if ($input === null) {
            return $base;
        }
        if (!is_array($input)) {
            throw new PublishTlsException('publish.access.invalid', 'publish.access 必须是含 stream/admin 的对象');
        }
        return [
            'stream' => self::normalizeAccessPair($input['stream'] ?? null, $base['stream'] ?? ['allow' => [], 'deny' => []], 'publish.access.stream'),
            'admin' => self::normalizeAccessPair($input['admin'] ?? null, $base['admin'] ?? ['allow' => [], 'deny' => []], 'publish.access.admin'),
        ];
    }

    public static function validIpCidr(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (!str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }
        [$ip, $bits] = explode('/', $value, 2);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || preg_match('/^\d+$/', $bits) !== 1) {
            return false;
        }
        $bits = (int)$bits;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $bits >= 0 && $bits <= 32;
        }
        return $bits >= 0 && $bits <= 128;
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
            throw new \InvalidArgumentException($field . ' 不能使用应用保留名（admin/api/assets/legacy/login/logout/signin/account/channels/system/monitor/profiles/services/plugins）');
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
     * @param array<string,mixed> $options 保留参数（历史调用兼容；当前未使用）
     * @param array<string,mixed>|null $base 已保存设置（协议/访问控制缺省时继承）
     * @return array{defaultPath:string,root:string,aliases:list<array{prefix:string,root:string}>,protocol:string,access:array{stream:array{allow:list<string>,deny:list<string>},admin:array{allow:list<string>,deny:list<string>}}}
     */
    public static function validate(array $input, array $appConfig, array $options = [], ?array $base = null): array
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
        // 2026-12-28 用户新口径：独立流端口配置已取消（旧 publish.port 输入忽略，不再落盘/渲染）。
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

        // 2026-12-28 新口径：流协议（both/http/https）+ 流/管理访问控制；证书管理配置已移除。
        $baseResolved = $base !== null ? self::resolve($base) : null;
        $rawProtocol = array_key_exists('protocol', $input) ? $input['protocol'] : ($baseResolved['protocol'] ?? 'both');
        $settings['protocol'] = self::normalizeProtocol($rawProtocol, $baseResolved['protocol'] ?? 'both');
        $baseAccess = $baseResolved['access'] ?? self::defaults()['access'];
        $rawAccess = array_key_exists('access', $input) ? $input['access'] : null;
        $settings['access'] = self::normalizeAccess($rawAccess, $baseAccess);
        return $settings;
    }

    /**
     * 读取已保存设置（默认值补齐；保留 aliases 形状；协议/访问控制缺省继承默认值）。
     *
     * @param array<string,mixed> $stored
     * @return array{defaultPath:string,root:string,aliases:list<array{prefix:string,root:string}>,protocol:string,access:array{stream:array{allow:list<string>,deny:list<string>},admin:array{allow:list<string>,deny:list<string>}}}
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
        $aliases = [];
        foreach ((array)($stored['aliases'] ?? []) as $alias) {
            if (is_array($alias) && isset($alias['prefix']) && is_string($alias['prefix']) && $alias['prefix'] !== '' && $alias['prefix'] !== '/') {
                $aliases[] = ['prefix' => rtrim($alias['prefix'], '/'), 'root' => (string)($alias['root'] ?? 'auto') ?: 'auto'];
            }
        }
        $settings['aliases'] = array_values($aliases);
        $storedProtocol = $stored['protocol'] ?? 'both';
        if (is_string($storedProtocol)) {
            $normalized = strtolower(trim($storedProtocol));
            $normalized = self::LEGACY_PROTOCOL_MAP[$normalized] ?? $normalized;
            $settings['protocol'] = in_array($normalized, self::PROTOCOLS, true) ? $normalized : 'both';
        } else {
            $settings['protocol'] = 'both';
        }
        $storedAccess = is_array($stored['access'] ?? null) ? $stored['access'] : [];
        foreach (['stream', 'admin'] as $kind) {
            $pair = is_array($storedAccess[$kind] ?? null) ? $storedAccess[$kind] : [];
            $allow = [];
            $deny = [];
            foreach ([\Streaming\Kernel\AccessRule::normalizeList($pair['allow'] ?? []), \Streaming\Kernel\AccessRule::normalizeList($pair['deny'] ?? [])] as $idx => $list) {
                $clean = [];
                foreach ($list as $entry) {
                    if (self::validIpCidr((string)$entry)) {
                        $clean[] = trim((string)$entry);
                    }
                }
                if ($idx === 0) {
                    $allow = array_values(array_unique($clean));
                } else {
                    $deny = array_values(array_unique($clean));
                }
            }
            $settings['access'][$kind] = ['allow' => $allow, 'deny' => $deny];
        }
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
