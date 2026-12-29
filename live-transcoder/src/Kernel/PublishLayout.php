<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 2026-12-25：发布服务路径探测。
 *
 * 兼容两类安装布局（未显式设置 TVA_* 环境变量时按实际安装探测）：
 * - 标准安装布局：/opt/frampp（install-site.sh 生成 <caddy-dir>/live-transcoder.caddy）；
 * - 旧/开发布局：<prefix>/../tva_run/frampp（片段 tva-transcoder.caddy）。
 *
 * 安全约束（QA 2026-12-25）：未显式指定时必须确认候选站点片段的 `root` 指向当前
 * 前缀的 public/（且端口一致），避免多前缀/隔离测试环境误把映射写到生产 /opt/frampp
 * 并重启生产站点。显式 TVA_* 环境变量始终优先，不做内容校验。
 */
final class PublishLayout
{
    /**
     * @param list<string>|null $standardCandidates 标准安装候选目录（默认 ['/opt/frampp']；测试可注入）
     * @return array{frampp_home:string,site_fragment:string,caddyfile:string,caddy_bin:string,frampp_bin:string}
     */
    public static function resolve(string $root, int $port = 0, ?array $standardCandidates = null): array
    {
        $root = rtrim($root, '/\\');
        $legacyHome = rtrim(dirname($root) . '/tva_run/frampp', '/\\');
        $envHome = self::env('TVA_FRAMPP_HOME');
        $envSite = self::env('TVA_CADDY_SITE');
        $candidates = $standardCandidates !== null && $standardCandidates !== []
            ? array_values($standardCandidates)
            : ['/opt/frampp', $legacyHome];

        if ($envHome !== '') {
            // 显式指定 frampp 主目录：原样使用，不做布局校验（安装/故障诊断场景）。
            $framppHome = rtrim($envHome, '/\\');
        } else {
            $framppHome = '';
            if ($envSite !== '') {
                // 仅显式指定站点片段时：归属哪个 frampp 由片段路径反推。
                $framppHome = self::homeForSite($envSite, $candidates) ?? $legacyHome;
            } else {
                foreach ($candidates as $candidate) {
                    $candidate = rtrim((string)$candidate, '/\\');
                    if (!is_dir($candidate)) {
                        continue;
                    }
                    $fragment = self::matchCandidate($candidate, $root, $port);
                    if ($fragment !== null) {
                        $framppHome = $candidate;
                        break;
                    }
                }
                // 两者都不存在/都不匹配当前前缀：回落旧布局（开发/测试前缀），
                // 不再默认写 /opt/frampp（避免误写其它实例的站点）。
                if ($framppHome === '') {
                    $framppHome = $legacyHome;
                }
            }
        }

        if ($envSite !== '') {
            $siteFragment = $envSite;
        } else {
            $siteFragment = self::matchCandidate($framppHome, $root, $port) ?? '';
            if ($siteFragment === '') {
                $legacyNaming = $framppHome === $legacyHome;
                $siteFragment = $framppHome . '/etc/caddy.d/'
                    . ($legacyNaming ? 'tva-transcoder.caddy' : 'live-transcoder.caddy');
            }
        }

        return [
            'frampp_home' => $framppHome,
            'site_fragment' => $siteFragment,
            'caddyfile' => self::env('TVA_CADDYFILE') ?: $framppHome . '/etc/Caddyfile',
            'caddy_bin' => self::env('TVA_CADDY_BIN') ?: $framppHome . '/modules/frankenphp/frankenphp',
            'frampp_bin' => self::env('TVA_FRAMPP_BIN') ?: $framppHome . '/bin/frampp',
        ];
    }

    /**
     * 读取实际生效的发布路径配置：显式配置/环境变量优先；旧 config/app.php 里
     * 写死的 tva_run 默认值在未显式配置时替换为探测结果（部署可不改受保护 config）。
     *
     * @param array<string,mixed> $config 应用配置
     * @param list<string>|null $standardCandidates
     * @return array{frampp_home:string,site_fragment:string,caddyfile:string,caddy_bin:string,frampp_bin:string,rules_dir:string,port:int}
     */
    public static function effectivePublish(array $config, ?array $standardCandidates = null): array
    {
        $root = rtrim((string)($config['paths']['root'] ?? ''), '/\\');
        $publish = is_array($config['publish'] ?? null) ? $config['publish'] : [];
        $legacyHome = rtrim(dirname($root) . '/tva_run/frampp', '/\\');
        $port = (int)($publish['port'] ?? 18100);
        $layout = self::resolve($root, $port, $standardCandidates);
        $legacyDefaults = [
            'frampp_home' => $legacyHome,
            'site_fragment' => $legacyHome . '/etc/caddy.d/tva-transcoder.caddy',
            'caddyfile' => $legacyHome . '/etc/Caddyfile',
            'caddy_bin' => $legacyHome . '/modules/frankenphp/frankenphp',
            'frampp_bin' => $legacyHome . '/bin/frampp',
        ];
        $effective = $layout;
        foreach ($legacyDefaults as $key => $legacyDefault) {
            $configured = trim((string)($publish[$key] ?? ''));
            // 旧 config/app.php 在未设 TVA_* 时写死的 tva_run 默认值视为“未显式配置”，
            // 改用当前探测结果（显式环境变量/TVA_* 已在 resolve 中优先）。
            $isLegacyDefault = $configured === '' || $configured === $legacyDefault;
            if (!$isLegacyDefault) {
                $effective[$key] = $configured;
            }
        }
        $effective['rules_dir'] = (string)($publish['rules_dir'] ?? ($root . '/var/state/caddy'));
        $effective['port'] = $port;
        return $effective;
    }

    /**
     * 在候选目录中找当前前缀匹配的站点片段；返回片段路径或 null。
     *
     * @param list<string> $candidates
     */
    private static function homeForSite(string $site, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $candidate = rtrim((string)$candidate, '/\\');
            if (str_starts_with($site, $candidate . '/')) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * 候选目录里存在且与本前缀（public 根/端口）匹配的站点片段；不匹配返回 null。
     *
     * @param list<string> $fragmentNames
     */
    private static function matchCandidate(string $home, string $root, int $port, array $fragmentNames = ['live-transcoder.caddy', 'tva-transcoder.caddy']): ?string
    {
        foreach ($fragmentNames as $fileName) {
            $candidate = $home . '/etc/caddy.d/' . $fileName;
            if (is_file($candidate) && self::fragmentMatches($candidate, $root, $port)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * 校验站点片段确实服务当前安装前缀（`root * <prefix>/public`）与端口。
     */
    public static function fragmentMatches(string $file, string $root, int $port = 0): bool
    {
        $content = @file_get_contents($file);
        if ($content === false || $content === '') {
            return false;
        }
        $public = rtrim($root, '/\\') . '/public';
        $rootPattern = '/^\s*root\s+\*\s+' . preg_quote($public, '/') . '\s*$/m';
        if (preg_match($rootPattern, $content) !== 1) {
            return false;
        }
        if ($port > 0 && preg_match('/http:\/\/:' . $port . '\s*\{/', $content) !== 1) {
            return false;
        }
        return true;
    }

    private static function env(string $key): string
    {
        $value = getenv($key);
        return is_string($value) ? trim($value) : '';
    }
}
