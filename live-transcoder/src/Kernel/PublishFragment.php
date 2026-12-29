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
    public const REGION_PROTO_BEGIN = '# BEGIN tva-publish-protocol';
    public const REGION_PROTO_END = '# END tva-publish-protocol';
    public const REGION_TLS_BEGIN = '# BEGIN tva-publish-tls';
    public const REGION_TLS_END = '# END tva-publish-tls';
    public const REGION_STATIC_BEGIN = '# BEGIN tva-publish-static';
    public const REGION_STATIC_END = '# END tva-publish-static';
    public const REGION_ADMIN_BEGIN = '# BEGIN tva-publish-admin-acl';
    public const REGION_ADMIN_END = '# END tva-publish-admin-acl';
    public const REGION_STREAM_ACL_BEGIN = '# BEGIN tva-publish-stream-acl';
    public const REGION_STREAM_ACL_END = '# END tva-publish-stream-acl';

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
     * @param array<string,mixed>|null $publishSettings 服务访问设置（协议/TLS）；传入时同时渲染协议限制与 HTTPS 站点块
     * @return array{content:string,rules:array<string,string>,groups:list<array<string,mixed>>,maps:list<array<string,mixed>>,mode:string}
     */
    public function render(array $entries, string $mode = self::MODE_ACCESS_FILTER, ?array $publishSettings = null, ?string $staticViewRoot = null): array
    {
        if (!in_array($mode, [self::MODE_ACCESS_FILTER, self::MODE_REMOTE_IP], true)) {
            throw new \InvalidArgumentException('未知的发布规则渲染方式: ' . $mode);
        }
        $mapBlocks = [];
        $rules = [];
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
        }
        $httpAccess = $this->buildAccessBlocks($entries, $mode, 'tva_access_', '@tvaacc_', $rules);
        $blocks = $httpAccess['blocks'];
        $groups = $httpAccess['groups'];

        $original = is_file($this->siteFile) ? (string)file_get_contents($this->siteFile) : '';
        if ($publishSettings !== null) {
            // 旧片段尾部的 HTTPS 克隆含重复的受管区块标记；先整体剥离，稍后由本次渲染重新克隆，
            // 避免清空 ACL / 退出静态视图时把旧克隆里的区块误当作当前 HTTP 站点内容保留。
            $original = $this->stripTrailingRegion($original, self::REGION_TLS_BEGIN, self::REGION_TLS_END);
        }
        $staticBlock = '';
        $publicRoot = null;
        $adminBlock = '';
        $streamAclBlock = '';
        if ($publishSettings !== null) {
            $streamAclBlock = $this->renderExceptionAclRegion($entries, $publishSettings, $mode, 'tva_access_', $rules);
            $adminBlock = $this->renderAdminAclRegion($publishSettings, $mode, 'tva_access_', $rules);
            if ($staticViewRoot !== null && $staticViewRoot !== ''
                && preg_match('/^\s*root\s+\*\s+(\S+)\s*$/m', $original, $rootMatch) === 1) {
                $publicRoot = (string)$rootMatch[1];
                $staticBlock = $this->renderStaticRegion(
                    $staticViewRoot,
                    $publicRoot,
                    $publishSettings,
                    $mode,
                    'tva_access_',
                    $rules,
                    true
                );
            }
        }
        // 缺失区块按调用顺序依次插到 route 最前；最终顺序：
        // 流 ACL → 访问控制（含单条目例外）→ 协议 → 映射 → 静态默认根 → 管理 ACL → 原 app 处理。
        // 例外入口的访问策略必须先于协议块执行，保证被拒绝来源直接 403 而不是先收到 308。
        // 传入发布设置时，即使新渲染为空也必须重写受管区块（空区块即移除），
        // 否则清空管理/流 ACL 或退出静态视图后旧区块会残留在片段中继续生效。
        $content = $publishSettings !== null
            ? $this->replaceNamedRegion($original, self::REGION_ADMIN_BEGIN, self::REGION_ADMIN_END, $adminBlock)
            : $original;
        $content = $publishSettings !== null
            ? $this->replaceNamedRegion($content, self::REGION_STATIC_BEGIN, self::REGION_STATIC_END, $staticBlock)
            : $content;
        $content = $this->replaceNamedRegion($content, self::REGION_MAP_BEGIN, self::REGION_MAP_END, implode("\n", $mapBlocks));
        if ($publishSettings !== null) {
            $protocol = $this->renderProtocolBlock($entries, $publishSettings);
            $content = $this->replaceNamedRegion($content, self::REGION_PROTO_BEGIN, self::REGION_PROTO_END, $protocol);
        }
        $content = $this->replaceNamedRegion($content, self::REGION_BEGIN, self::REGION_END, implode("\n", $blocks));
        $tlsGroups = [];
        if ($publishSettings !== null) {
            $content = $this->replaceNamedRegion($content, self::REGION_STREAM_ACL_BEGIN, self::REGION_STREAM_ACL_END, $streamAclBlock);
            // 旧片段可能已有区块但顺序不同，统一整理为固定顺序后再克隆。
            $content = $this->arrangeManagedRegions($content);
            // 18443 与 18100 提供同一完整站点（管理界面/API/静态资源/流）；克隆 HTTP 站点并加 TLS 与独立实例名。
            $tlsSite = $this->renderHttpsSiteFromHttp($content, $entries, $mode, $publishSettings, $staticViewRoot, $rules);
            $content = $this->replaceTrailingRegion($content, self::REGION_TLS_BEGIN, self::REGION_TLS_END, $tlsSite);
        }
        return [
            'content' => $content,
            'rules' => $rules,
            'groups' => $groups,
            'maps' => $maps,
            'mode' => $mode,
            'tls_groups' => $tlsGroups,
        ];
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param array<string,string> $rules
     * @return array{blocks:list<string>,groups:list<array<string,mixed>>}
     */
    private function buildAccessBlocks(array $entries, string $mode, string $instancePrefix, string $matcherPrefix, array &$rules): array
    {
        $blocks = [];
        $groups = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $paths = $this->entryPaths($entry);
            if ($paths === []) {
                continue;
            }
            $policy = $this->policy($entry);
            $key = $this->groupKey($entry, $policy);
            $matcher = $matcherPrefix . $key;
            $ruleFile = rtrim($this->rulesDir, '/\\') . '/tva-access-' . $key . '.rules';
            if ($mode === self::MODE_ACCESS_FILTER) {
                $rules[$ruleFile] = $this->renderRules($policy);
                $blocks[] = $this->renderAccessFilterBlock($entry, $matcher, $ruleFile, $policy['default'], $instancePrefix);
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
        return ['blocks' => $blocks, 'groups' => $groups];
    }

    /**
     * HTTP 站点的协议策略区块：redirect 返回 308，https_only 返回 403；allow 不输出。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed> $settings
     */
    private function renderProtocolBlock(array $entries, array $settings): string
    {
        // 新口径流协议：https = HTTP 流跳转 HTTPS；both/http 不限制（http-only 在 HTTPS 站点拒绝流）。
        if ((string)($settings['protocol'] ?? 'both') !== 'https') {
            return '';
        }
        $paths = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach ($this->entryPaths($entry) as $path) {
                $paths[$path] = true;
            }
        }
        if ($paths === []) {
            return '';
        }
        return "\t@tva_proto_http path " . implode(' ', array_keys($paths))
            . "\n\tredir @tva_proto_http https://{host}:18443{uri} 308";
    }

    /**
     * 从已渲染的 HTTP 站点克隆出 18443 HTTPS 完整站点（同管理面/流/静态根），替换访问实例名/匹配器名避免冲突。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed> $settings
     * @param array<string,string> $rules
     */
    private function renderHttpsSiteFromHttp(
        string $httpContent,
        array $entries,
        string $mode,
        array $settings,
        ?string $staticViewRoot,
        array &$rules,
    ): string {
        $cert = trim((string)($settings['_tls_cert'] ?? ''));
        $key = trim((string)($settings['_tls_key'] ?? ''));
        if ($cert === '' || $key === '') {
            return '';
        }
        if (preg_match('/^[ \t]*http:\/\/[^\s{]+\s*\{/m', $httpContent, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return '';
        }
        $start = (int)$m[0][1];
        $bracePos = strpos($httpContent, '{', $start);
        if ($bracePos === false) {
            return '';
        }
        $depth = 0;
        $end = null;
        $len = strlen($httpContent);
        for ($i = $bracePos; $i < $len; $i++) {
            $ch = $httpContent[$i];
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $i + 1;
                    break;
                }
            }
        }
        if ($end === null) {
            return '';
        }
        $block = substr($httpContent, $start, $end - $start);
        $block = preg_replace('/^([ \t]*)http:\/\/[^\s{]+\s*\{/m', '$1https://:18443 {', $block, 1);
        $nl = strpos($block, "\n");
        if ($nl === false) {
            return '';
        }
        $block = substr($block, 0, $nl + 1) . "\ttls {$cert} {$key}\n" . substr($block, $nl + 1);
        if ($staticViewRoot !== null && $staticViewRoot !== ''
            && preg_match('/^\s*root\s+\*\s+(\S+)\s*$/m', $block, $rm) === 1) {
            $httpsStatic = $this->renderStaticRegion(
                $staticViewRoot,
                (string)$rm[1],
                $settings,
                $mode,
                'tva_access_',
                $rules,
                true,
                true,
                true
            );
            $block = $this->replaceNamedRegion($block, self::REGION_STATIC_BEGIN, self::REGION_STATIC_END, $httpsStatic);
        }
        $httpsProto = '';
        if ((string)($settings['protocol'] ?? 'both') === 'http') {
            $paths = [];
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                foreach ($this->entryPaths($entry) as $path) {
                    $paths[$path] = true;
                }
            }
            if ($paths !== []) {
                $httpsProto = "\t@tva_proto_https path " . implode(' ', array_keys($paths))
                    . "\n\trespond @tva_proto_https 403";
            }
        }
        // HTTPS 克隆的协议块必须位于例外访问控制之后（ACL 先返回 403，不先给 308/协议回应）。
        $block = $this->replaceNamedRegionAfter($block, self::REGION_END, self::REGION_PROTO_BEGIN, self::REGION_PROTO_END, $httpsProto);
        // 同进程内 access_filter 实例名与命名 matcher 必须唯一。
        $block = str_replace(
            ['name tva_access_', '@tvaacc_', '@tva_static_', '@tva_acl_'],
            ['name tva_tls_', '@tvaacc_tls_', '@tva_static_tls_', '@tva_acl_tls_'],
            $block
        );
        return self::REGION_TLS_BEGIN . "\n" . $block . "\n" . self::REGION_TLS_END;
    }
    /**
     * 历史方法：12-28 旧版 HTTPS 独立端口站点块（同映射与访问策略，TLS 由推导模式决定）。
     * 新口径已由 renderHttpsSiteFromHttp() 克隆完整 HTTP 站点替代；此方法保留但不再被生产调用。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed> $settings
     * @param array<string,string> $rules
     * @param list<array<string,mixed>> $tlsGroups
     */
    private function renderTlsSite(array $entries, string $mode, array $settings, array &$rules, array &$tlsGroups, ?string $staticViewRoot = null): string
    {
        $tls = is_array($settings['tls'] ?? null) ? $settings['tls'] : PublishTls::defaults();
        $tlsMode = strtolower(trim((string)($tls['mode'] ?? 'internal')));
        $port = (int)($tls['https_port'] ?? 0);
        $portOk = ($tlsMode === 'acme' && $port === 443) || ($port >= 1024 && $port <= 65535);
        if (!$portOk || !in_array($tlsMode, ['internal', 'file', 'acme'], true)) {
            return '';
        }
        if ($tlsMode === 'acme' && ((string)($tls['domain'] ?? '') === '' || $port !== 443)) {
            return '';
        }
        if ($tlsMode === 'file' && ((string)($tls['cert'] ?? '') === '' || (string)($tls['key'] ?? '') === '')) {
            return '';
        }
        $internalCertNote = '';
        $tlsCert = trim((string)($tls['cert'] ?? ''));
        $tlsKey = trim((string)($tls['key'] ?? ''));
        if ($tlsMode === 'acme') {
            $address = 'https://' . trim((string)$tls['domain']) . ':443';
            $tlsLine = 'tls ' . trim((string)$tls['email']);
        } elseif ($tlsMode === 'file') {
            $address = 'https://:' . $port;
            $tlsLine = 'tls ' . $tlsCert . ' ' . $tlsKey;
        } else {
            $address = 'https://:' . $port;
            if ($tlsCert !== '' && $tlsKey !== '') {
                // 内部模式：使用本地生成的自签 SAN 证书（等价替代 tls internal；无主机名 catch-all 无法签发 leaf）。
                $tlsLine = 'tls ' . $tlsCert . ' ' . $tlsKey;
                $internalCertNote = "\t# 内部证书（本地生成的自签 SAN 证书；替代 tls internal 以支持无主机名 catch-all 握手）\n";
            } else {
                $tlsLine = 'tls internal';
            }
        }
        $mapBlocks = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $map = $this->mapping($entry);
            if ($map !== null) {
                $mapBlocks[] = $this->renderMapBlock($entry, $map);
            }
        }
        $tlsAccess = $this->buildAccessBlocks($entries, $mode, 'tva_tls_', '@tvaacc_', $rules);
        $tlsGroups = $tlsAccess['groups'];
        // 访问控制必须在映射之前：handle_path/file_server 是终止型处理器，放在后面会让 403 分支永远不可达。
        $body = implode("\n", array_merge($tlsAccess['blocks'], $mapBlocks));
        if ($staticViewRoot !== null && $staticViewRoot !== '') {
            $staticBlock = $this->renderStaticRegion($staticViewRoot, null, $settings, $mode, 'tva_tls_', $rules, false, false);
            if ($staticBlock !== '') {
                $body .= ($body !== '' ? "\n" : '') . $staticBlock;
            }
        }
        $indented = $body !== '' ? (string)preg_replace('/^/m', "\t", $body) . "\n" : '';
        $out = self::REGION_TLS_BEGIN . "\n"
            . $address . " {\n"
            . "\t# 由 live-transcoder 控制面生成（HTTPS 流站：同映射/访问策略；不含管理面）\n"
            . $internalCertNote
            . "\t" . $tlsLine . "\n"
            . "\theader -Server -X-Powered-By\n";
        if (!empty($tls['hsts'])) {
            $out .= "\theader Strict-Transport-Security \"max-age=31536000\"\n";
        }
        $out .= "\troute {\n" . $indented . "\t\trespond 404\n\t}\n}\n" . self::REGION_TLS_END;
        return $out;
    }

    /**
     * 2026-12-28：默认发布静态根区域。
     *
     * Caddy root 的作用域会持续影响后续处理器，不能在主 route 顶层切换 root；
     * 这里用“路径正则匹配的嵌套 route”承载 root+file_server，未匹配时原 app root 不受影响。
     * 全局流 ACL 使用 Caddy 原生 remote_ip 匹配（回环通过 not remote_ip 豁免 deny）。
     *
     * @param array<string,mixed> $settings
     * @param array<string,string> $rules
     */
    private function renderStaticRegion(
        string $viewRoot,
        ?string $publicRoot,
        array $settings,
        string $mode,
        string $instancePrefix,
        array &$rules,
        bool $restoreRoot,
        bool $applyProtocol = true,
        bool $httpsScheme = false,
    ): string {
        $viewRoot = rtrim($viewRoot, '/\\');
        if ($viewRoot === '') {
            return '';
        }
        $prefix = (string)($settings['defaultPath'] ?? '/');
        // 精确排除应用路由（不能写 /api*，否则合法频道 id=api1 会被误排除/绕过 ACL）。
        $reserved = '/admin /admin/* /api /api/* /assets /assets/* /legacy /legacy/* '
            . '/login /login/* /logout /signin /account /account/* /channels /channels/* '
            . '/system /system/* /monitor /profiles /services /plugins /plugins/* /';
        $regex = $prefix === '/'
            ? '^/[a-z0-9]+(/|$)'
            : '^' . rtrim($prefix, '/') . '/[a-z0-9]+(/|$)';
        $conditions = "\t\tpath_regexp {$regex}\n"
            . "\t\tnot path {$reserved}\n";
        $out = "\t@tva_static_files {\n" . $conditions . "\t}\n";
        // 访问控制优先于协议跳转/拒绝：不允许的来源直接 403，不泄露重定向。
        $acl = $this->effectiveAcl(is_array($settings['access']['stream'] ?? null) ? $settings['access']['stream'] : []);
        $out .= $this->renderAclForMatcher('@tva_static_files', $conditions, $acl);
        if ($applyProtocol) {
            $protocol = (string)($settings['protocol'] ?? 'both');
            if (!$httpsScheme && $protocol === 'https') {
                $out .= "\tredir @tva_static_files https://{host}:18443{uri} 308\n";
            } elseif ($httpsScheme && $protocol === 'http') {
                $out .= "\trespond @tva_static_files 403\n";
            }
        }
        $out .= "\troute @tva_static_files {\n"
            . "\t\troot * {$viewRoot}\n"
            . "\t\tfile_server\n"
            . "\t\trespond 404\n"
            . "\t}\n";
        return $out;
    }

    /**
     * 全局流/管理 ACL 有效规则：deny 优先；allow 为空=默认允许；回环豁免由 Caddy not remote_ip 实现，不删除 deny 规则。
     *
     * @param array<string,mixed> $pair
     * @return array{default:string,allow:list<string>,deny:list<string>}
     */
    private function effectiveAcl(array $pair): array
    {
        $allow = self::normalizeAclList($pair['allow'] ?? []);
        $deny = self::normalizeAclList($pair['deny'] ?? []);
        if ($allow === []) {
            return ['default' => 'allow', 'allow' => [], 'deny' => $deny];
        }
        foreach (['127.0.0.0/8', '::1/128'] as $loop) {
            if (!in_array($loop, $allow, true)) {
                $allow[] = $loop;
            }
        }
        return ['default' => 'block', 'allow' => array_values(array_unique($allow)), 'deny' => $deny];
    }

    /** @return list<string> */
    private static function normalizeAclList(mixed $value): array
    {
        $out = [];
        foreach (\Streaming\Kernel\AccessRule::normalizeList($value) as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * 为给定条件渲染全局 ACL 守卫（Caddy 原生 remote_ip 匹配，不依赖 access_filter 模块）。
     *
     * @param string $matcher 基础 matcher 名（如 @tva_static_files），用于生成 _deny/_notallow 守卫名
     * @param string $conditions 以两个 tab 缩进的条件行（含 path/path_regexp/not path）
     * @param array{default:string,allow:list<string>,deny:list<string>} $acl
     */
    private function renderAclForMatcher(string $matcher, string $conditions, array $acl): string
    {
        $out = '';
        if ($acl['deny'] !== []) {
            $gname = $matcher . '_deny';
            $out .= "\t{$gname} {\n" . $conditions
                . "\t\tremote_ip " . implode(' ', $acl['deny']) . "\n"
                . "\t\tnot remote_ip 127.0.0.0/8 ::1/128\n"
                . "\t}\n"
                . "\trespond {$gname} 403\n";
        }
        if ($acl['allow'] !== []) {
            $gname = $matcher . '_notallow';
            $out .= "\t{$gname} {\n" . $conditions
                . "\t\tnot remote_ip " . implode(' ', $acl['allow']) . "\n"
                . "\t}\n"
                . "\trespond {$gname} 403\n";
        }
        return $out;
    }

    /**
     * 例外流路径的全局流 ACL 区块。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed> $settings
     * @param array<string,string> $rules
     */
    private function renderExceptionAclRegion(array $entries, array $settings, string $mode, string $instancePrefix, array &$rules): string
    {
        $stream = is_array($settings['access']['stream'] ?? null) ? $settings['access']['stream'] : [];
        $acl = $this->effectiveAcl($stream);
        if ($acl['allow'] === [] && $acl['deny'] === []) {
            return '';
        }
        $paths = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach ($this->entryPaths($entry) as $path) {
                $paths[$path] = true;
            }
        }
        if ($paths === []) {
            return '';
        }
        $conditions = "\t\tpath " . implode(' ', array_keys($paths)) . "\n";
        return $this->renderAclForMatcher('@tva_acl_stream', $conditions, $acl);
    }

    /**
     * 管理面/API ACL 区块（/admin、/api、登录等；精确路径，豁免两种 health 探活路径）。
     *
     * @param array<string,mixed> $settings
     * @param array<string,string> $rules
     */
    private function renderAdminAclRegion(array $settings, string $mode, string $instancePrefix, array &$rules): string
    {
        $admin = is_array($settings['access']['admin'] ?? null) ? $settings['access']['admin'] : [];
        $acl = $this->effectiveAcl($admin);
        if ($acl['allow'] === [] && $acl['deny'] === []) {
            return '';
        }
        $conditions = "\t\tpath /admin /admin/* /api /api/* /login /login/* /logout /signin /account /account/* /legacy /legacy/*\n"
            . "\t\tnot path /api/v1/health /api/v1/health/* /admin/api/v1/health /admin/api/v1/health/*\n";
        return $this->renderAclForMatcher('@tva_acl_admin', $conditions, $acl);
    }
    /**
     * 移除位于文件末尾的受管区块（用于重新生成 HTTPS 克隆站点前清掉旧副本）。
     */
    private function stripTrailingRegion(string $original, string $begin, string $end): string
    {
        $pattern = '/^[ \t]*' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '[ \t]*\R?/ms';
        return (string)preg_replace($pattern, '', $original, 1);
    }

    /**
     * 仅替换/追加位于文件末尾的受管区块（用于 HTTPS 站点块）。
     */
    private function replaceTrailingRegion(string $original, string $begin, string $end, string $block): string
    {
        $pattern = '/^[ \t]*' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '[ \t]*\R?/ms';
        $region = $block === '' ? '' : rtrim($block) . "\n";
        if (preg_match($pattern, $original) === 1) {
            return (string)preg_replace($pattern, $region, $original, 1);
        }
        if ($region === '') {
            return $original;
        }
        return rtrim($original) . (trim($original) === '' ? '' : "\n\n") . $region;
    }

    /**
     * T4-87/W90：专用流端口站点片段（只提供流映射，无管理界面/API，/admin* 返回 404）。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed>|null $publishSettings 传入时应用协议策略（专流端口同样 HTTP 308/403）
     * @return array{content:string,rules:array<string,string>,groups:list<array<string,mixed>>,maps:list<array<string,mixed>>,mode:string}
     */
    public function renderDedicated(array $entries, int $port, string $mode = self::MODE_ACCESS_FILTER, ?array $publishSettings = null, ?string $staticViewRoot = null): array
    {
        if ($port < 1024 || $port > 65535) {
            throw new \InvalidArgumentException('专用流端口需在 1024-65535');
        }
        if (!in_array($mode, [self::MODE_ACCESS_FILTER, self::MODE_REMOTE_IP], true)) {
            throw new \InvalidArgumentException('未知的发布规则渲染方式: ' . $mode);
        }
        $mapBlocks = [];
        $rules = [];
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
        }
        $access = $this->buildAccessBlocks($entries, $mode, 'tva_stream_', '@tvaacc_', $rules);
        $blocks = $access['blocks'];
        $groups = $access['groups'];
        $protocol = $publishSettings !== null ? $this->renderProtocolBlock($entries, $publishSettings) : '';
        $body = '';
        // 顺序：访问控制 → 协议策略 → 映射（映射为终止型，必须最后）；例外拒绝优先返回 403。
        if ($blocks !== []) {
            $body .= implode("\n", $blocks);
        }
        if ($protocol !== '') {
            $body .= ($body !== '' ? "\n" : '') . $protocol;
        }
        if ($mapBlocks !== []) {
            $body .= ($body !== '' ? "\n" : '') . implode("\n", $mapBlocks);
        }
        if ($publishSettings !== null && $staticViewRoot !== null && $staticViewRoot !== '') {
            $staticBlock = $this->renderStaticRegion($staticViewRoot, null, $publishSettings, $mode, 'tva_stream_', $rules, false, true);
            if ($staticBlock !== '') {
                $body .= ($body !== '' ? "\n" : '') . $staticBlock;
            }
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
     * （master.m3u8 -> playlist.m3u8）是发布入口必须支持的，即使目标尚未落盘（悬空）也必须放行。
     * 兼容别名只允许单段相对文件名目标；绝对路径、..、反斜杠、多段路径、链接链与目录外目标一律拒绝。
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
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (!is_link($path)) {
                continue;
            }
            if (!self::symlinkStaysInside($realDir, $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 判断输出目录内的符号链接是否安全：HLS 兼容别名只允许**单段相对文件名**目标。
     *
     * 目标必须匹配 ^[A-Za-z0-9._-]+$ 且不含 `..`（拒绝 `/`、`\`、绝对路径、盘符、UNC、多段路径与目录自身），
     * 避免 POSIX 对反斜杠目录名/中间 symlink+`..` 的解析差异造成越界；目标尚未落盘（悬空）时放行，
     * 但若目标/链接 realpath 落在目录外、目标是目录、或链接自指则拒绝。
     */
    private static function symlinkStaysInside(string $realDir, string $linkPath): bool
    {
        $target = @readlink($linkPath);
        if (!is_string($target) || $target === '' || str_contains($target, "\0")) {
            return false;
        }
        // 仅允许单段相对文件名：不含路径分隔符/反斜杠/盘符，且拒绝 .、.. 与任何 .. 子串。
        if ($target === '.' || $target === '..' || str_contains($target, '..')
            || preg_match('/^[A-Za-z0-9._-]+$/', $target) !== 1) {
            return false;
        }
        if ($target === basename($linkPath)) {
            return false; // 自指链接
        }
        $dir = rtrim($realDir, '/\\');
        $prefix = $dir . '/';
        $targetPath = $dir . '/' . $target;
        if (is_link($targetPath)) {
            // 目标本身是链接时，必须解析到目录内；悬空或外部目标拒绝。
            $resolvedTarget = realpath($targetPath);
            if ($resolvedTarget === false || !str_starts_with($resolvedTarget . '/', $prefix)) {
                return false;
            }
        }
        $resolved = realpath($linkPath);
        if ($resolved !== false) {
            if (!str_starts_with($resolved . '/', $prefix)) {
                return false;
            }
            if (is_dir($resolved)) {
                return false; // 别名目标必须是文件（或尚未创建），不能是目录
            }
        }
        return true;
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
     * 把路由级受管区块整理为固定顺序：流 ACL → 访问控制 → 协议 → 映射 → 静态根 → 管理 ACL。
     * 兼容旧片段已有区块但顺序不符合新口径的迁移（访问控制必须早于协议/跳转）。
     */
    private function arrangeManagedRegions(string $content): string
    {
        $regions = [
            [self::REGION_STREAM_ACL_BEGIN, self::REGION_STREAM_ACL_END],
            [self::REGION_BEGIN, self::REGION_END],
            [self::REGION_PROTO_BEGIN, self::REGION_PROTO_END],
            [self::REGION_MAP_BEGIN, self::REGION_MAP_END],
            [self::REGION_STATIC_BEGIN, self::REGION_STATIC_END],
            [self::REGION_ADMIN_BEGIN, self::REGION_ADMIN_END],
        ];
        $blocks = [];
        foreach ($regions as [$begin, $end]) {
            $pattern = '/^[ \t]*' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '[ \t]*\R?/ms';
            if (preg_match($pattern, $content) === 1) {
                if (preg_match($pattern, $content, $match) === 1) {
                    $blocks[] = rtrim((string)$match[0]);
                }
                $content = (string)preg_replace($pattern, '', $content, 1);
            }
        }
        if ($blocks === []) {
            return $content;
        }
        $pos = strpos($content, 'route {');
        if ($pos === false) {
            return $content;
        }
        $insertAt = $pos + strlen('route {') + 1;
        return substr($content, 0, $insertAt) . implode("\n", $blocks) . "\n" . substr($content, $insertAt);
    }

    /**
     * 替换受管区块；不存在且 block 非空时优先插入到指定锚点区块之后，避免插到 route 最前破坏顺序。
     */
    private function replaceNamedRegionAfter(string $original, string $anchorEnd, string $begin, string $end, string $block): string
    {
        $pattern = '/^[ \t]*' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '[ \t]*\R?/ms';
        if (preg_match($pattern, $original) === 1) {
            $region = $block === '' ? '' : $begin . "\n" . rtrim($block) . "\n" . $end . "\n";
            return (string)preg_replace($pattern, $region, $original, 1);
        }
        if ($block === '') {
            return $original;
        }
        $anchorPattern = '/^[ \t]*' . preg_quote($anchorEnd, '/') . '[ \t]*\R?/m';
        if (preg_match($anchorPattern, $original, $anchorMatch, PREG_OFFSET_CAPTURE) === 1) {
            $insertAt = (int)$anchorMatch[0][1] + strlen((string)$anchorMatch[0][0]);
            $region = $begin . "\n" . rtrim($block) . "\n" . $end . "\n";
            return substr($original, 0, $insertAt) . $region . substr($original, $insertAt);
        }
        return $this->replaceNamedRegion($original, $begin, $end, $block);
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
