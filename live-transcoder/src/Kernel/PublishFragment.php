<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 发布入口 → Caddy 站点片段与访问规则（T2-22）。
 *
 * 只做纯文本渲染，不碰文件系统（apply / 校验 / 回滚在 PublishAccessSync）。
 *
 * 两种渲染方式：
 * - access_filter：frampp 自带 caddy-access 模块（`access { name … rules file … default_action … }`），
 *   每个「策略组合」一个独立实例名与规则文件，避免和 8080 站点的 frampp_access 重名；
 * - remote_ip：模块不可用时的等价兜底，用 Caddy 原生 `remote_ip` 匹配 + `respond 403`。
 *
 * 受管区块用 `# BEGIN tva-publish-access` / `# END tva-publish-access` 包裹，
 * 只替换这两行之间的内容，绝不重写整份站点片段。
 */
final class PublishFragment
{
    public const MODE_ACCESS_FILTER = 'access_filter';
    public const MODE_REMOTE_IP = 'remote_ip';

    public const REGION_BEGIN = '# BEGIN tva-publish-access';
    public const REGION_END = '# END tva-publish-access';
    public const REGION_MAP_BEGIN = '# BEGIN tva-publish-map';
    public const REGION_MAP_END = '# END tva-publish-map';

    /** intranet 策略默认放行的私网段（含 IPv4/IPv6 回环，便于本机与 localhost 访问）。 */
    private const INTRANET_CIDRS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '::1/128'];

    public function __construct(
        private readonly string $siteFile,
        private readonly string $rulesDir,
    ) {
    }

    public function siteFile(): string
    {
        return $this->siteFile;
    }

    public function rulesDir(): string
    {
        return $this->rulesDir;
    }

    /**
     * 生成站点片段内容与规则文件。
     *
     * 两段受管区块：
     * - tva-publish-map：把 /live/<channel_id>/ 映射到入口输出目录（file_server，只读该目录）；
     * - tva-publish-access：按策略限制来源 IP（caddy-access 或 remote_ip）。
     *
     * @param list<array<string,mixed>> $entries
     * @return array{content:string,rules:array<string,string>,groups:list<array<string,mixed>>,maps:list<array<string,mixed>>,mode:string}
     */
    public function render(array $entries, string $mode = self::MODE_ACCESS_FILTER): array
    {
        if (!in_array($mode, [self::MODE_ACCESS_FILTER, self::MODE_REMOTE_IP], true)) {
            throw new \InvalidArgumentException('未知的发布规则渲染方式: ' . $mode);
        }
        $blocks = [];
        $mapBlocks = [];
        $rules = [];
        $groups = [];
        $maps = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $map = $this->mapping($entry);
            if ($map !== null) {
                $mapBlocks[] = $this->renderMapBlock($entry, $map);
                $maps[] = $map;
            }
            $paths = $this->entryPaths($entry);
            if ($paths === []) {
                continue;
            }
            $policy = $this->policy($entry);
            $key = $this->groupKey($entry, $policy);
            $matcher = '@tvaacc_' . $key;
            $ruleFile = rtrim($this->rulesDir, '/\\') . '/tva-access-' . $key . '.rules';
            if ($mode === self::MODE_ACCESS_FILTER) {
                $rules[$ruleFile] = $this->renderRules($policy);
                $blocks[] = $this->renderAccessFilterBlock($entry, $matcher, $ruleFile, $policy['default']);
            } else {
                $blocks[] = $this->renderRemoteIpBlock($entry, $matcher, $policy);
            }
            $groups[] = [
                'entry' => (string)($entry['id'] ?? ''),
                'channel' => (string)($entry['channel'] ?? ''),
                'paths' => $paths,
                'policy' => (string)($entry['access'] ?? 'intranet'),
                'default' => $policy['default'],
                'allow' => $policy['allow'],
                'deny' => $policy['deny'],
                'key' => $key,
                // 本机探针自测预期：回环地址按策略是否放行。
                'loopback_allowed' => AccessRule::allows('127.0.0.1', (string)($entry['access'] ?? 'intranet'), $policy['allow'], $policy['deny']),
            ];
        }

        $original = is_file($this->siteFile) ? (string)file_get_contents($this->siteFile) : '';
        $content = $this->replaceNamedRegion($original, self::REGION_MAP_BEGIN, self::REGION_MAP_END, implode("\n", $mapBlocks));
        $content = $this->replaceNamedRegion($content, self::REGION_BEGIN, self::REGION_END, implode("\n", $blocks));

        return [
            'content' => $content,
            'rules' => $rules,
            'groups' => $groups,
            'maps' => $maps,
            'mode' => $mode,
        ];
    }

    /**
     * T4-87/W90：专用流端口站点片段（只提供流映射，无管理界面/API，/admin* 返回 404）。
     *
     * @param list<array<string,mixed>> $entries
     * @return array{content:string,rules:array<string,string>,groups:list<array<string,mixed>>,maps:list<array<string,mixed>>,mode:string}
     */
    public function renderDedicated(array $entries, int $port, string $mode = self::MODE_ACCESS_FILTER): array
    {
        if ($port < 1024 || $port > 65535) {
            throw new \InvalidArgumentException('专用流端口需在 1024-65535');
        }
        if (!in_array($mode, [self::MODE_ACCESS_FILTER, self::MODE_REMOTE_IP], true)) {
            throw new \InvalidArgumentException('未知的发布规则渲染方式: ' . $mode);
        }
        $blocks = [];
        $mapBlocks = [];
        $rules = [];
        $groups = [];
        $maps = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $map = $this->mapping($entry);
            if ($map !== null) {
                $mapBlocks[] = $this->renderMapBlock($entry, $map);
                $maps[] = $map;
            }
            $paths = $this->entryPaths($entry);
            if ($paths === []) {
                continue;
            }
            $policy = $this->policy($entry);
            $key = $this->groupKey($entry, $policy);
            $matcher = '@tvaacc_' . $key;
            $ruleFile = rtrim($this->rulesDir, '/\\') . '/tva-access-' . $key . '.rules';
            if ($mode === self::MODE_ACCESS_FILTER) {
                $rules[$ruleFile] = $this->renderRules($policy);
                // 专用流端口与主站点在同一 Caddy 进程内：access_filter 实例名必须唯一，避免重名冲突。
                $blocks[] = $this->renderAccessFilterBlock($entry, $matcher, $ruleFile, $policy['default'], 'tva_stream_');
            } else {
                $blocks[] = $this->renderRemoteIpBlock($entry, $matcher, $policy);
            }
            $groups[] = [
                'entry' => (string)($entry['id'] ?? ''),
                'channel' => (string)($entry['channel'] ?? ''),
                'paths' => $paths,
                'policy' => (string)($entry['access'] ?? 'intranet'),
                'default' => $policy['default'],
                'allow' => $policy['allow'],
                'deny' => $policy['deny'],
                'key' => $key,
                'loopback_allowed' => AccessRule::allows('127.0.0.1', (string)($entry['access'] ?? 'intranet'), $policy['allow'], $policy['deny']),
            ];
        }
        $body = implode("\n", $mapBlocks);
        if ($blocks !== []) {
            $body .= ($body !== '' ? "\n" : '') . implode("\n", $blocks);
        }
        $indented = $body !== '' ? (string)preg_replace('/^/m', "\t\t", $body) . "\n" : '';
        $content = ":{$port} {\n"
            . "\t# 由 live-transcoder 控制面生成（专用流端口：仅流映射，无管理界面/API；/admin* 拒绝）\n"
            . "\troute {\n"
            . "\t\t@tva_stream_admin path /admin /admin/*\n"
            . "\t\trespond @tva_stream_admin 404\n"
            . $indented
            . "\t\trespond 404\n"
            . "\t}\n}\n";
        return ['content' => $content, 'rules' => $rules, 'groups' => $groups, 'maps' => $maps, 'mode' => $mode];
    }

    /**
     * 入口的媒体映射（T4-45）：只接受规范化的 /live/<channel_id>/ 与 media 根内的输出目录。
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>|null
     */
    public function mapping(array $entry): ?array
    {
        $mode = (string)($entry['mode'] ?? '');
        // P1-5：旧条目兼容——root-compat ≡ 缺省路径 /（<id>/…）；live-path ≡ /live/<id>/… + /live/<id>.m3u8 别名。
        if (!in_array($mode, ['frampp-subpath', 'root-compat', 'live-path'], true)) {
            return null;
        }
        $id = (string)($entry['channel_id'] ?? '');
        if (!ChannelId::isValid($id)) {
            return null;
        }
        $target = rtrim(trim((string)($entry['target'] ?? '')), '/');
        if ($target === '' || str_contains($target, '..')) {
            return null;
        }
        // 必须绝对路径：Linux 用 /…，Windows（测试机）用 X:\…
        if (preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $target) !== 1) {
            return null;
        }
        // T4-87：映射前缀可配置（path=<前缀>/<channel_id>；旧条目仍为 /live/<id>）。
        $base = '/live/' . $id;
        if ($mode === 'root-compat') {
            $base = '/' . $id;
        } elseif ($mode === 'frampp-subpath') {
            $rawPath = rtrim(trim((string)($entry['path'] ?? '')), '/');
            if ($rawPath !== '' && preg_match('#^/[a-z0-9_/-]+$#', $rawPath) === 1
                && str_ends_with($rawPath, '/' . $id) && !str_contains($rawPath, '..')) {
                $base = $rawPath;
            }
        }
        $dash = strtoupper((string)($entry['kind'] ?? 'HLS')) === 'DASH';
        $suffix = $dash ? 'manifest.mpd' : (!empty($entry['abr']) ? 'master.m3u8' : 'playlist.m3u8');
        $alias = null;
        if (preg_match('#^/live/([a-z0-9]+)$#', $base, $m) === 1) {
            // 旧 live-path 兼容别名：/live/<id>.m3u8 → playlist/master；DASH → /live/<id>.mpd。
            $alias = [
                'path' => '/live/' . $id . ($dash ? '.mpd' : '.m3u8'),
                'file' => '/' . $suffix,
            ];
        }
        return [
            'entry' => (string)($entry['id'] ?? ''),
            'channel' => (string)($entry['channel'] ?? ''),
            'channel_id' => $id,
            'target' => $target,
            'base' => $base,
            'paths' => [$base, $base . '/*'],
            'url' => $base . '/' . $suffix,
            'alias' => $alias,
            'key' => substr(sha1($id . '|' . $target . '|' . $base), 0, 10),
        ];
    }

    /**
     * 只读映射：Caddy 先做路径规范化，`..` 会被折叠，匹配不到 /live/<id>/* 就不会进这个 handler；
     * root 固定为入口输出目录，因此不会逃到 var/state、config、logs。
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $map
     */
    private function renderMapBlock(array $entry, array $map): string
    {
        // handle_path 只接受字面量路径（不接受命名 matcher），并且会把 /live/<id> 前缀去掉；
        // 不用它的话 file_server 会去找 <root>/live/<id>/playlist.m3u8（实测 404）。
        $out = "\t# 发布映射 {$this->comment($entry)} → {$map['base']}\n"
            . "\thandle_path {$map['base']}/* {\n"
            . "\t\troot * {$map['target']}\n"
            . "\t\tfile_server\n"
            . "\t}";
        $alias = is_array($map['alias'] ?? null) ? $map['alias'] : null;
        if ($alias !== null) {
            $out .= "\n\t# 旧 live-path 兼容别名 {$alias['path']} → {$alias['file']}\n"
                . "\thandle {$alias['path']} {\n"
                . "\t\troot * {$map['target']}\n"
                . "\t\trewrite * {$alias['file']}\n"
                . "\t\tfile_server\n"
                . "\t}";
        }
        return $out;
    }

    /**
     * 目标目录必须落在受控发布根内（允许目录尚未创建，但最近的已存在祖先必须在根内）。
     */
    public static function withinRoot(string $target, string $root): bool
    {
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return false;
        }
        $probe = $target;
        while ($probe !== '' && $probe !== '/' && !is_dir($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                return false;
            }
            $probe = $parent;
        }
        $real = realpath($probe);
        if ($real === false) {
            return false;
        }
        return $real === $realRoot
            || str_starts_with($real . DIRECTORY_SEPARATOR, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    /**
     * 目录顶层是否有越权符号链接。
     *
     * 输出目录由本系统写，顶层链接通常是配置错误；但 T4-35 的单码率兼容别名
     * （master.m3u8 -> playlist.m3u8）是发布入口必须支持的，因此只拒绝指向目录外的链接。
     */
    public static function containsSymlink(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        $realDir = realpath($dir);
        if ($realDir === false) {
            return false;
        }
        $prefix = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (!is_link($path)) {
                continue;
            }
            $real = realpath($path);
            // 同目录内解析（如 master.m3u8 -> playlist.m3u8）允许；悬空或指向目录外一律拒绝。
            if ($real !== false && str_starts_with($real, $prefix)) {
                continue;
            }
            return true;
        }
        return false;
    }

    /**
     * 入口在管理端口上的请求路径（只处理子路径映射；独立端口由专用站点片段负责）。
     *
     * @param array<string,mixed> $entry
     * @return list<string>
     */
    public function entryPaths(array $entry): array
    {
        return self::entryPathsFor($entry);
    }

    /**
     * @param array<string,mixed> $entry
     * @return list<string>
     */
    public static function entryPathsFor(array $entry): array
    {
        $mode = (string)($entry['mode'] ?? '');
        if ($mode === 'frampp-subpath') {
            $path = rtrim(trim((string)($entry['path'] ?? '')), '/');
        } elseif (in_array($mode, ['root-compat', 'live-path'], true)) {
            $id = (string)($entry['channel_id'] ?? '');
            if (!ChannelId::isValid($id)) {
                return [];
            }
            $path = $mode === 'root-compat' ? '/' . $id : '/live/' . $id;
        } else {
            return [];
        }
        if ($path === '' || !str_starts_with($path, '/') || str_contains($path, '..')) {
            return [];
        }
        if (preg_match('#^/[A-Za-z0-9._/-]+$#', $path) !== 1) {
            return [];
        }
        $paths = [$path, $path . '/*'];
        if (preg_match('#^/live/([a-z0-9]+)$#', $path, $m) === 1) {
            $dash = strtoupper((string)($entry['kind'] ?? 'HLS')) === 'DASH';
            $paths[] = '/live/' . $m[1] . ($dash ? '.mpd' : '.m3u8');
        }
        return $paths;
    }

    /**
     * 策略 → 默认动作 + allow/deny 列表（deny 优先）。
     *
     * @param array<string,mixed> $entry
     * @return array{default:string,allow:list<string>,deny:list<string>}
     */
    public function policy(array $entry): array
    {
        $allow = AccessRule::normalizeList($entry['allow'] ?? []);
        $deny = AccessRule::normalizeList($entry['deny'] ?? []);
        $access = strtolower(trim((string)($entry['access'] ?? 'intranet')));
        $effectiveAllow = match ($access) {
            'public' => [],
            'intranet' => array_values(array_unique(array_merge(self::INTRANET_CIDRS, $allow))),
            default => $allow,
        };
        return [
            'default' => $access === 'public' ? 'allow' : 'block',
            'allow' => $effectiveAllow,
            'deny' => $deny,
        ];
    }

    /**
     * caddy-access 规则文件：deny 行在前（deny 优先），格式 `<IP|CIDR|code:XX> <allow|block>`。
     *
     * @param array{default:string,allow:list<string>,deny:list<string>} $policy
     */
    public function renderRules(array $policy): string
    {
        $lines = [
            '# 由 live-transcoder 控制面生成（T2-22），请勿手改',
            '# 格式 / format: <IP|CIDR|code:XX> <allow|block>',
        ];
        foreach ($policy['deny'] as $cidr) {
            $lines[] = $cidr . ' block';
        }
        foreach ($policy['allow'] as $cidr) {
            $lines[] = $cidr . ' allow';
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string,mixed> $entry
     */
    private function renderAccessFilterBlock(array $entry, string $matcher, string $ruleFile, string $default, string $instancePrefix = 'tva_access_'): string
    {
        $key = substr($matcher, strlen('@tvaacc_'));
        return "\t# 入口 {$this->comment($entry)}：access_filter（默认 {$default}）\n"
            . "\t{$matcher} path " . implode(' ', $this->entryPaths($entry)) . "\n"
            . "\troute {$matcher} {\n"
            . "\t\taccess {\n"
            . "\t\t\tname {$instancePrefix}{$key}\n"
            . "\t\t\trules file {$ruleFile}\n"
            . "\t\t\tdefault_action {$default}\n"
            . "\t\t}\n"
            . "\t}";
    }

    /**
     * Caddy 原生 remote_ip 兜底：默认 block 时先按 deny 拒绝，再拒绝不在 allow 里的来源。
     *
     * @param array<string,mixed> $entry
     * @param array{default:string,allow:list<string>,deny:list<string>} $policy
     */
    private function renderRemoteIpBlock(array $entry, string $matcher, array $policy): string
    {
        $out = ["\t# 入口 {$this->comment($entry)}：remote_ip（默认 {$policy['default']}）"];
        $out[] = "\t{$matcher} path " . implode(' ', $this->entryPaths($entry));
        $out[] = "\troute {$matcher} {";
        if ($policy['deny'] !== []) {
            $out[] = "\t\t{$matcher}_deny remote_ip " . implode(' ', $policy['deny']);
            $out[] = "\t\trespond {$matcher}_deny 403";
        }
        if ($policy['default'] === 'block') {
            if ($policy['allow'] === []) {
                $out[] = "\t\trespond 403";
            } else {
                $out[] = "\t\t{$matcher}_notallowed not remote_ip " . implode(' ', $policy['allow']);
                $out[] = "\t\trespond {$matcher}_notallowed 403";
            }
        }
        $out[] = "\t}";
        return implode("\n", $out);
    }

    /**
     * 只替换受管区块；区块不存在时插入到站点 `route {` 之后。
     */
    public function replaceRegion(string $original, string $block): string
    {
        return $this->replaceNamedRegion($original, self::REGION_BEGIN, self::REGION_END, $block);
    }

    /**
     * 按标记替换受管区块；区块不存在时插入到站点 `route {` 之后。
     */
    private function replaceNamedRegion(string $original, string $begin, string $end, string $block): string
    {
        $pattern = '/^[ \t]*' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '[ \t]*\R?/ms';
        $region = $block === ''
            ? ''
            : $begin . "\n" . $block . "\n" . $end . "\n";
        if (preg_match($pattern, $original) === 1) {
            return (string)preg_replace($pattern, $region, $original, 1);
        }
        if ($block === '') {
            return $original;
        }
        $pos = strpos($original, 'route {');
        if ($pos === false) {
            throw new \RuntimeException('站点片段缺少 route { … }，无法插入发布规则区块');
        }
        $insertAt = $pos + strlen('route {') + 1;
        return substr($original, 0, $insertAt) . $region . substr($original, $insertAt);
    }

    /**
     * @param array<string,mixed> $entry
     * @param array{default:string,allow:list<string>,deny:list<string>} $policy
     */
    private function groupKey(array $entry, array $policy): string
    {
        $material = implode('|', [
            (string)($entry['id'] ?? ''),
            (string)($entry['path'] ?? ''),
            $policy['default'],
            implode(',', $policy['allow']),
            implode(',', $policy['deny']),
        ]);
        return substr(sha1($material), 0, 10);
    }

    /**
     * @param array<string,mixed> $entry
     */
    private function comment(array $entry): string
    {
        $id = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($entry['id'] ?? ''));
        $channel = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($entry['channel'] ?? ''));
        return trim($id . ' ' . $channel);
    }
}
