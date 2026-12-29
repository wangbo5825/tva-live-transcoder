<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 2026-12-28：默认发布静态根视图。
 *
 * 默认路径 + 默认发布根 + public 默认策略的自动频道不再逐个写入 Caddy 片段：
 * 由 Caddy 把缺省前缀按路径匹配固定映射到 <root>/var/state/publish-views（file_server，默认 public + 全局流 ACL），
 * 本类只维护视图目录中的频道符号链接（<prefix>/<channel_id> -> 输出目录）。
 * 新增/删除/启停默认频道只增删链接，不重写站点片段、不重启 FrankenPHP。
 * intranet/custom/手动/旧兼容入口仍作为例外走受管片段。
 */
final class PublishStaticViews
{
    public const DEFAULT_POLICY = 'public';

    /**
     * 视图根目录：<root>/var/state/publish-views。
     *
     * @param array<string,mixed> $config
     */
    public static function viewRoot(array $config): string
    {
        $root = rtrim((string)($config['paths']['root'] ?? ''), '/\\');
        return $root === '' ? '' : $root . '/var/state/publish-views';
    }

    /**
     * 规划：拆出静态视图入口与例外入口，并读取当前视图链接（用于回滚）。
     *
     * @param array<string,mixed> $config
     * @param array<string,mixed> $settings
     * @param list<array<string,mixed>> $entries
     * @param string|null $siteFile 可选：站点片段路径；片段缺少 `root * …` 时回退为例外映射，避免频道无处服务
     * @return array{exceptions:list<array<string,mixed>>,views:array<string,string>,previous:array<string,string>,view_root:string,prefix:string,policy:string}
     */
    public static function plan(array $config, array $settings, array $entries, ?string $siteFile = null): array
    {
        $resolved = PublishSettings::resolve($settings);
        $prefix = (string)$resolved['defaultPath'];
        $viewRoot = self::viewRoot($config);
        $views = [];
        $exceptions = [];
        $usable = $siteFile === null || self::siteSupportsStatic($siteFile);
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if ($usable && $viewRoot !== '' && self::eligible($config, $resolved, $entry)) {
                $id = (string)($entry['channel_id'] ?? '');
                $relPrefix = trim($prefix, '/');
                $rel = ($relPrefix !== '' ? $relPrefix . '/' : '') . $id;
                if (!isset($views[$rel])) {
                    $views[$rel] = rtrim((string)$entry['target'], '/\\');
                    continue;
                }
            }
            $exceptions[] = $entry;
        }
        if (!$usable) {
            $viewRoot = '';
        }
        return [
            'exceptions' => array_values($exceptions),
            'views' => $views,
            'previous' => $viewRoot === '' ? [] : self::scanLinks($viewRoot),
            'view_root' => $viewRoot,
            'prefix' => $prefix,
            'policy' => self::DEFAULT_POLICY,
        ];
    }

    /**
     * 应用视图（幂等、逐链接原子替换；失败恢复之前视图）。
     *
     * @param array{exceptions:list<array<string,mixed>>,views:array<string,string>,previous:array<string,string>,view_root:string,prefix:string,policy:string} $plan
     * @return array{total:int,created:int,removed:int,view_root:string,views:array<int,string>}
     */
    public static function apply(array $plan): array
    {
        $viewRoot = (string)($plan['view_root'] ?? '');
        $views = is_array($plan['views'] ?? null) ? $plan['views'] : [];
        $previous = is_array($plan['previous'] ?? null) ? $plan['previous'] : [];
        if ($viewRoot === '') {
            return ['total' => 0, 'created' => 0, 'removed' => 0, 'view_root' => '', 'views' => []];
        }
        try {
            $result = self::syncMap($viewRoot, $views);
        } catch (\Throwable $e) {
            // 视图失败不影响现有片段；尽量恢复到本次变更前的视图。
            try {
                self::syncMap($viewRoot, $previous);
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        return [
            'total' => count($views),
            'created' => $result['written'],
            'removed' => $result['removed'],
            'view_root' => $viewRoot,
            'views' => array_keys($views),
        ];
    }

    /**
     * 回滚到 plan 记录的旧视图。
     *
     * @param array{previous?:array<string,string>,view_root?:string} $plan
     */
    public static function restore(array $plan): void
    {
        $viewRoot = (string)($plan['view_root'] ?? '');
        if ($viewRoot === '') {
            return;
        }
        try {
            self::syncMap($viewRoot, is_array($plan['previous'] ?? null) ? $plan['previous'] : []);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * 站点片段是否支持静态默认根：必须存在站点级 `root * <dir>` 行；
     * 缺失时计划阶段回退全部入口到例外映射，不能先移除例外导致频道无处服务。
     */
    public static function siteSupportsStatic(string $siteFile): bool
    {
        if ($siteFile === '' || !is_file($siteFile)) {
            return false;
        }
        $content = (string)@file_get_contents($siteFile);
        return preg_match('/^\s*root\s+\*\s+\S+\s*$/m', $content) === 1;
    }

    /**
     * 默认静态根入口判定：仅自动入口（auto_publish=true）、默认前缀+默认根、明确 public 默认策略
     * （无自定义 allow/deny）、目标在允许根内；手动 public 与 access=inherit 保留为例外。
     *
     * @param array<string,mixed> $config
     * @param array<string,mixed> $settings 已 resolve
     * @param array<string,mixed> $entry
     */
    public static function eligible(array $config, array $settings, array $entry): bool
    {
        if (empty($entry['auto_publish'])) {
            return false;
        }
        if (empty($entry['mapping']) || strtolower((string)($entry['mode'] ?? '')) !== 'frampp-subpath') {
            return false;
        }
        if ((int)($entry['port'] ?? 0) !== 0) {
            return false;
        }
        if (strtolower(trim((string)($entry['access'] ?? ''))) !== 'public') {
            return false;
        }
        if (!empty($entry['allow']) || !empty($entry['deny'])) {
            return false;
        }
        $id = (string)($entry['channel_id'] ?? '');
        if (preg_match('/^[a-z0-9]{4,12}$/', $id) !== 1) {
            return false;
        }
        $prefix = (string)($settings['defaultPath'] ?? '/');
        $expectedPath = PublishSettings::basePath($prefix, $id);
        $path = rtrim((string)($entry['path'] ?? ''), '/');
        if ($path !== $expectedPath) {
            return false;
        }
        return self::targetAllowed($config, $settings, (string)($entry['target'] ?? ''));
    }

    /**
     * 目标目录字符串安全校验：绝对路径、无 ..、位于配置允许的默认发布根内；已存在时 realpath 不得越界。
     *
     * @param array<string,mixed> $config
     * @param array<string,mixed> $settings
     */
    private static function targetAllowed(array $config, array $settings, string $target): bool
    {
        $target = rtrim(trim($target), '/\\');
        if ($target === '' || preg_match('#^/#', $target) !== 1) {
            return false;
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $target) === 1) {
            return false;
        }
        $viewRoot = self::viewRoot($config);
        if ($viewRoot !== '' && \Streaming\Infrastructure\TmpfsManager::pathWithin($target, $viewRoot)) {
            return false;
        }
        $allowed = self::allowedRoots($config, $settings);
        $matched = null;
        foreach ($allowed as $base) {
            if ($base !== '' && $target !== $base && \Streaming\Infrastructure\TmpfsManager::pathWithin($target, $base)) {
                $matched = $base;
                break;
            }
        }
        if ($matched === null) {
            return false;
        }
        if (is_link($target) || file_exists($target)) {
            $realTarget = realpath($target);
            $realBase = realpath($matched) ?: $matched;
            if ($realTarget === false || $realTarget === $realBase
                || !\Streaming\Infrastructure\TmpfsManager::pathWithin($realTarget, $realBase)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 允许的目标根：root=auto 时为 media/hls 与探测到的 tmpfs serviceRoot；显式 root 时仅该根。
     *
     * @param array<string,mixed> $config
     * @param array<string,mixed> $settings
     * @return list<string>
     */
    private static function allowedRoots(array $config, array $settings): array
    {
        $root = (string)($settings['root'] ?? 'auto');
        if ($root !== 'auto') {
            return [rtrim($root, '/\\')];
        }
        $out = [];
        $media = rtrim((string)($config['paths']['media'] ?? ''), '/\\');
        if ($media !== '') {
            $out[] = $media . '/hls';
        }
        $storageConfig = ['storage' => is_array($config['storage'] ?? null) ? $config['storage'] : []];
        $detect = \Streaming\Infrastructure\TmpfsManager::detect($storageConfig);
        $serviceRoot = trim((string)($detect['serviceRoot'] ?? ''), '/');
        foreach ((array)($detect['mounts'] ?? []) as $mount) {
            if (!is_array($mount) || empty($mount['writable'])) {
                continue;
            }
            $base = rtrim((string)($mount['mount'] ?? ''), '/');
            if ($base !== '' && $serviceRoot !== '') {
                $out[] = $base . '/' . $serviceRoot;
            }
        }
        return array_values(array_unique(array_filter($out, static fn (string $p): bool => $p !== '')));
    }

    /**
     * 同步视图根到期望链接集合；遍历时不跟随符号链接，删除仅限我们管理的符号链接。
     *
     * @param array<string,string> $desired relPath => target
     * @return array{written:int,removed:int}
     */
    private static function syncMap(string $viewRoot, array $desired): array
    {
        if (is_link($viewRoot)) {
            throw new \RuntimeException('静态发布视图根不能是符号链接');
        }
        if (!is_dir($viewRoot) && !@mkdir($viewRoot, 0750, true) && !is_dir($viewRoot)) {
            throw new \RuntimeException('无法创建静态发布视图目录: ' . $viewRoot);
        }
        @chmod($viewRoot, 0750);
        $written = 0;
        // 先创建/替换期望链接（原子 rename），再清理不再需要的链接。
        foreach ($desired as $rel => $target) {
            $rel = trim((string)$rel, '/');
            if ($rel === '' || preg_match('#(^|/)\.\.(/|$)#', $rel) === 1) {
                continue;
            }
            $dest = $viewRoot . '/' . $rel;
            $existing = is_link($dest) ? readlink($dest) : null;
            if ($existing === $target) {
                continue;
            }
            if (file_exists($dest) && !is_link($dest)) {
                throw new \RuntimeException('静态发布视图目标已存在且不是链接: ' . $dest);
            }
            $parent = dirname($dest);
            self::ensureDir($viewRoot, $parent);
            $tmp = $parent . '/.tmp-link-' . bin2hex(random_bytes(4));
            if (!@symlink($target, $tmp)) {
                throw new \RuntimeException('无法创建静态发布视图链接: ' . $dest);
            }
            if (!@rename($tmp, $dest)) {
                @unlink($tmp);
                throw new \RuntimeException('无法替换静态发布视图链接: ' . $dest);
            }
            $written++;
        }
        $removed = 0;
        $current = self::scanLinks($viewRoot);
        foreach ($current as $rel => $oldTarget) {
            if (isset($desired[$rel])) {
                continue;
            }
            $path = $viewRoot . '/' . $rel;
            if (is_link($path) && @unlink($path)) {
                $removed++;
            }
        }
        self::pruneEmptyDirs($viewRoot);
        return ['written' => $written, 'removed' => $removed];
    }

    /**
     * 逐级确认父目录存在且都位于视图根内（拒绝符号链接目录）。
     */
    private static function ensureDir(string $viewRoot, string $dir): void
    {
        $rel = ltrim(substr($dir, strlen(rtrim($viewRoot, '/\\'))), '/\\');
        if ($rel === '') {
            return;
        }
        $probe = rtrim($viewRoot, '/\\');
        foreach (explode('/', $rel) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \RuntimeException('静态发布视图路径不合法');
            }
            $probe .= '/' . $segment;
            if (is_link($probe)) {
                throw new \RuntimeException('静态发布视图目录不能是符号链接: ' . $probe);
            }
            if (!is_dir($probe) && !@mkdir($probe, 0750) && !is_dir($probe)) {
                throw new \RuntimeException('无法创建静态发布视图目录: ' . $probe);
            }
            @chmod($probe, 0750);
        }
    }

    /**
     * 递归扫描视图根下的符号链接（不跟随链接），返回 相对路径 => 目标。
     *
     * @return array<string,string>
     */
    private static function scanLinks(string $viewRoot): array
    {
        $out = [];
        if (!is_dir($viewRoot) || is_link($viewRoot)) {
            return $out;
        }
        $walk = static function (string $dir, string $prefix) use (&$walk, &$out): void {
            $items = @scandir($dir);
            if (!is_array($items)) {
                return;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                $rel = $prefix === '' ? $item : $prefix . '/' . $item;
                if (is_link($path)) {
                    $target = @readlink($path);
                    if (is_string($target)) {
                        $out[$rel] = $target;
                    }
                    continue;
                }
                if (is_dir($path)) {
                    $walk($path, $rel);
                }
            }
        };
        $walk(rtrim($viewRoot, '/\\'), '');
        return $out;
    }

    /**
     * 清理视图根下的空目录（不含视图根自身）。
     */
    private static function pruneEmptyDirs(string $viewRoot): void
    {
        $walk = static function (string $dir, bool $isRoot) use (&$walk): bool {
            $items = @scandir($dir);
            if (!is_array($items)) {
                return false;
            }
            $empty = true;
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_link($path)) {
                    $empty = false;
                    continue;
                }
                if (is_dir($path)) {
                    if (!$walk($path, false)) {
                        $empty = false;
                    }
                    continue;
                }
                $empty = false;
            }
            if ($empty && !$isRoot) {
                return @rmdir($dir);
            }
            return $empty;
        };
        $walk(rtrim($viewRoot, '/\\'), true);
    }
}
