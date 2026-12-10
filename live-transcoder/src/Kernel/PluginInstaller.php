<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 插件包安装器：校验签名与文件清单后，原子安装到 plugins/<name>。
 *
 * 包格式（.tpkg = tar.gz）：
 *   manifest.json / manifest.sig / plugin.php / src/...
 * manifest.json 的 files 必须与包内文件完全一致（多一个少一个都拒绝）。
 */
final class PluginInstaller
{
    public const MAX_PKG_BYTES = 20971520;   // 20MB
    public const MAX_FILE_BYTES = 10485760;  // 单文件 10MB
    public const MAX_FILES = 1000;
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    private string $pluginsDir;

    public function __construct(
        private readonly string $root,
        private readonly ?PluginTrust $trust = null,
    ) {
        $this->pluginsDir = rtrim($root, '/\\') . '/plugins';
    }

    /**
     * @return array{ok:bool,name?:string,version?:string,code?:string,message?:string}
     */
    public function install(string $pkgPath): array
    {
        if (!is_file($pkgPath)) {
            return $this->fail('pkg_missing', '插件包不存在');
        }
        $size = (int)@filesize($pkgPath);
        if ($size <= 0 || $size > self::MAX_PKG_BYTES) {
            return $this->fail('pkg_size', '插件包大小超出限制');
        }
        [$entries, $listError] = $this->listEntries($pkgPath);
        if ($entries === null) {
            return $this->fail('pkg_invalid', $listError);
        }
        $manifestRaw = $entries['manifest.json']['content'] ?? null;
        $signature = $entries['manifest.sig']['content'] ?? null;
        if ($manifestRaw === null || $signature === null) {
            return $this->fail('manifest_missing', '插件包缺少清单或签名');
        }
        $trust = $this->trust ?? new PluginTrust();
        if (!$trust->verify($manifestRaw, $signature)) {
            return $this->fail('signature_invalid', '插件包签名无效');
        }
        $manifest = json_decode($manifestRaw, true);
        if (!is_array($manifest)) {
            return $this->fail('manifest_invalid', '插件包清单格式不正确');
        }
        $name = (string)($manifest['name'] ?? '');
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return $this->fail('name_invalid', '插件名称不合法');
        }
        $version = (string)($manifest['version'] ?? '');
        if (preg_match('/^[0-9][0-9A-Za-z.+-]*$/', $version) !== 1) {
            return $this->fail('version_invalid', '插件版本号不合法');
        }
        $apiVersion = (int)($manifest['apiVersion'] ?? 0);
        if ($apiVersion < 1 || $apiVersion > ExtensionRegistry::API_VERSION) {
            return $this->fail('api_incompatible', '插件接口版本与当前核心不兼容');
        }
        if (!$this->coreVersionMatches((string)($manifest['coreVersion'] ?? ''))) {
            return $this->fail('core_incompatible', '插件要求更高版本的核心');
        }
        $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : null;
        if ($files === null || $files === []) {
            return $this->fail('manifest_invalid', '插件包清单缺少文件列表');
        }
        $actual = [];
        foreach ($entries as $rel => $entry) {
            if ($entry['dir'] || $rel === 'manifest.json' || $rel === 'manifest.sig') {
                continue;
            }
            $actual[$rel] = true;
        }
        if (count($files) !== count($actual)) {
            return $this->fail('manifest_mismatch', '插件包文件与清单不一致');
        }
        foreach ($files as $rel => $hash) {
            $rel = (string)$rel;
            if (!isset($actual[$rel])) {
                return $this->fail('manifest_mismatch', '插件包文件与清单不一致');
            }
            if (!is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
                return $this->fail('manifest_invalid', '插件包清单中的摘要格式不正确');
            }
            if (!hash_equals($hash, hash('sha256', (string)($entries[$rel]['content'] ?? '')))) {
                return $this->fail('hash_mismatch', '插件包内容校验失败');
            }
        }
        if (!isset($actual['plugin.php'])) {
            return $this->fail('plugin_missing', '插件包缺少入口文件');
        }

        $staging = $this->pluginsDir . '/.staging-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        if (!@mkdir($staging, 0700, true) && !is_dir($staging)) {
            return $this->fail('install_failed', '无法创建插件安装目录');
        }
        try {
            foreach ($actual as $rel => $_) {
                $target = $staging . '/' . $rel;
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new \RuntimeException('mkdir');
                }
                if (@file_put_contents($target, (string)$entries[$rel]['content']) === false) {
                    throw new \RuntimeException('write');
                }
            }
            $meta = $this->loadMeta($staging . '/plugin.php');
            if ($meta === null || (string)($meta['name'] ?? '') !== $name) {
                return $this->fail('plugin_invalid', '插件入口与清单不一致');
            }
            if (!$this->moveIntoPlace($staging, $name)) {
                return $this->fail('install_failed', '插件安装失败，已保留原版本');
            }
        } catch (\Throwable $e) {
            $this->removeDir($staging);
            return $this->fail('install_failed', '插件安装失败');
        }
        return ['ok' => true, 'name' => $name, 'version' => $version];
    }

    /**
     * @return list<array{name:string,version:string,apiVersion:int,coreVersion:string}>
     */
    public function listPlugins(): array
    {
        $rows = [];
        foreach (glob($this->pluginsDir . '/*/plugin.php') ?: [] as $file) {
            $dir = basename(dirname($file));
            if (preg_match(self::NAME_PATTERN, $dir) !== 1) {
                continue;
            }
            $meta = $this->loadMeta($file);
            if ($meta === null) {
                continue;
            }
            $rows[] = [
                'name' => (string)($meta['name'] ?? $dir),
                'version' => (string)($meta['version'] ?? ''),
                'apiVersion' => (int)($meta['apiVersion'] ?? 0),
                'coreVersion' => (string)($meta['coreVersion'] ?? ''),
            ];
        }
        return $rows;
    }

    /**
     * @return array{ok:bool,message?:string}
     */
    public function remove(string $name): array
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return ['ok' => false, 'message' => '插件名称不合法'];
        }
        $dir = $this->pluginsDir . '/' . $name;
        if (!is_dir($dir)) {
            return ['ok' => false, 'message' => '插件不存在'];
        }
        $backup = $this->pluginsDir . '/.backup/' . $name . '-' . gmdate('Ymd-His');
        if (!@mkdir($backup, 0700, true) && !is_dir($backup)) {
            return ['ok' => false, 'message' => '卸载失败'];
        }
        if (!@rename($dir, $backup . '/' . $name)) {
            return ['ok' => false, 'message' => '卸载失败'];
        }
        return ['ok' => true, 'message' => '已卸载 ' . $name];
    }

    /**
     * 列出并读取包内条目（先做路径/符号链接/大小校验）。
     *
     * @return array{0: array<string, array{dir:bool,content:string}>|null, 1: string}
     */
    private function listEntries(string $pkgPath): array
    {
        // .tpkg 扩展名不被 PharData 识别：先复制为 .tar.gz 再读取。
        $open = tempnam(sys_get_temp_dir(), 'tpkg-') . '.tar.gz';
        if (!@copy($pkgPath, $open)) {
            return [null, '插件包读取失败'];
        }
        try {
            $entries = [];
            $count = 0;
            $total = 0;
            $phar = new \PharData($open);
            $prefix = 'phar://' . $open . '/';
            $iterator = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                $marker = strpos($path, '.tar.gz/');
                $rel = $marker !== false ? substr($path, $marker + 8) : $path;
                if ($rel === '' || str_starts_with($rel, '/') || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1) {
                    return [null, '插件包包含非法路径'];
                }
                if ($file->isLink()) {
                    return [null, '插件包不允许符号链接'];
                }
                if ($file->isDir()) {
                    $entries[$rel] = ['dir' => true, 'content' => ''];
                    continue;
                }
                if (!$file->isFile()) {
                    return [null, '插件包包含非法条目'];
                }
                $count++;
                if ($count > self::MAX_FILES) {
                    return [null, '插件包文件数量超出限制'];
                }
                $content = (string)@file_get_contents($file->getPathname());
                $len = strlen($content);
                if ($len > self::MAX_FILE_BYTES) {
                    return [null, '插件包单文件超出限制'];
                }
                $total += $len;
                if ($total > self::MAX_PKG_BYTES) {
                    return [null, '插件包解压后大小超出限制'];
                }
                $entries[$rel] = ['dir' => false, 'content' => $content];
            }
            return [$entries, ''];
        } catch (\Throwable $e) {
            return [null, '插件包格式不正确'];
        } finally {
            @unlink($open);
        }
    }
    private function moveIntoPlace(string $staging, string $name): bool
    {
        $target = $this->pluginsDir . '/' . $name;
        if (is_dir($target)) {
            $backupRoot = $this->pluginsDir . '/.backup';
            if (!is_dir($backupRoot) && !@mkdir($backupRoot, 0700, true) && !is_dir($backupRoot)) {
                return false;
            }
            $backup = $backupRoot . '/' . $name . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
            if (!@mkdir($backup, 0700, true)) {
                return false;
            }
            if (!@rename($target, $backup . '/' . $name)) {
                return false;
            }
        }
        if (!@rename($staging, $target)) {
            return false;
        }
        return true;
    }

    /** @return array<string,mixed>|null */
    private function loadMeta(string $pluginFile): ?array
    {
        if (!is_file($pluginFile)) {
            return null;
        }
        try {
            $meta = require $pluginFile;
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($meta) ? $meta : null;
    }

    private function coreVersionMatches(string $constraint): bool
    {
        $version = trim((string)@file_get_contents($this->root . '/VERSION'));
        if ($version === '' || trim($constraint) === '') {
            return true;
        }
        if (preg_match('/^>=\s*([0-9][0-9A-Za-z.\-]*)$/', trim($constraint), $m) === 1) {
            return version_compare($version, $m[1], '>=');
        }
        return true;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** @return array{ok:false,code:string,message:string} */
    private function fail(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
