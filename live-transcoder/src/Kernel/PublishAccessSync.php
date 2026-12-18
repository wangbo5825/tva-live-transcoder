<?php

declare(strict_types=1);

namespace Streaming\Kernel;

final class PublishAccessException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 500,
    ) {
        parent::__construct($message);
    }
}

/**
 * 发布规则/站点片段的落地流程（T2-22）。
 *
 * apply 顺序（任何一步失败都恢复旧片段与旧规则，并尝试把旧配置重新生效）：
 *   备份 → 原子写片段+规则 → `frankenphp validate` → 重启 frankenphp → 等站点起来 → 自测访问策略
 *
 * 说明：frampp 0.8.0 的 `frankenphp reload` 在 access_filter 实例重名时会 400
 * （旧实例仍在注册表里），能力探针实测只有 `bin/frampp restart frankenphp` 能真正生效，
 * 所以默认用 restart 作为「重载」。两条命令都可配。
 */
final class PublishAccessSync
{
    /** @var \Closure(list<string>):array{exit:int,out:string,err:string} */
    private readonly \Closure $run;
    /** @var \Closure(string):array{status:int,body:string} */
    private readonly \Closure $http;
    /** @var \Closure(int):void */
    private readonly \Closure $sleep;

    private readonly string $siteFile;
    private readonly string $streamSiteFile;
    private readonly string $rulesDir;
    private readonly string $caddyfile;
    private readonly string $caddyBin;
    private readonly string $framppBin;
    private readonly int $port;

    /**
     * @param array<string,mixed> $config 应用配置（读取可选的 publish.* 覆盖项）
     */
    public function __construct(
        array $config,
        ?\Closure $run = null,
        ?\Closure $http = null,
        ?\Closure $sleep = null,
    ) {
        $root = rtrim((string)($config['paths']['root'] ?? ''), '/\\');
        $repo = dirname($root);
        $publish = is_array($config['publish'] ?? null) ? $config['publish'] : [];
        $framppHome = (string)($publish['frampp_home'] ?? ($repo . '/tva_run/frampp'));
        $this->siteFile = (string)($publish['site_fragment'] ?? ($framppHome . '/etc/caddy.d/tva-transcoder.caddy'));
        // T4-87/W90：独立流端口站点片段（仅流映射，无管理界面/API）。
        $this->streamSiteFile = (string)($publish['stream_site_fragment'] ?? (dirname($this->siteFile) . '/tva-transcoder-stream.caddy'));
        $this->caddyfile = (string)($publish['caddyfile'] ?? ($framppHome . '/etc/Caddyfile'));
        $this->caddyBin = (string)($publish['caddy_bin'] ?? ($framppHome . '/modules/frankenphp/frankenphp'));
        $this->framppBin = (string)($publish['frampp_bin'] ?? ($framppHome . '/bin/frampp'));
        $this->rulesDir = (string)($publish['rules_dir'] ?? ($root . '/var/state/caddy'));
        $this->port = (int)($publish['port'] ?? 18100);
        $this->run = $run ?? static function (array $command): array {
            return self::runCommand($command, 30);
        };
        $this->http = $http ?? static function (string $url): array {
            return self::httpGet($url);
        };
        $this->sleep = $sleep ?? static function (int $micros): void {
            usleep($micros);
        };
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
     * 同步所有发布入口的站点片段与访问规则。
     *
     * $defer = true 时只做「备份 + 写片段/规则 + validate」，把重启与自测留给
     * finalize()：管理台请求本身由要被重启的 frankenphp 进程处理，同步重启会
     * 把调用方连接一起掐断（实测 curl 得到 Empty reply）。
     *
     * @param list<array<string,mixed>> $entries
     * @return array<string,mixed>
     */
    public function sync(array $entries, bool $selfTest = true, bool $defer = false, ?array $publishSettings = null): array
    {
        $streamPort = is_array($publishSettings) ? (int)($publishSettings['port'] ?? 0) : 0;
        if (!is_file($this->siteFile)) {
            throw new PublishAccessException('publish.site_missing', '发布站点配置不存在', 503);
        }
        foreach ([$this->caddyBin, $this->framppBin] as $tool) {
            if (!is_file($tool)) {
                throw new PublishAccessException('publish.tool_missing', '发布服务组件缺失，无法生效', 503);
            }
        }
        if (!is_dir($this->rulesDir) && !@mkdir($this->rulesDir, 0700, true) && !is_dir($this->rulesDir)) {
            throw new PublishAccessException('publish.rules_dir', '无法创建发布规则目录', 500);
        }

        $fragment = new PublishFragment($this->siteFile, $this->rulesDir);
        try {
            $rendered = $fragment->render($entries, PublishFragment::MODE_ACCESS_FILTER);
        } catch (\RuntimeException $e) {
            throw new PublishAccessException('publish.site_invalid', '发布站点配置不可用', 500);
        }

        $backup = $this->backup();
        $mode = PublishFragment::MODE_ACCESS_FILTER;
        $restartAttempted = false;
        try {
            $streamRendered = null;
            if ($streamPort > 0) {
                $streamRendered = $fragment->renderDedicated($entries, $streamPort, $mode);
                $this->writeAtomic($this->streamSiteFile, $streamRendered['content']);
            } elseif (is_file($this->streamSiteFile)) {
                @unlink($this->streamSiteFile);
            }
            $this->writeFragment($rendered['content'], $rendered['rules']);
            $validation = $this->validate();
            if ($validation['exit'] !== 0 && $this->looksLikeMissingAccessModule($validation['err'])) {
                // frampp caddy-access 模块不可用 → 生成等价的 remote_ip 规则。
                $mode = PublishFragment::MODE_REMOTE_IP;
                $rendered = $fragment->render($entries, $mode);
                $this->writeFragment($rendered['content'], []);
                if ($streamPort > 0) {
                    $streamRendered = $fragment->renderDedicated($entries, $streamPort, $mode);
                    $this->writeAtomic($this->streamSiteFile, $streamRendered['content']);
                }
                $validation = $this->validate();
            }
            if ($validation['exit'] !== 0) {
                error_log('[publish] validate failed: ' . $this->tail($validation['err']));
                throw new PublishAccessException('publish.invalid', '发布配置校验失败，请检查规则与路径', 422);
            }
            if ($streamPort > 0 && $streamRendered !== null) {
                $streamValidation = $this->validateFile($this->streamSiteFile);
                if ($streamValidation['exit'] !== 0) {
                    error_log('[publish] stream validate failed: ' . $this->tail($streamValidation['err']));
                    throw new PublishAccessException('publish.invalid', '专用流端口配置校验失败，请检查端口与路径', 422);
                }
            }

            if ($defer) {
                return [
                    'applied' => false,
                    'pending' => true,
                    'mode' => $mode,
                    'groups' => count($rendered['groups']),
                    'site' => $this->siteFile,
                    'rules' => array_keys($rendered['rules']),
                    'backup' => $backup,
                    'groups_detail' => $rendered['groups'],
                    'stream_port' => $streamPort,
                    'stream_site' => $streamPort > 0 ? $this->streamSiteFile : '',
                ];
            }

            $restartAttempted = true;
            $applied = $this->applyConfig();
            if ($applied['exit'] !== 0 || !$this->waitUp()) {
                throw $this->applyFailure($applied);
            }
            if ($selfTest) {
                $this->selfTest($rendered['groups'], $streamPort, is_array($streamRendered) ? (array)($streamRendered['groups'] ?? []) : []);
            }
            $this->cleanupRules($rendered['rules']);
            $this->pruneBackups();
            return [
                'applied' => true,
                'mode' => $mode,
                'groups' => count($rendered['groups']),
                'site' => $this->siteFile,
                'rules' => array_keys($rendered['rules']),
                'backup' => $backup,
                'groups_detail' => $rendered['groups'],
                'stream_port' => $streamPort,
                'stream_site' => $streamPort > 0 ? $this->streamSiteFile : '',
            ];
        } catch (\Throwable $e) {
            $this->restore($backup);
            // 只有已经尝试过重启时才需要把旧配置重新生效；校验阶段失败时运行中的配置没动过。
            if ($restartAttempted) {
                $this->applyConfig();
            }
            throw $e;
        }
    }

    /**
     * 重载失败：原始输出只进日志，对外只给可读原因。
     *
     * @param array{exit:int,out:string,err:string} $applied
     */
    private function applyFailure(array $applied): PublishAccessException
    {
        error_log('[publish] apply failed: ' . $this->tail($applied['err'] !== '' ? $applied['err'] : $applied['out']));
        return new PublishAccessException('publish.apply_failed', '发布服务未能重新加载，已恢复原配置', 500);
    }

    /**
     * 完成延迟应用：重启 frankenphp → 等站点恢复 → 自测 → 清理旧规则；失败回滚并重新生效旧配置。
     *
     * @param list<array<string,mixed>> $entries
     * @return array<string,mixed>
     */
    public function finalize(array $entries, bool $selfTest, string $backup, ?array $publishSettings = null): array
    {
        $fragment = new PublishFragment($this->siteFile, $this->rulesDir);
        $mode = PublishFragment::MODE_ACCESS_FILTER;
        $streamPort = is_array($publishSettings) ? (int)($publishSettings['port'] ?? 0) : 0;
        $rendered = $fragment->render($entries, $mode);
        $streamRendered = $streamPort > 0 ? $fragment->renderDedicated($entries, $streamPort, $mode) : null;
        try {
            $applied = $this->applyConfig();
            if ($applied['exit'] !== 0 || !$this->waitUp()) {
                throw $this->applyFailure($applied);
            }
            if ($selfTest) {
                $this->selfTest($rendered['groups'], $streamPort, is_array($streamRendered) ? (array)($streamRendered['groups'] ?? []) : []);
            }
            $this->cleanupRules($rendered['rules']);
            $this->pruneBackups();
            return [
                'applied' => true,
                'pending' => false,
                'mode' => $mode,
                'groups' => count($rendered['groups']),
                'site' => $this->siteFile,
                'rules' => array_keys($rendered['rules']),
                'backup' => $backup,
                'groups_detail' => $rendered['groups'],
                'stream_port' => $streamPort,
                'stream_site' => $streamPort > 0 ? $this->streamSiteFile : '',
            ];
        } catch (\Throwable $e) {
            $this->restore($backup);
            $this->applyConfig();
            throw $e;
        }
    }

    /**
     * 写入前备份站点片段与现有规则文件。
     *
     * @return string 备份目录
     */
    private function backup(): string
    {
        $dir = rtrim($this->rulesDir, '/\\') . '/backup-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new PublishAccessException('publish.backup_failed', '无法创建备份目录: ' . $dir, 500);
        }
        @copy($this->siteFile, $dir . '/site.caddy');
        if (is_file($this->streamSiteFile)) {
            @copy($this->streamSiteFile, $dir . '/stream.caddy');
        }
        foreach (glob(rtrim($this->rulesDir, '/\\') . '/tva-access-*.rules') ?: [] as $file) {
            @copy($file, $dir . '/' . basename($file));
        }
        return $dir;
    }

    /**
     * @param array<string,string> $rules
     */
    private function writeFragment(string $content, array $rules): void
    {
        $this->writeAtomic($this->siteFile, $content);
        foreach ($rules as $path => $body) {
            $this->writeAtomic((string)$path, $body);
        }
    }

    private function writeAtomic(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new PublishAccessException('publish.write_failed', '无法创建目录: ' . $dir, 500);
        }
        $tmp = $path . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content) === false) {
            throw new PublishAccessException('publish.write_failed', '写入暂存文件失败: ' . $path, 500);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new PublishAccessException('publish.write_failed', '替换文件失败: ' . $path, 500);
        }
    }

    /**
     * @return array{exit:int,stdout:string,stderr:string}
     */
    private function validate(): array
    {
        return ($this->run)([$this->caddyBin, 'validate', '--config', $this->caddyfile]);
    }

    /**
     * @return array{exit:int,stdout:string,stderr:string}
     */
    private function applyConfig(): array
    {
        return ($this->run)([$this->framppBin, 'restart', 'frankenphp']);
    }

    /**
     * 等站点恢复响应（任何 HTTP 状态都算起来了，包括 403）。
     */
    private function waitUp(): bool
    {
        for ($i = 0; $i < 20; $i++) {
            $response = ($this->http)('http://127.0.0.1:' . $this->port . '/admin/signin');
            if ((int)($response['status'] ?? 0) > 0) {
                return true;
            }
            ($this->sleep)(250000);
        }
        return false;
    }

    /**
     * 自测：回环地址按各入口策略应当放行或被拒。
     *
     * @param list<array<string,mixed>> $groups
     */
    private function validateFile(string $file): array
    {
        // 专用片段文件名不是 Caddyfile，需显式 caddyfile 适配器（真实环境实测 validate 需要）。
        return ($this->run)([$this->caddyBin, 'validate', '--config', $file, '--adapter', 'caddyfile']);
    }

    private function selfTest(array $groups, int $streamPort = 0, array $streamGroups = []): void
    {
        $this->selfTestPort($groups, $this->port);
        if ($streamPort > 0) {
            $this->selfTestPort($streamGroups, $streamPort);
            foreach (['/admin', '/admin/signin'] as $adminPath) {
                $response = ($this->http)('http://127.0.0.1:' . $streamPort . $adminPath);
                $status = (int)($response['status'] ?? 0);
                if ($status !== 404 && $status !== 403) {
                    throw new PublishAccessException('publish.selftest_failed', "专用流端口不应提供管理入口：{$adminPath} 返回 {$status}", 500);
                }
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $groups
     */
    private function selfTestPort(array $groups, int $port): void
    {
        foreach ($groups as $group) {
            $path = (string)($group['paths'][0] ?? '/');
            $response = ($this->http)('http://127.0.0.1:' . $port . $path);
            $status = (int)($response['status'] ?? 0);
            $allowed = (bool)($group['loopback_allowed'] ?? false);
            if ($allowed && $status === 403) {
                throw new PublishAccessException(
                    'publish.selftest_failed',
                    "自测失败：{$path} 应放行回环地址，实际返回 403",
                    500
                );
            }
            if (!$allowed && $status !== 403) {
                throw new PublishAccessException(
                    'publish.selftest_failed',
                    "自测失败：{$path} 应拒绝回环地址，实际返回 {$status}",
                    500
                );
            }
        }
    }

    /**
     * 恢复备份：站点片段与全部规则文件。
     */
    private function restore(string $backup): void
    {
        $site = $backup . '/site.caddy';
        if (is_file($site)) {
            @copy($site, $this->siteFile);
        }
        // 专用流端口片段：有备份则恢复，无备份（原未启用）则移除新生成的片段。
        if (is_file($backup . '/stream.caddy')) {
            @copy($backup . '/stream.caddy', $this->streamSiteFile);
        } elseif (is_file($this->streamSiteFile)) {
            @unlink($this->streamSiteFile);
        }
        foreach (glob(rtrim($this->rulesDir, '/\\') . '/tva-access-*.rules') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($backup . '/tva-access-*.rules') ?: [] as $file) {
            @copy($file, rtrim($this->rulesDir, '/\\') . '/' . basename($file));
        }
    }

    /**
     * 删除不再被引用的规则文件。
     *
     * @param array<string,string> $rules
     */
    private function cleanupRules(array $rules): void
    {
        $keep = array_map('basename', array_keys($rules));
        foreach (glob(rtrim($this->rulesDir, '/\\') . '/tva-access-*.rules') ?: [] as $file) {
            if (!in_array(basename($file), $keep, true)) {
                @unlink($file);
            }
        }
    }

    /**
     * 备份目录只保留最近 3 份。
     */
    private function pruneBackups(): void
    {
        $dirs = glob(rtrim($this->rulesDir, '/\\') . '/backup-*') ?: [];
        rsort($dirs);
        foreach (array_slice($dirs, 3) as $old) {
            foreach (glob($old . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($old);
        }
    }

    private function looksLikeMissingAccessModule(string $output): bool
    {
        return preg_match(
            '/unknown directive[^\n]*access|unrecognized directive[^\n]*access|unknown module|access_filter/',
            strtolower($output)
        ) === 1;
    }

    private function tail(string $text, int $lines = 4): string
    {
        $parts = preg_split('/\R/', trim($text)) ?: [];
        return implode(' | ', array_slice($parts, -$lines));
    }

    /**
     * @param list<string> $command
     * @return array{exit:int,out:string,err:string}
     */
    private static function runCommand(array $command, int $timeoutSeconds): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['exit' => 127, 'out' => '', 'err' => '无法执行命令: ' . implode(' ', $command)];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err .= (string)stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (($status['running'] ?? false) === false) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                break;
            }
            usleep(50000);
        }
        $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = (int)(proc_get_status($process)['exitcode'] ?? -1);
        proc_close($process);
        return ['exit' => $exit, 'out' => $out, 'err' => $err];
    }

    /**
     * @return array{status:int,body:string}
     */
    private static function httpGet(string $url): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 3,
            'ignore_errors' => true,
            'header' => "User-Agent: tva-selftest\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return ['status' => $status, 'body' => (string)$body];
    }
}
