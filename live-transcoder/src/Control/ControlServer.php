<?php

declare(strict_types=1);

namespace Streaming\Control;

use Streaming\Contract\RuntimeContext;
use Streaming\Kernel\ConfigException;
use Streaming\Kernel\ConfigLoader;
use Streaming\Kernel\ExtensionRegistry;
use Streaming\Kernel\PreflightException;
use Streaming\Kernel\QualityEngine;
use Streaming\Kernel\QualityProbe;
use Streaming\Kernel\ReconcileEngine;
use Streaming\Kernel\Supervisor;
use Streaming\Infrastructure\ProfileRegistry;
use Streaming\Infrastructure\StateStore;

final class ControlError extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
    ) {
        parent::__construct($message);
    }
}

final class ControlServer
{
    private mixed $server = null;
    private ?string $unixPath = null;

    public function __construct(
        private readonly string $listen,
        private readonly StateStore $store,
        private readonly ReconcileEngine $reconcile,
        private readonly Supervisor $supervisor,
        private readonly RuntimeContext $context,
        private readonly array $config,
        /**
         * 测试注入点：fn(list<array>, bool $selfTest): array；为空时用真实 PublishAccessSync。
         *
         * @var \Closure|null
         */
        private readonly ?\Closure $publishSync = null,
        private readonly ?ExtensionRegistry $extensions = null,
    ) {}

    public function open(): void
    {
        if (str_starts_with($this->listen, 'unix://')) {
            $this->unixPath = substr($this->listen, 7);
            $dir = dirname($this->unixPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            // 注意：unix socket 是特殊文件，is_file() 对它返回 false，必须用 file_exists() 才能清掉残留。
            if (file_exists($this->unixPath) || is_link($this->unixPath)) {
                @unlink($this->unixPath);
            }
        }

        $server = @stream_socket_server($this->listen, $errno, $errstr);
        if (!is_resource($server)) {
            throw new \RuntimeException("无法监听控制 socket: {$errstr} ({$errno})");
        }
        stream_set_blocking($server, false);
        if ($this->unixPath !== null) {
            @chmod($this->unixPath, 0600);
        }
        $this->server = $server;
    }

    public function accept(): bool
    {
        if (!is_resource($this->server)) {
            return false;
        }
        $client = @stream_socket_accept($this->server, 0);
        if (!is_resource($client)) {
            return false;
        }
        stream_set_timeout($client, 3);
        $line = fgets($client, 1048576);
        if ($line === false || trim($line) === '') {
            fclose($client);
            return true;
        }

        $request = json_decode(trim($line), true);
        if (!is_array($request)) {
            $this->write($client, ['ok' => false, 'code' => 'bad_request', 'message' => 'JSON 无效']);
            fclose($client);
            return true;
        }

        $response = $this->handle($request);
        $this->write($client, $response);
        fclose($client);
        return true;
    }

    public function close(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
        if ($this->unixPath !== null && is_file($this->unixPath)) {
            @unlink($this->unixPath);
        }
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function handle(array $request): array
    {
        $requestId = (string)($request['request_id'] ?? ('req_' . bin2hex(random_bytes(6))));
        $actor = (string)($request['actor'] ?? 'unknown');
        $action = (string)($request['action'] ?? '');
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];
        // API Key 每次认证只需更新 last_used_at，不逐次写审计（避免审计表按 API 调用量膨胀）。
        $audit = function (string $result, string $code, string $detail = '') use ($requestId, $actor, $action, $payload): void {
            if ($action === 'apikey.touch') {
                return;
            }
            $this->store->audit($requestId, $actor, $action, $payload['channel'] ?? null, $result, $code, $detail);
        };

        $duplicate = $this->store->pdo()->prepare('SELECT result, code FROM control_audit WHERE request_id = :id');
        $duplicate->execute([':id' => $requestId]);
        $existing = $duplicate->fetch();
        if ($existing !== false) {
            return [
                'ok' => true,
                'request_id' => $requestId,
                'code' => 'duplicate',
                'message' => '请求已处理',
                'data' => ['result' => $existing['result'], 'code' => $existing['code']],
            ];
        }

        try {
            $data = $this->dispatch($action, $payload);
            $audit('ok', 'ok', $action === 'preview.cleanup' ? $this->previewAuditDetail($data) : '');
            return ['ok' => true, 'request_id' => $requestId, 'code' => 'ok', 'data' => $data];
        } catch (ConfigException $e) {
            $errors = [];
            foreach ($e->errors as $error) {
                $errors[] = ['field' => $error->field, 'message' => $error->message];
            }
            $audit('error', 'config.invalid', $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => 'config.invalid', 'message' => $e->getMessage(), 'errors' => $errors];
        } catch (PreflightException $e) {
            $audit('error', 'preflight.failed', $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => 'preflight.failed', 'message' => $e->getMessage(), 'data' => $e->results];
        } catch (ControlError $e) {
            $detail = $action === 'preview.cleanup'
                ? $this->previewAuditDetail(null, $e->errorCode, $e->getMessage())
                : $e->getMessage();
            $audit('error', $e->errorCode, $detail);
            return ['ok' => false, 'request_id' => $requestId, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'status' => $e->status];
        } catch (\Throwable $e) {
            $audit('error', 'internal', $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => 'internal', 'message' => $e->getMessage()];
        }
    }

    /**
     * 1.0.5：preview.cleanup 控制审计 detail（成功/跳过/拒绝都能核对结果与原因；不含敏感信息）。
     *
     * @param array<string,mixed>|null $data
     */
    private function previewAuditDetail(?array $data, string $errorCode = '', string $errorMessage = ''): string
    {
        if ($errorCode !== '') {
            return sprintf('result=error code=%s message=%s', $errorCode, $errorMessage);
        }
        $data = is_array($data) ? $data : [];
        $parts = [
            'result=ok',
            'channel=' . (string)($data['channel'] ?? ''),
            'deleted=' . (int)($data['deleted'] ?? 0),
            'bytes=' . (int)($data['bytes'] ?? 0),
            'retention=' . (int)($data['retention'] ?? 0),
            'reason=' . (string)($data['reason'] ?? ''),
        ];
        if (isset($data['message']) && (string)$data['message'] !== '') {
            $parts[] = 'message=' . (string)$data['message'];
        }
        return implode(' ', $parts);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function dispatch(string $action, array $payload): array
    {
        $channelName = isset($payload['channel']) ? (string)$payload['channel'] : '';

        // 插件动作中间件（门禁等）：返回结果即拒绝。
        foreach ($this->extensions?->actionMiddlewares() ?? [] as $middleware) {
            $reply = $middleware->beforeAction($action, $payload);
            if ($reply !== null) {
                return $reply;
            }
        }
        $pluginActions = $this->extensions?->actions() ?? [];
        if (isset($pluginActions[$action])) {
            return (array)($pluginActions[$action])($payload);
        }

        return match ($action) {
            'ping' => ['time' => time(), 'pid' => getmypid()],
            'channels' => ['channels' => $this->store->listChannels(), 'tasks' => $this->store->listTasks()],
            'status' => ['channels' => $this->store->listChannels(), 'tasks' => $channelName !== '' ? $this->store->listTasks($channelName) : $this->store->listTasks()],
            'plan' => $this->plan($channelName),
            'health' => $this->health($channelName, (string)($payload['window'] ?? '24h')),
            'start' => $this->start($channelName),
            'stop' => $this->stop($channelName),
            'restart' => $this->restart($channelName),
            'task.retry' => $this->retryTask($payload),
            'config.save' => $this->saveConfig($payload),
            'config.delete' => $this->deleteConfig($payload),
            'profile.create' => $this->createProfile($payload),
            'profile.version' => $this->newProfileVersion($payload),
            'profile.delete' => $this->deleteProfile($payload),
            'profile.assign' => $this->assignProfile($payload),
            'settings.save' => $this->saveSettings($payload),
            'token.rotate' => $this->rotateToken(),
            'apikey.create' => $this->createApiKey($payload),
            'apikey.rotate' => $this->rotateApiKey($payload),
            'apikey.revoke' => $this->revokeApiKey($payload),
            'apikey.delete' => $this->deleteApiKey($payload),
            'apikey.touch' => $this->touchApiKey($payload),
            'publish.save' => $this->savePublish($payload),
            'publish.delete' => $this->deletePublish($payload),
            'publish.test' => $this->testPublish($payload),
            'publish.apply' => $this->applyPublish($payload),
            'publish.settings' => $this->publishSettingsGet($payload),
            'publish.settings.save' => $this->savePublishSettings($payload),
            'publish.apply_mapping' => $this->applyPublishMapping(),
            'publish.path_check' => $this->publishPathCheck($payload),
            'publish.channel' => $this->publishChannelNow($payload),
            'user.passwd' => $this->userPasswd($payload),
            'preview.cleanup' => $this->cleanupPreviews($payload),
            'quality.check' => $this->qualityCheck($channelName),
            'tools.status' => $this->toolsStatus(),
            'tools.capture' => $this->toolsCapture($payload),
            'tools.probe' => $this->toolsProbe($payload),
            'reconcile' => $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3)),
            'doctor' => [
                'capabilities' => $this->context->capabilities?->summary() ?? ['available' => false],
                'state' => $this->store->healthCheck(),
                'paths' => $this->config['paths'],
                'tools' => $this->streamTools()->describe(),
            ],
            default => throw new ControlError('unknown_action', "未知 action: {$action}"),
        };
    }


    private function plan(string $channelName): array
    {
        if ($channelName === '') {
            throw new \RuntimeException('缺少 channel');
        }
        $result = $this->reconcile->planChannel($channelName);
        $plan = $result['plan'];
        return [
            'channel' => $channelName,
            'digest' => $result['config']->digest,
            'kind' => $plan->kind,
            'processes' => array_map(static fn ($process): array => [
                'role' => $process->role,
                'argv' => $process->argv,
                'labels' => $process->labels,
            ], $plan->processes),
            'preflight' => $result['preflight'],
            'meta' => $plan->meta,
        ];
    }

    private function start(string $channelName): array
    {
        $this->requireChannel($channelName);
        $this->store->setDesiredState($channelName, 'on');
        // T6-02：手动启动也算一次请求，保证按需频道至少运行一个空闲窗口（常驻频道不写这一列）。
        $config = $this->channelConfig($channelName);
        if ($config !== null && \Streaming\Kernel\Lifecycle::onDemand($config)) {
            $this->store->touchActivity($channelName);
        }
        $summary = $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3));
        return ['summary' => $summary, 'channel' => $this->store->getChannel($channelName)];
    }

    private function health(string $channelName, string $window): array
    {
        $this->requireChannel($channelName);
        $seconds = preg_match('/^(\d+)([smhd])$/', $window, $m) === 1
            ? ((int)$m[1] * match ($m[2]) {
                's' => 1,
                'm' => 60,
                'h' => 3600,
                'd' => 86400,
                default => 3600,
            })
            : 86400;
        return [
            'channel' => $channelName,
            'window' => $window,
            'latest' => $this->store->latestHealth($channelName),
            'samples' => $this->store->healthSeries($channelName, time() - $seconds),
        ];
    }

    private function stop(string $channelName): array
    {
        $this->requireChannel($channelName);
        $this->store->setDesiredState($channelName, 'off');
        $config = $this->channelConfig($channelName);
        $result = $this->supervisor->stopChannel($channelName, $config);
        $this->store->setObservedState($channelName, 'STOPPED');
        // T4-82：普通停止时清空内存输出目录内容（目录保留；重启不触发清理）。
        if ($config !== null) {
            $stopId = $this->channelIdOf($channelName);
            foreach (\Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($this->config, $config->data, $stopId) as $memOut) {
                \Streaming\Infrastructure\TmpfsManager::clearChannelDir($this->config, $memOut['mount'], $stopId, (string)($memOut['root'] ?? ''));
            }
        }
        // 2026-12-31（1.0.5）：停止频道时清理该频道预览图片（保留目录；共享目录跳过；失败不阻断停止）。
        $previewCleanup = $this->cleanupPreviewsLifecycle(
            $channelName,
            'stop',
            false,
            $config !== null ? $config->data : null,
            $config !== null ? $this->channelIdOf($channelName) : null
        );
        return ['stopped' => $result['stopped'], 'channel' => $this->store->getChannel($channelName), 'preview_cleanup' => $previewCleanup];
    }

    /**
     * 1.0.5：手动清理该频道过期预览图（按 preview.retention；off/0 不清理并返回原因）。
     * 共享目录（显式 preview.path 或输出目录被其它频道共用）拒绝清理，避免误删其它频道图片。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function cleanupPreviews(array $payload): array
    {
        $channel = $this->safeChannelName((string)($payload['channel'] ?? ''));
        if ($channel === '') {
            throw new ControlError('channel.invalid', '频道名必填', 422);
        }
        $this->requireChannel($channel);
        $data = $this->channelConfig($channel)?->data ?? [];
        $id = $this->channelIdOf($channel);
        $mediaRoot = (string)($this->config['paths']['media'] ?? '');
        $dir = \Streaming\Kernel\PreviewPaths::resolveImageDir(
            $channel,
            $id,
            $data,
            $this->store->listTasks($channel),
            $mediaRoot,
            $this->config,
            $this->previewPublishSettings()
        );
        $retention = \Streaming\Kernel\PreviewPaths::retentionSeconds($data);
        if ($dir === '') {
            return [
                'channel' => $channel, 'deleted' => 0, 'bytes' => 0, 'retention' => $retention,
                'reason' => 'no_dir', 'deleted_files' => [],
                'message' => '当前频道没有预览图目录',
            ];
        }
        $shared = $this->sharedPreviewChannel($channel, $dir);
        if ($shared !== '') {
            throw new ControlError(
                'preview.dir_shared',
                '该频道预览图目录与频道 ' . $shared . ' 共用，已拒绝清理以免误删其它频道图片',
                409
            );
        }
        if ($retention <= 0) {
            return [
                'channel' => $channel, 'deleted' => 0, 'bytes' => 0, 'retention' => 0,
                'reason' => 'retention_off', 'deleted_files' => [],
                'message' => '预览图保留期为 off/0（关闭自动清理），未删除任何图片',
            ];
        }
        $clean = (new \Streaming\Infrastructure\CleanupManager($this->store))
            ->cleanPreviewDirectory($dir, $retention);
        if ($clean['deleted'] > 0) {
            $this->store->addEvent(
                $this->previewEventTaskId($channel),
                $channel,
                'storage.preview_sweep',
                null,
                null,
                'preview_sweep',
                sprintf('deleted=%d bytes=%d retention=%ds reason=manual', $clean['deleted'], $clean['bytes'], $retention)
            );
        }
        return [
            'channel' => $channel, 'deleted' => $clean['deleted'], 'bytes' => $clean['bytes'],
            'retention' => $retention, 'reason' => 'cleaned', 'deleted_files' => $clean['files'],
        ];
    }

    /**
     * 1.0.5：停止/停用/删除频道时的预览图片清理（唯一归属目录；共享目录跳过；保留非图片与子目录）。
     *
     * @param array<string,mixed>|null $configData 删除流程中配置已归档时由调用方预先传入
     * @return array{deleted:int,bytes:int,skipped:bool,reason:string,shared_with?:string,message?:string}
     */
    private function cleanupPreviewsLifecycle(
        string $channel,
        string $reason,
        bool $removeDir = false,
        ?array $configData = null,
        ?string $channelId = null,
    ): array {
        try {
            $data = $configData;
            if ($data === null) {
                $data = $this->channelConfig($channel)?->data ?? [];
            }
            if ($data === []) {
                return ['deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'no_config'];
            }
            $id = $channelId ?? $this->channelIdOf($channel);
            $mediaRoot = (string)($this->config['paths']['media'] ?? '');
            $dir = \Streaming\Kernel\PreviewPaths::resolveImageDir(
                $channel,
                $id,
                $data,
                $this->store->listTasks($channel),
                $mediaRoot,
                $this->config,
                $this->previewPublishSettings()
            );
            if ($dir === '') {
                return ['deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'no_dir'];
            }
            $hasImages = \Streaming\Kernel\PreviewPaths::hasPreviewImages($dir);
            if (!$hasImages && !$removeDir) {
                return ['deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'no_images'];
            }
            $shared = $this->sharedPreviewChannel($channel, $dir);
            if ($shared !== '') {
                // 1.0.5：生命周期清理跳过共享目录时记录事件（对账路径不写，避免每轮重复）。
                $this->store->addEvent(
                    $this->previewEventTaskId($channel),
                    $channel,
                    'storage.preview_sweep',
                    null,
                    null,
                    'preview_sweep',
                    sprintf('skipped=1 reason=shared shared_with=%s scope=%s', $shared, $reason)
                );
                return [
                    'deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'shared',
                    'shared_with' => $shared,
                    'message' => '预览图目录与频道 ' . $shared . ' 共用，已跳过清理以免误删',
                ];
            }
            $clean = (new \Streaming\Infrastructure\CleanupManager($this->store))
                ->cleanPreviewDirectory($dir, 0, null, true, !$removeDir);
            if ($clean['deleted'] > 0) {
                $this->store->addEvent(
                    $this->previewEventTaskId($channel),
                    $channel,
                    'storage.preview_sweep',
                    null,
                    null,
                    'preview_sweep',
                    sprintf('deleted=%d bytes=%d retention=all reason=%s', $clean['deleted'], $clean['bytes'], $reason)
                );
            }
            $removedDir = false;
            if ($removeDir) {
                $explicit = trim((string)($data['preview']['path'] ?? ''));
                $isExplicit = $explicit !== '' && \Streaming\Kernel\PreviewPaths::validExplicitPath($explicit)
                    && \Streaming\Kernel\PreviewPaths::normalizeDir($explicit) === \Streaming\Kernel\PreviewPaths::normalizeDir($dir);
                // 只删除系统派生的预览目录（显式 preview.path 由管理员管理，保留目录）；rmdir 仅删空目录。
                if (!$isExplicit && @rmdir($dir)) {
                    $removedDir = true;
                }
            }
            return [
                'deleted' => $clean['deleted'], 'bytes' => $clean['bytes'], 'skipped' => false,
                'reason' => $clean['deleted'] > 0 || $removedDir ? $reason : 'no_images',
                'removed_dir' => $removedDir,
            ];
        } catch (\Throwable $e) {
            // 清理失败不阻断停止/删除主流程。
            return [
                'deleted' => 0, 'bytes' => 0, 'skipped' => true, 'reason' => 'error',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * 检查目标预览目录是否被其它频道共用（配置级；共享时调用方跳过/拒绝清理）。
     */
    private function sharedPreviewChannel(string $channel, string $dir): string
    {
        $dir = rtrim($dir, '/\\');
        if ($dir === '') {
            return '';
        }
        $others = [];
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles($this->tvlistDir()) as $file) {
            $other = basename($file, '.tvlist');
            if ($other !== '' && $other !== $channel) {
                $others[] = $other;
            }
        }
        if ($others === []) {
            return '';
        }
        return \Streaming\Kernel\PreviewPaths::sharedWith(
            $channel,
            $dir,
            $others,
            function (string $other): array {
                $cfg = $this->channelConfig($other);
                return is_array($cfg?->data) ? $cfg->data : [];
            },
            fn (string $other): string => $this->channelIdOf($other),
            (string)($this->config['paths']['media'] ?? ''),
            $this->config,
            $this->previewPublishSettings(),
            fn (string $other): array => $this->store->listTasks($other)
        );
    }

    /**
     * 1.0.5：读取发布设置（config/publish.json；不存在/失败返回 []，按默认 auto 解析 follow 目录）。
     *
     * @return array<string,mixed>
     */
    private function previewPublishSettings(): array
    {
        return \Streaming\Kernel\PreviewPaths::publishSettingsFor($this->config);
    }

    /**
     * 用于写清理事件的代表任务：优先 preview 任务，其次主任务；没有返回 null。
     */
    private function previewEventTaskId(string $channel): ?string
    {
        $tasks = $this->store->listTasks($channel);
        foreach ($tasks as $task) {
            if (strtolower((string)($task['output_kind'] ?? '')) === 'preview') {
                return (string)($task['id'] ?? '') ?: null;
            }
        }
        foreach ($tasks as $task) {
            if ((string)($task['role'] ?? '') === 'main') {
                return (string)($task['id'] ?? '') ?: null;
            }
        }
        return null;
    }

    private function channelIdOf(string $channelName): string
    {
        $row = $this->store->getChannel($channelName);
        $id = is_array($row) ? (string)($row['channel_id'] ?? '') : '';
        if ($id !== '') {
            return $id;
        }
        $config = $this->channelConfig($channelName);
        if ($config !== null) {
            return \Streaming\Kernel\ChannelId::derive($channelName, static fn (string $c): bool => false);
        }
        return \Streaming\Kernel\ChannelIdResolver::suggest($this->store, (string)$this->config['paths']['tvlist'], $channelName);
    }

    private function restart(string $channelName): array
    {
        $this->requireChannel($channelName);
        $config = $this->channelConfig($channelName);
        $this->supervisor->stopChannel($channelName, $config);
        $this->store->setDesiredState($channelName, 'on');
        if ($config !== null && \Streaming\Kernel\Lifecycle::onDemand($config)) {
            $this->store->touchActivity($channelName);
        }
        $summary = $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3));
        $blocked = array_values(array_filter(
            $this->store->listTasks($channelName),
            static fn (array $t): bool => in_array((string)($t['state'] ?? ''), ['QUARANTINED', 'BACKOFF'], true)
        ));
        return [
            'summary' => $summary,
            'channel' => $this->store->getChannel($channelName),
            // 重启不清隔离（熔断代表连续失败），但要把“为什么没起来”说清楚，并给出显式恢复入口。
            'quarantined' => $blocked !== [],
            'retry_hint' => $blocked !== [] ? '存在隔离任务，请使用“重试/解除隔离”（task.retry）恢复' : '',
        ];
    }

    /**
     * W58：人工解除隔离/退避并立即重试。
     *
     * restart 刻意不清隔离：熔断代表“连续失败”，重启同一进程不该顺手绕过它；
     * 人工确认要恢复时才走这条显式动作（清 attempts / next_attempt_at / 失败标记）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function retryTask(array $payload): array
    {
        $channel = $this->safeChannelName((string)($payload['channel'] ?? ''));
        $this->requireChannel($channel);
        $role = trim((string)($payload['role'] ?? 'main'));
        if ($role === '') {
            $role = 'main';
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $role) !== 1) {
            throw new ControlError('task.invalid', '任务角色无效', 422);
        }
        $taskId = $channel . ':' . $role;
        $task = $this->store->getTask($taskId);
        if ($task === null) {
            throw new ControlError('task.not_found', "任务不存在: {$taskId}", 404);
        }
        if ($this->supervisor->taskAlive($task)) {
            return [
                'retried' => false,
                'reason' => 'running',
                'message' => '任务正在运行，未做处理',
                'task' => $task,
            ];
        }
        $previous = (string)($task['state'] ?? '');
        $this->store->updateTask($taskId, [
            'state' => 'IDLE',
            'attempts' => 0,
            'next_attempt_at' => null,
            'next_restart_at' => null,
            'queued_at' => null,
            'stall_since' => null,
            'pid' => null,
            'pgid' => null,
            'run_id' => null,
            'start_ticks' => null,
            'boot_id' => null,
        ]);
        $this->store->addEvent($taskId, $channel, 'task.retry', $previous, 'IDLE', 'manual');
        $config = $this->channelConfig($channel);
        // 人工重试意味着“要它跑起来”：desired 置 on；按需频道同时记一次活动，避免刚拉起又被空闲停掉。
        $this->store->setDesiredState($channel, 'on');
        if ($config !== null && \Streaming\Kernel\Lifecycle::onDemand($config)) {
            $this->store->touchActivity($channel);
        }
        $summary = $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3));
        return [
            'retried' => true,
            'from' => $previous,
            'summary' => $summary,
            'task' => $this->store->getTask($taskId),
            'channel' => $this->store->getChannel($channel),
        ];
    }

    /**
     * 读取频道配置；不存在时返回 null（用于停止前执行 pre_stop/post_stop 钩子）。
     */
    private function channelConfig(string $channelName): ?\Streaming\Contract\ChannelConfig
    {
        $path = $this->tvlistPath($channelName);
        if (!is_file($path)) {
            return null;
        }
        try {
            return (new ConfigLoader())->loadFile($path);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 保存频道配置：校验 -> .staging -> 原子替换 -> 对账。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function saveConfig(array $payload): array
    {
        $channel = $this->safeChannelName((string)($payload['channel'] ?? ''));
        $raw = (string)($payload['raw'] ?? '');
        $ifDigest = trim((string)($payload['if_digest'] ?? ''));
        $force = (bool)($payload['force'] ?? false);
        $maxBytes = (int)($this->config['api']['max_config_bytes'] ?? 1048576);

        if (trim($raw) === '') {
            throw new ControlError('config.empty', '配置内容为空', 422);
        }
        if (strlen($raw) > $maxBytes) {
            throw new ControlError('config.too_large', "配置超过 {$maxBytes} 字节限制", 422);
        }

        $path = $this->tvlistPath($channel);
        $previousDigest = null;
        $previousConfig = null;
        if (is_file($path)) {
            $currentRaw = @file_get_contents($path);
            if ($currentRaw === false) {
                throw new ControlError('config.read_failed', '无法读取当前配置', 500);
            }
            $previousConfig = (new ConfigLoader())->loadString($currentRaw, $channel, $path);
            $previousDigest = $previousConfig->digest;
        }

        if ($previousDigest !== null && $ifDigest !== '' && !hash_equals($previousDigest, $ifDigest) && !$force) {
            throw new ControlError('config.conflict', '配置已被外部修改，请刷新后再保存', 409);
        }

        // T4-31/32：频道 ID。创建时可指定；已有 ID 不可修改；未指定则按占用集合派生。
        $existingRow = $this->store->getChannel($channel);
        $existingId = is_array($existingRow) ? trim((string)($existingRow['channel_id'] ?? '')) : '';
        if ($existingId !== '' && !\Streaming\Kernel\ChannelId::isValid($existingId)) {
            $existingId = '';
        }
        $requestedId = strtolower(trim((string)($payload['channel_id'] ?? '')));
        $tvlistDir = dirname($path);
        try {
            if ($existingId !== '') {
                if ($requestedId !== '' && $requestedId !== $existingId) {
                    throw new ControlError('channel_id.immutable', '频道 ID 创建后不可修改', 422);
                }
                $channelId = $existingId;
            } elseif ($requestedId !== '') {
                $channelId = \Streaming\Kernel\ChannelIdResolver::validateRequested($requestedId, $this->store, $tvlistDir, $channel);
            } else {
                $channelId = \Streaming\Kernel\ChannelIdResolver::suggest($this->store, $tvlistDir, $channel);
            }
        } catch (\Streaming\Kernel\ChannelIdException $e) {
            throw new ControlError($e->reasonCode, $e->getMessage(), 422);
        }

        // 新建频道时把 ID 作为人工备注写进 tvlist（`#id <id>`）：解析器不回读，
        // 权威始终是状态库；在计算 digest 之前注入，保证响应 digest 与文件一致。
        if ($previousDigest === null && preg_match('/^#id\s+\S+/m', $raw) !== 1) {
            $lines = preg_split('/\r\n|\n|\r/', $raw) ?: [];
            $directive = '#id ' . $channelId;
            if (isset($lines[0]) && preg_match('/^#type\s+/', $lines[0]) === 1) {
                array_splice($lines, 1, 0, [$directive]);
            } else {
                array_unshift($lines, $directive);
            }
            $raw = implode("\n", $lines) . (str_ends_with($raw, "\n") ? "\n" : '');
        }

        // 落盘前完成解析与计划预演；解析失败或缺少 #type 直接拒绝。
        try {
            $parsed = (new ConfigLoader())->loadString($raw, $channel);
        } catch (\RuntimeException $e) {
            // 2026-12-25（QA）：publish.policy 等字段非法时按 422 字段/校验错误返回，不能变成 internal。
            throw new ControlError('config.invalid', $e->getMessage(), 422);
        }
        if ($parsed->type === '') {
            throw new ControlError('config.invalid', '缺少 #type', 422);
        }
        try {
            $validation = $this->reconcile->planRaw($channel, $raw, false, $channelId);
        } catch (ConfigException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ControlError(\Streaming\Kernel\ErrorCodes::fromMessage($e->getMessage()), $e->getMessage(), 422);
        }

        // T4-80：含内存输出（现代 storage.mode=memory）时初始化 <mount>/<serviceRoot>/<channelId>/（幂等；失败 422 不落盘）。
        $preparedTmpfs = [];
        foreach (\Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($this->config, $validation['config']->data, $channelId) as $memOut) {
            if ($memOut['legacy'] && \Streaming\Infrastructure\StorageGuard::isTmpfs($memOut['root']) !== true) {
                continue; // 0.6.2 兼容：旧 storage.type=tmpfs 配置沿用原目录（不强制挂载点探测）
            }
            $prep = \Streaming\Infrastructure\TmpfsManager::prepareChannelDir($this->config, $memOut['mount'], $channelId);
            if (!$prep['ok']) {
                $code = $prep['code'] !== '' ? $prep['code'] : 'storage.tmpfs.unavailable';
                throw new ControlError($code, $code . ': ' . $prep['error'], 422);
            }
            $preparedTmpfs[] = ['mount' => $memOut['mount'], 'dir' => (string)$prep['dir'], 'created' => $prep['created']];
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $path . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $raw) === false) {
            throw new ControlError('config.write_failed', '写入 .staging 失败', 500);
        }
        $renamed = @rename($tmp, $path);
        if (!$renamed) {
            // Windows 下目标存在时 rename 可能失败，退化为先删后改名。
            @unlink($path);
            $renamed = @rename($tmp, $path);
        }
        if (!$renamed) {
            @unlink($tmp);
            throw new ControlError('config.write_failed', '替换配置文件失败', 500);
        }

        $this->store->addEvent(null, $channel, 'config.saved', null, null, 'control', 'digest=' . $validation['config']->digest);
        foreach ($preparedTmpfs as $prepared) {
            // T4-80：保存配置时初始化服务目录，事件留痕（幂等）。
            $this->store->addEvent(
                null,
                $channel,
                'storage.tmpfs.prepared',
                null,
                null,
                'save',
                sprintf('mount=%s dir=%s created=%d', $prepared['mount'], $prepared['dir'], $prepared['created'] ? 1 : 0)
            );
        }

        // #enabled 显式变化时同步期望状态；其余情况保持管理员手工 start/stop 的意图。
        // 2026-12-28：新建频道（含删除后同名重建，channels 旧行 desired_state=off）一律按配置写入期望状态，
        // 否则重建时 #enabled true 也不会自动启动。已有频道编辑仍不覆盖管理员手工 stop。
        $current = $existingRow;
        if ($previousDigest === null) {
            $this->store->setDesiredState($channel, $validation['config']->enabled() ? 'on' : 'off');
        } elseif (is_array($current) && $validation['config']->enabled() !== (bool)($current['enabled'] ?? false)) {
            $this->store->setDesiredState($channel, $validation['config']->enabled() ? 'on' : 'off');
        }
        // 创建即落库（不依赖 reconcile）：显式写入刚确定/指定的频道 ID；已有 ID 由 SQL 保留不被覆盖。
        try {
            $this->store->upsertChannel(
                $channel,
                $validation['config']->type,
                $validation['config']->digest,
                $validation['config']->enabled(),
                $channelId
            );
        } catch (\PDOException $e) {
            if ($previousDigest === null) {
                @unlink($path);
            }
            throw new ControlError('channel_id.taken', '频道 ID 已被占用: ' . $channelId, 422);
        }
        $current = $this->store->getChannel($channel);

        // 运行中的频道在语义变化时重启，确保新配置立即生效。
        $restarted = $previousDigest !== null
            && $previousDigest !== $validation['config']->digest
            && is_array($current)
            && ($current['desired_state'] ?? 'off') === 'on';
        if ($restarted) {
            $this->supervisor->stopChannel($channel, $validation['config']);
            $this->store->setObservedState($channel, 'STOPPED');
            $this->store->addEvent(null, $channel, 'config.applied', null, 'STOPPED', 'control', 'restart with new digest');
        }

        $summary = $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3));
        $channelState = $this->store->getChannel($channel);

        // 2026-12-28：新建频道默认启用并自动启动（#enabled true）；启动失败不回滚配置，返回明确状态供重试。
        $createdEnabled = $previousDigest === null && $validation['config']->enabled() === true;
        $reconcileEntry = null;
        foreach ((array)($summary['channels'] ?? []) as $entry) {
            if (is_array($entry) && (string)($entry['name'] ?? '') === $channel) {
                $reconcileEntry = $entry;
                break;
            }
        }
        $autoStart = [
            'attempted' => $createdEnabled,
            'ok' => true,
            'desired' => (string)($channelState['desired_state'] ?? 'off'),
            'observed' => (string)($channelState['observed_state'] ?? 'STOPPED'),
            'spawned' => (int)($reconcileEntry['spawned'] ?? 0),
            'reason' => '',
            'message' => $previousDigest === null && !$validation['config']->enabled()
                ? '频道已创建为停用（未自动启动）'
                : ($previousDigest !== null ? '' : '频道已创建并自动启动'),
        ];
        if ($createdEnabled) {
            $startError = is_array($reconcileEntry) ? trim((string)($reconcileEntry['error'] ?? '')) : '';
            $observed = $autoStart['observed'];
            $spawned = $autoStart['spawned'];
            $activeStates = ['RUNNING', 'STARTING', 'DEGRADED', 'IDLE'];
            if ($startError !== '') {
                $autoStart['ok'] = false;
                $autoStart['reason'] = $startError;
            } elseif ($spawned <= 0 && !in_array($observed, $activeStates, true) && $observed !== 'PENDING') {
                $autoStart['ok'] = false;
                $autoStart['reason'] = $observed === 'PAUSED'
                    ? '内存盘空间不足，频道已暂停，释放空间后重试启动'
                    : '自动启动未完成（当前状态: ' . ($observed !== '' ? $observed : 'UNKNOWN') . '）';
            }
            if ($autoStart['ok'] !== true) {
                $autoStart['message'] = '频道已创建，但自动启动未成功：' . $autoStart['reason'];
            } elseif ($observed === 'IDLE') {
                $autoStart['message'] = '频道已创建；按需转码模式等待播放请求后启动';
            } elseif ($observed === 'PENDING') {
                $autoStart['message'] = '频道已创建，已排队等待启动（daemon 下一调度周期处理）';
            } else {
                $autoStart['message'] = '频道已创建并自动启动';
            }
        }

        return [
            'channel' => $channel,
            'channel_id' => $channelId,
            'digest' => $validation['config']->digest,
            'previous_digest' => $previousDigest,
            'kind' => $validation['plan']->kind,
            'processes' => count($validation['plan']->processes),
            'warnings' => $validation['plan']->warnings(),
            'restarted' => $restarted,
            'reconcile' => $summary,
            'channel_state' => $channelState,
            'auto_start' => $autoStart,
            'publish' => $this->autoPublishAfterSave($channel, $validation['config'], $channelId, $previousConfig),
        ];
    }

    /**
     * 2026-12-25：频道级发布策略（tvlist #publish.policy auto|none，默认 auto）。
     */
    private function channelPublishPolicy(\Streaming\Contract\ChannelConfig $config): string
    {
        $value = strtolower(trim((string)$config->get('publish.policy', 'auto')));
        return $value === 'none' ? 'none' : 'auto';
    }

    /**
     * 只取影响发布目标/URL 的配置字段，用于判断编辑是否需要重新应用映射。
     * 描述、日志级别、编码参数等不改发布路径的改动不触发重发。
     */
    private function channelPublishSignature(\Streaming\Contract\ChannelConfig $config): string
    {
        $outputs = [];
        foreach ((array)$config->get('outputs', []) as $output) {
            if (!is_array($output)) {
                continue;
            }
            $outputs[] = [
                'name' => (string)($output['name'] ?? ''),
                'type' => strtolower((string)($output['type'] ?? '')),
                'path' => (string)($output['path'] ?? ''),
                'url' => (string)($output['url'] ?? ''),
                'pathMode' => strtolower((string)($output['pathMode'] ?? '')),
                'storage' => is_array($output['storage'] ?? null) ? $output['storage'] : [],
                'abr' => !empty($output['abr']['enabled']),
                'enabled' => $output['enabled'] ?? null,
            ];
        }
        $storage = is_array($config->data['storage'] ?? null) ? $config->data['storage'] : [];
        return hash('sha256', (string)json_encode(
            ['outputs' => $outputs, 'storage' => $storage],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
    }

    /**
     * 保存配置后自动发布：
     * - 新建频道且策略 auto → 创建发布入口并应用映射；
     * - 已有频道策略 auto 且输出/路径变化、或策略由 none 改回 auto → 重新应用；
     * - 策略 none → 只处理不发布；发布失败不回滚已保存频道，返回原因供界面重试。
     *
     * @return array<string,mixed>
     */
    private function autoPublishAfterSave(
        string $channel,
        \Streaming\Contract\ChannelConfig $config,
        string $channelId,
        ?\Streaming\Contract\ChannelConfig $previous,
    ): array {
        $policy = $this->channelPublishPolicy($config);
        if ($policy !== 'auto') {
            // 2026-12-25：从自动发布切换为“只处理，不发布”时移除此前自动创建的入口并重新应用；
            // 新频道或本就为 none 的频道不改动映射（显式手动入口仍保留）。
            $previousPolicy = $previous !== null ? $this->channelPublishPolicy($previous) : 'none';
            if ($previousPolicy === 'auto') {
                try {
                    // 2026-12-25：历史频道可能没有 auto 入口、只有由全局映射派生的 handle_path；
                    // 切换到 none 时即使没有入口可删也必须重新应用，才能移除旧映射。
                    $removed = $this->removePublishEntriesForChannel($channel, true, true);
                    return [
                        'attempted' => true,
                        'skipped' => false,
                        'ok' => true,
                        'policy' => 'none',
                        'status' => 'unpublished',
                        'state' => 'process_only',
                        'url' => '',
                        'reason' => '',
                        'entryId' => '',
                        'removed' => (int)($removed['removed'] ?? 0),
                        'message' => '已切换为只处理，不发布；已移除自动发布入口并应用',
                    ];
                } catch (\Throwable $e) {
                    $code = $e instanceof ControlError ? $e->errorCode : 'publish.auto_failed';
                    $message = $e->getMessage();
                    $this->store->addEvent(null, $channel, 'publish.auto_failed', null, 'FAILED', $code, $message);
                    return [
                        'attempted' => true,
                        'ok' => false,
                        'policy' => 'none',
                        'status' => 'error',
                        'state' => 'process_only',
                        'url' => '',
                        'reason' => $message,
                        'entryId' => '',
                        'code' => $code,
                        'message' => $message,
                        'retryable' => true,
                    ];
                }
            }
            return [
                'attempted' => false, 'skipped' => true, 'ok' => false, 'policy' => 'none',
                'status' => 'unpublished', 'state' => 'process_only', 'url' => '', 'reason' => '',
                'entryId' => '', 'message' => '只处理，不发布',
            ];
        }
        $should = $previous === null
            || $this->channelPublishPolicy($previous) !== 'auto'
            || $this->channelPublishSignature($previous) !== $this->channelPublishSignature($config);
        if (!$should) {
            return [
                'attempted' => false, 'skipped' => true, 'ok' => true, 'policy' => 'auto',
                'status' => 'unchanged', 'state' => 'unchanged', 'url' => '', 'reason' => '',
                'entryId' => '', 'message' => '发布配置未变化',
            ];
        }
        try {
            return $this->autoPublishChannel($channel, $config, $channelId, 'save');
        } catch (\Throwable $e) {
            $code = $e instanceof ControlError ? $e->errorCode : 'publish.auto_failed';
            $message = $e->getMessage();
            $this->store->addEvent(null, $channel, 'publish.auto_failed', null, 'FAILED', $code, $message);
            return [
                'attempted' => true,
                'ok' => false,
                'policy' => 'auto',
                'status' => 'error',
                'state' => 'failed',
                'url' => '',
                'reason' => $message,
                'entryId' => '',
                'code' => $code,
                'message' => $message,
                'retryable' => true,
            ];
        }
    }

    /**
     * 移除频道发布入口并重新应用映射。
     * $onlyAuto=true 只移除自动发布创建的入口（保留手动入口）；false 移除该频道全部入口（删除频道）。
     * $forceApply=true 即使没有入口可删也重新应用（策略切换/删除历史频道时移除派生映射）。
     *
     * @return array<string,mixed>
     */
    private function removePublishEntriesForChannel(string $channel, bool $onlyAuto, bool $forceApply = false): array
    {
        return $this->withPublishLock(fn (): array => $this->removePublishEntriesForChannelLocked($channel, $onlyAuto, $forceApply));
    }

    private function removePublishEntriesForChannelLocked(string $channel, bool $onlyAuto, bool $forceApply = false): array
    {
        $registry = $this->publishRegistry();
        $all = $registry->all();
        $removed = [];
        $kept = [];
        foreach ($all as $entry) {
            $isChannel = (string)($entry['channel'] ?? '') === $channel;
            $isAuto = !empty($entry['auto_publish']);
            if ($isChannel && (!$onlyAuto || $isAuto)) {
                $removed[] = $entry;
            } else {
                $kept[] = $entry;
            }
        }
        if ($removed === [] && !$forceApply) {
            return ['removed' => 0, 'applied' => false, 'ids' => []];
        }
        if ($removed === [] && !$registry->hasPublishState()) {
            // 从未配置/应用过发布（无 publish.json 状态）：无需为一向不存在的映射触发站点应用，
            // 避免删除普通频道时因发布组件缺失而失败。
            return ['removed' => 0, 'applied' => false, 'ids' => []];
        }
        $registry->save($kept);
        try {
            $applied = $this->applyPublishMapping();
        } catch (\Throwable $e) {
            // 同步清理失败：恢复入口并把失败落到 mapping_state/入口 apply_state，
            // 不能只留事件（否则刷新后 policy=none 仍显示 process_only、无原因无重试）。
            $registry->save($all);
            $code = $e instanceof ControlError ? $e->errorCode : 'publish.apply_failed';
            $message = $e->getMessage();
            $removedIds = [];
            foreach ($removed as $removedEntry) {
                $removedIds[(string)($removedEntry['id'] ?? '')] = true;
            }
            $marked = [];
            foreach ($all as $entry) {
                if (isset($removedIds[(string)($entry['id'] ?? '')])) {
                    $entry['apply_state'] = 'failed';
                    $entry['apply_error'] = $message;
                }
                $marked[] = $entry;
            }
            $registry->save($marked);
            $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
            $registry->saveMappingState([
                'applied' => false,
                'pending' => false,
                'at' => time(),
                'error' => $message,
                'error_code' => $code,
                'stream_port' => (int)($settings['port'] ?? 0),
                'stream_site' => '',
                'groups' => 0,
            ]);
            throw $e;
        }
        $finalizerError = trim((string)($applied['apply']['finalizer_error'] ?? ''));
        if ($finalizerError !== '') {
            // finalizer 启动失败：入口已移除但映射未生效，回滚入口并标失败，返回错误供调用方重试。
            $removedIds = [];
            foreach ($removed as $removedEntry) {
                $removedIds[(string)($removedEntry['id'] ?? '')] = true;
            }
            $marked = [];
            foreach ($all as $entry) {
                if (isset($removedIds[(string)($entry['id'] ?? '')])) {
                    $entry['apply_state'] = 'failed';
                    $entry['apply_error'] = $finalizerError;
                }
                $marked[] = $entry;
            }
            $registry->save($marked);
            $this->store->addEvent(null, $channel, 'publish.apply_failed', 'applying', 'failed', 'control', 'code=publish.apply_failed ' . $finalizerError);
            throw new ControlError('publish.apply_failed', $finalizerError, 500);
        }
        return [
            'removed' => count($removed),
            'applied' => true,
            'ids' => array_values(array_map(static fn (array $e): string => (string)($e['id'] ?? ''), $removed)),
            'apply' => $applied['apply'] ?? [],
        ];
    }

    /**
     * 手动重试/立即发布频道（详情页“发布/重试发布”）。策略必须为 auto。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function publishChannelNow(array $payload): array
    {
        $channel = $this->safeChannelName((string)($payload['channel'] ?? ''));
        $path = $this->tvlistPath($channel);
        if (!is_file($path)) {
            throw new ControlError('config.not_found', "频道配置不存在: {$channel}", 404);
        }
        try {
            $config = (new ConfigLoader())->loadFile($path);
        } catch (\Throwable $e) {
            throw new ControlError('config.invalid', '频道配置不可用: ' . $e->getMessage(), 422);
        }
        $channelId = $this->channelIdFor($channel);
        if ($this->channelPublishPolicy($config) === 'none') {
            // policy=none 的重试发布 = 重试清理自动入口并重新应用（保留手动入口），不创建自动映射。
            try {
                $removed = $this->removePublishEntriesForChannel($channel, true, true);
                return [
                    'attempted' => true, 'ok' => true, 'policy' => 'none',
                    'status' => 'unpublished', 'state' => 'process_only', 'url' => '', 'reason' => '',
                    'entryId' => '', 'removed' => (int)($removed['removed'] ?? 0),
                    'message' => '已重新应用：只处理，不发布', 'channel' => $channel,
                ];
            } catch (\Throwable $e) {
                $code = $e instanceof ControlError ? $e->errorCode : 'publish.auto_failed';
                $message = $e->getMessage();
                $this->store->addEvent(null, $channel, 'publish.auto_failed', null, 'FAILED', $code, $message);
                if ($e instanceof ControlError) {
                    throw $e;
                }
                throw new ControlError('publish.auto_failed', $message, 500);
            }
        }
        try {
            return $this->autoPublishChannel($channel, $config, $channelId, 'retry') + ['channel' => $channel];
        } catch (\Throwable $e) {
            $code = $e instanceof ControlError ? $e->errorCode : 'publish.auto_failed';
            $message = $e->getMessage();
            $this->store->addEvent(null, $channel, 'publish.auto_failed', null, 'FAILED', $code, $message);
            if ($e instanceof ControlError) {
                throw $e;
            }
            throw new ControlError('publish.auto_failed', $message, 500);
        }
    }

    /**
     * 自动入口的访问策略：只沿用旧自动入口自身已保存的策略，避免手动入口策略写回后丢失原例外；
     * 手动入口的显式策略由 PublishMapping::mappingEntries 派生层优先处理。新建自动入口默认 public。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed>|null $previousAuto
     * @return array{access:string,allow:list<string>,deny:list<string>}
     */
    private function publishAccessPolicyFor(string $channel, string $channelId, string $target, array $entries, ?array $previousAuto): array
    {
        // 2026-12-28（QA）：自动入口优先保留自身已保存的策略（如 intranet/custom 例外）；
        // 手动入口的显式策略由 PublishMapping::mappingEntries 派生层优先使用，不再复制写回自动入口。
        // 只有从未保存过策略的新自动入口才使用 public 默认值。
        $source = $previousAuto;
        if (!is_array($source)) {
            return ['access' => 'public', 'allow' => [], 'deny' => []];
        }
        return [
            'access' => in_array((string)($source['access'] ?? 'public'), ['public', 'intranet', 'custom', 'inherit'], true)
                ? (string)($source['access'] ?? 'public') : 'public',
            'allow' => is_array($source['allow'] ?? null) ? array_values($source['allow']) : [],
            'deny' => is_array($source['deny'] ?? null) ? array_values($source['deny']) : [],
        ];
    }

    /**
     * 2026-12-28（QA）：手动入口的访问策略只在派生层优先（PublishMapping::mappingEntries），
     * 不再复制写回自动入口。旧实现把手动 public 写进自动入口后，删除手动入口无法恢复原有
     * intranet/custom 例外（Aodhd 类频道会被永久公开）。保留方法以兼容既有调用点。
     */
    private function recomputeAutoAccess(string $channel): void
    {
        // 自动入口自身 access/allow/deny 保持不变；新建自动入口默认 public 由调用方决定。
    }
    /**
     * 自动创建/更新频道发布入口（默认前缀 + channel_id）并应用站点映射。
     * 失败时恢复原发布入口（不留下半写配置）。
     *
     * @return array<string,mixed>
     */
    private function autoPublishChannel(
        string $channel,
        \Streaming\Contract\ChannelConfig $config,
        string $channelId,
        string $source = 'save',
    ): array {
        return $this->withPublishLock(fn (): array => $this->autoPublishChannelLocked($channel, $config, $channelId, $source));
    }

    private function autoPublishChannelLocked(
        string $channel,
        \Streaming\Contract\ChannelConfig $config,
        string $channelId,
        string $source = 'save',
    ): array {
        if ($this->channelPublishPolicy($config) !== 'auto') {
            throw new ControlError('publish.policy_none', '当前频道发布策略为“只处理，不发布”；请在高级配置改为“自动发布”后保存', 409);
        }
        if (!\Streaming\Kernel\ChannelId::isValid($channelId)) {
            throw new ControlError('publish.invalid', "频道 ID 不可用于发布: {$channelId}", 422);
        }
        $registry = $this->publishRegistry();
        $wasSuppressed = !empty($registry->suppressedChannels()[$channel]);
        $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
        $appConfig = [
            'paths' => is_array($this->config['paths'] ?? null) ? $this->config['paths'] : [],
            'storage' => is_array($this->config['storage'] ?? null) ? $this->config['storage'] : [],
        ];
        $exposure = \Streaming\Kernel\PublishMapping::exposureForChannel($appConfig, $settings, $channelId, $config->data);
        $targets = \Streaming\Kernel\PublishMapping::outputs($appConfig, $config->data, $channelId, $settings);
        $defaultBase = \Streaming\Kernel\PublishSettings::basePath((string)$settings['defaultPath'], $channelId);
        $chosen = null;
        $chosenUrl = '';
        foreach ((array)($exposure['outputs'] ?? []) as $index => $outExp) {
            if (empty($outExp['exposed']) || empty($outExp['urls'])) {
                continue;
            }
            foreach ((array)$outExp['urls'] as $candidateUrl) {
                if (str_starts_with((string)$candidateUrl, $defaultBase . '/')) {
                    $chosen = (int)$index;
                    $chosenUrl = (string)$candidateUrl;
                    break 2;
                }
            }
            if ($chosen === null) {
                $chosen = (int)$index;
                $chosenUrl = (string)$outExp['urls'][0];
            }
        }
        if ($chosen === null || !is_array($targets[$chosen] ?? null)) {
            $message = !empty($exposure['custom'])
                ? '输出目录不在服务访问映射根内（未暴露），无法自动发布；请把输出目录改为跟随服务访问或映射根内目录'
                : '没有可发布的 HLS/DASH 输出，无法自动发布';
            throw new ControlError('publish.no_output', $message, 422);
        }
        $outExp = $exposure['outputs'][$chosen];
        $outInfo = $targets[$chosen];
        $kind = strtoupper((string)($outExp['kind'] ?? 'HLS'));
        $suffix = $kind === 'DASH' ? 'manifest.mpd' : (!empty($outInfo['abr']) ? 'master.m3u8' : 'playlist.m3u8');
        $path = str_ends_with($chosenUrl, '/' . $suffix)
            ? substr($chosenUrl, 0, -strlen('/' . $suffix))
            : $defaultBase;
        $entries = $registry->all();
        $previous = null;
        foreach ($entries as $entry) {
            if ((string)($entry['channel'] ?? '') === $channel && !empty($entry['auto_publish'])) {
                $previous = $entry;
                break;
            }
        }
        // 2026-12-28（QA）：自动入口沿用自身已保存的策略（intranet/custom 例外不被手动入口覆盖）；
        // 手动入口由派生层优先使用；新建自动入口默认 public。
        $policy = $this->publishAccessPolicyFor($channel, $channelId, (string)($outExp['target'] ?? ''), $entries, $previous);
        $entry = [
            'id' => (string)($previous['id'] ?? ('auto-' . substr(sha1($channel . '|' . $path . '|' . $outExp['name'] . '|' . $kind), 0, 12))),
            'channel' => $channel,
            'channel_id' => $channelId,
            'output' => (string)($outExp['name'] ?? ''),
            'kind' => $kind,
            'mode' => 'frampp-subpath',
            'path' => $path,
            'port' => 0,
            'url' => $chosenUrl,
            'target' => (string)($outExp['target'] ?? ''),
            'segment' => (string)($outInfo['segment'] ?? ''),
            'access' => $policy['access'],
            'allow' => $policy['allow'],
            'deny' => $policy['deny'],
            'status' => 'pending',
            'auto_publish' => true,
            'apply_state' => 'applying',
            'apply_error' => '',
            'updated_at' => time(),
        ];
        $registry->clearAutoSuppression($channel);
        $registry->upsert($entry);
        try {
            $applied = $this->applyPublishMapping();
        } catch (\Throwable $e) {
            if ($previous !== null) {
                $registry->upsert($previous);
            } else {
                $registry->delete($entry['id']);
            }
            if ($wasSuppressed) {
                $registry->suppressAuto($channel);
            }
            throw $e;
        }
        $finalizerError = trim((string)($applied['apply']['finalizer_error'] ?? ''));
        if ($finalizerError !== '') {
            // defer 已写入 pending/失败状态但 finalizer 启动失败：入口标失败并返回错误，不能报已发布。
            $entry['apply_state'] = 'failed';
            $entry['apply_error'] = $finalizerError;
            $entry['updated_at'] = time();
            $registry->upsert($entry);
            $this->store->addEvent(null, $channel, 'publish.auto_failed', null, 'FAILED', 'publish.apply_failed', $finalizerError);
            return [
                'attempted' => true,
                'ok' => false,
                'policy' => 'auto',
                'status' => 'error',
                'reason' => $finalizerError,
                'state' => 'failed',
                'pending' => false,
                'channel' => $channel,
                'entryId' => $entry['id'],
                'entry' => [
                    'id' => $entry['id'],
                    'path' => $path,
                    'url' => $chosenUrl,
                    'target' => $entry['target'],
                    'output' => $entry['output'],
                    'kind' => $kind,
                    'auto_publish' => true,
                ],
                'url' => $chosenUrl,
                'code' => 'publish.apply_failed',
                'message' => $finalizerError,
                'retryable' => true,
            ];
        }
        $pending = !empty($applied['apply']['pending']);
        $currentEntry = $registry->find((string)$entry['id']);
        if (is_array($currentEntry) && in_array((string)($currentEntry['apply_state'] ?? ''), ['applied', 'failed'], true)) {
            // finalizer 已在本次请求内先完成：保留其终态，不覆盖回 applying。
            $entry = array_merge($entry, $currentEntry);
            $pending = (string)($currentEntry['apply_state'] ?? '') === 'applying';
        } else {
            $entry['applied_at'] = time();
            $entry['apply_mode'] = (string)($applied['apply']['mode'] ?? '');
            $entry['apply_state'] = $pending ? 'applying' : 'applied';
            $registry->upsert($entry);
        }
        $this->store->addEvent(
            null,
            $channel,
            'publish.auto_published',
            null,
            $entry['apply_state'],
            $source,
            'id=' . $entry['id'] . ' path=' . $path . ' url=' . $chosenUrl
        );
        $failed = ($entry['apply_state'] ?? '') === 'failed';
        return [
            'attempted' => true,
            'ok' => !$failed,
            'policy' => 'auto',
            'status' => $failed ? 'error' : ($pending ? 'publishing' : 'published'),
            'reason' => $failed ? (string)($entry['apply_error'] ?? '') : '',
            'state' => $entry['apply_state'],
            'pending' => $pending,
            'channel' => $channel,
            'entryId' => $entry['id'],
            'entry' => [
                'id' => $entry['id'],
                'path' => $path,
                'url' => $chosenUrl,
                'target' => $entry['target'],
                'output' => $entry['output'],
                'kind' => $kind,
                'auto_publish' => true,
            ],
            'url' => $chosenUrl,
        ];
    }

    /**
     * 删除频道配置：归档到 tvlist/.archive，随后对账停止任务。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function deleteConfig(array $payload): array
    {
        $channel = $this->safeChannelName((string)($payload['channel'] ?? ''));
        $path = $this->tvlistPath($channel);
        if (!is_file($path)) {
            throw new ControlError('config.not_found', "配置不存在: {$channel}", 404);
        }

        $archiveDir = dirname($path) . DIRECTORY_SEPARATOR . '.archive';
        if (!is_dir($archiveDir) && !@mkdir($archiveDir, 0700, true) && !is_dir($archiveDir)) {
            throw new ControlError('config.archive_failed', '无法创建归档目录', 500);
        }
        $deletedConfig = $this->channelConfig($channel);
        // 2026-12-28：删除前先取最终 channel_id（归档后 tvlist 已不在，仍可从状态库/原始配置确定）。
        $deletedId = $this->channelIdOf($channel);
        // 2026-12-24：先停止全部实例，确认停稳后再归档；仍有实例时保留配置与产物，可重试。
        $this->store->setDesiredState($channel, 'off');
        $stopResult = $this->supervisor->stopChannel($channel);
        $stuck = array_values(array_filter(
            array_map('strval', (array)($stopResult['stuck'] ?? [])),
            static fn (string $item): bool => $item !== ''
        ));
        if ($stuck !== []) {
            throw new ControlError(
                'config.delete_busy',
                '仍有实例未停止（' . implode('、', $stuck) . '），配置已保留，可重试',
                409
            );
        }
        $target = $this->archiveTarget($archiveDir, $channel);
        if (!@rename($path, $target)) {
            throw new ControlError('config.archive_failed', '归档配置文件失败', 500);
        }

        // 2026-12-24：归档成功后若清理步骤失败，配置已经不在 tvlist，不能再提示“配置已保留，可重试”；
        // 用独立错误码告诉界面“已归档但清理未完成”，避免重试删除得到 404。
        try {
            $this->store->setObservedState($channel, 'STOPPED');
            $this->store->addEvent(null, $channel, 'config.deleted', null, 'STOPPED', 'control', 'archive=' . basename($target));
            // 删除频道时同步清理源池记录（发布映射在后续对账/应用时随配置消失）。
            $this->store->syncSources($channel, []);
            // T4-80：频道删除时只删该频道的内存输出目录（follow/显式 storage.root 均按规划根清理）。
            if ($deletedConfig !== null) {
                foreach (\Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($this->config, $deletedConfig->data, $deletedId) as $memOut) {
                    \Streaming\Infrastructure\TmpfsManager::removeChannelDir($this->config, $memOut['mount'], $deletedId, (string)($memOut['root'] ?? ''));
                }
            }
            // 2026-12-31（1.0.5）：删除频道时清理该频道预览图片/空目录（共享目录跳过；失败不阻断主流程）。
            $previewCleanup = $this->cleanupPreviewsLifecycle(
                $channel,
                'delete',
                true,
                $deletedConfig !== null ? $deletedConfig->data : null,
                $deletedId
            );
            $summary = $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3));
            // 2026-12-25：删除频道自动移除该频道的发布入口并重新应用映射，使旧地址失效；
            // 没有自动入口的存量频道也要重新应用，清理由全局映射派生的 handle_path。
            $publishCleanup = $this->removePublishEntriesForChannel($channel, false, true);
        } catch (\Throwable $e) {
            throw new ControlError(
                'config.delete_partial',
                '配置已归档为 ' . basename($target) . '，但归档后的清理未完成：' . $e->getMessage()
                . '；频道配置已不在 tvlist，请刷新频道列表确认，不要重复删除',
                500
            );
        }

        return [
            'channel' => $channel,
            'archived_to' => $target,
            'reconcile' => $summary,
            'publish' => $publishCleanup,
            'preview_cleanup' => $previewCleanup,
            'channel_state' => $this->store->getChannel($channel),
        ];
    }

    /**
     * 2026-12-24：删除频道归档目标唯一化。同秒删除/重建/再删除时追加 -1、-2…，
     * 不覆盖已有归档（不再使用会静默覆盖的固定 <频道>.<YmdHis>.tvlist）。
     */
    private function archiveTarget(string $archiveDir, string $channel): string
    {
        $base = rtrim($archiveDir, '/\\') . DIRECTORY_SEPARATOR . $channel . '.' . date('YmdHis');
        $candidate = $base . '.tvlist';
        for ($i = 1; file_exists($candidate) || is_link($candidate); $i++) {
            if ($i > 9999) {
                throw new ControlError('config.archive_failed', '归档目录中同名归档过多，无法创建新归档', 500);
            }
            $candidate = $base . '-' . $i . '.tvlist';
        }
        return $candidate;
    }

    /**
     * @return array<string,mixed>
     */
    private function qualityCheck(string $channelName): array
    {
        $this->requireChannel($channelName);
        $engine = new QualityEngine(
            $this->store,
            new QualityProbe((string)($this->config['ffprobe'] ?? 'ffprobe')),
            new ConfigLoader(),
            (string)$this->config['paths']['tvlist'],
        );

        try {
            $result = $engine->checkChannel($channelName);
        } catch (\RuntimeException $e) {
            throw new ControlError('quality.unavailable', $e->getMessage(), 422);
        }

        return ['channel' => $channelName, 'result' => $result];
    }

    private function streamTools(): \Streaming\Kernel\StreamTools
    {
        return \Streaming\Kernel\App::streamTools($this->config);
    }

    /**
     * @return array<string,mixed>
     */
    private function toolsStatus(): array
    {
        $tools = $this->streamTools();
        return ['tools' => $tools->status(), 'items' => $tools->describe()];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function toolsCapture(array $payload): array
    {
        $iface = (string)($payload['iface'] ?? '');
        $seconds = (int)($payload['seconds'] ?? 30);
        try {
            return $this->streamTools()->captureUdp($iface, $seconds);
        } catch (\RuntimeException $e) {
            throw new ControlError('tools.unavailable', $e->getMessage(), 422);
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function toolsProbe(array $payload): array
    {
        $target = trim((string)($payload['target'] ?? ''));
        if ($target === '') {
            throw new ControlError('tools.invalid', '解析目标不能为空', 422);
        }
        try {
            return $this->streamTools()->probeStream($target);
        } catch (\RuntimeException $e) {
            throw new ControlError('tools.unavailable', $e->getMessage(), 422);
        }
    }

    /**
     * 新建编码参数 v1（名称已存在则拒绝）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function createProfile(array $payload): array
    {
        $name = $this->safeProfileName((string)($payload['name'] ?? ''));
        $data = $payload['profile'] ?? null;
        if (!is_array($data)) {
            throw new ControlError('profile.invalid', 'profile 必须是对象', 422);
        }
        if ($this->profileRegistry()->versions($name) !== []) {
            throw new ControlError('profile.exists', "编码参数已存在: {$name}", 409);
        }
        $data['name'] = $name;
        $data['version'] = 1;
        $this->writeProfile($name, 1, $data);
        return ['name' => $name, 'version' => 1, 'reference' => "{$name}@1"];
    }

    /**
     * 生成新版本 v<N+1>（版本不可变，只追加）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function newProfileVersion(array $payload): array
    {
        $name = $this->safeProfileName((string)($payload['name'] ?? ''));
        $data = $payload['profile'] ?? null;
        if (!is_array($data)) {
            throw new ControlError('profile.invalid', 'profile 必须是对象', 422);
        }
        $versions = $this->profileRegistry()->versions($name);
        if ($versions === []) {
            throw new ControlError('profile.not_found', "编码参数不存在: {$name}", 404);
        }
        $next = max($versions) + 1;
        $data['name'] = $name;
        $data['version'] = $next;
        $this->writeProfile($name, $next, $data);
        return ['name' => $name, 'version' => $next, 'reference' => "{$name}@{$next}"];
    }

    /**
     * 删除编码参数版本或整个名称；被引用时拒绝。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function deleteProfile(array $payload): array
    {
        $name = $this->safeProfileName((string)($payload['name'] ?? ''));
        $version = isset($payload['version']) ? (int)$payload['version'] : null;
        $refs = $this->profileReferences()[$name] ?? [];

        if ($version !== null) {
            $pinned = "{$name}@{$version}";
            $blocking = array_values(array_filter($refs, static fn (string $r): bool => $r === $pinned || $r === $name));
            if ($blocking !== []) {
                throw new ControlError('profile.in_use', "版本 {$pinned} 仍被引用", 409);
            }
            $file = $this->profileDir($name) . '/v' . $version . '.json';
            if (!is_file($file)) {
                throw new ControlError('profile.not_found', "版本不存在: {$pinned}", 404);
            }
            @unlink($file);
            return ['name' => $name, 'version' => $version, 'deleted' => true];
        }

        if ($refs !== []) {
            throw new ControlError('profile.in_use', "编码参数 {$name} 仍被引用", 409);
        }
        $dir = $this->profileDir($name);
        foreach (glob($dir . '/v*.json') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
        return ['name' => $name, 'deleted' => true];
    }

    /**
     * 把某频道某个输出切换/钉到指定编码参数版本，复用配置保存管线（校验 + 原子写 + 对账）。
     * channel=all / all=true 时（T4-42）遍历所有引用该参数的频道输出，逐频道更新并滚动重启；
     * 返回每频道结果，部分失败不回滚已完成项。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function assignProfile(array $payload): array
    {
        $channel = trim((string)($payload['channel'] ?? ''));
        $output = trim((string)($payload['output'] ?? ''));
        $profile = trim((string)($payload['profile'] ?? ($payload['to'] ?? '')));
        $all = (bool)($payload['all'] ?? false) || strtolower($channel) === 'all';
        if ($profile === '' || (!$all && $output === '')) {
            throw new ControlError('profile.invalid', '需要频道与输出（或选择全部频道）', 422);
        }
        try {
            $resolved = $this->profileRegistry()->resolve($profile);
        } catch (\Throwable $e) {
            throw new ControlError('profile.not_found', $e->getMessage(), 404);
        }
        $reference = (string)($resolved['reference'] ?? $profile);

        if (!$all) {
            $saved = $this->assignChannelOutputs($this->safeChannelName($channel), [$output], $reference, (string)($payload['if_digest'] ?? ''));
            return ['channel' => $channel, 'output' => $output, 'profile' => $reference, 'save' => $saved];
        }

        $name = preg_replace('/@\d+$/', '', $reference) ?? $reference;
        $groups = [];
        foreach ($this->profileAssignments($name) as $row) {
            $groups[$row['channel']][] = $row['output'];
        }
        $results = [];
        $updated = 0;
        $failed = 0;
        foreach ($groups as $targetChannel => $targetOutputs) {
            try {
                $saved = $this->assignChannelOutputs((string)$targetChannel, $targetOutputs, $reference, (string)($payload['if_digest'] ?? ''));
                $updated += count($targetOutputs);
                $results[] = [
                    'channel' => $targetChannel,
                    'outputs' => $targetOutputs,
                    'ok' => true,
                    'digest' => (string)($saved['digest'] ?? ''),
                ];
            } catch (\Throwable $e) {
                $failed++;
                $results[] = [
                    'channel' => $targetChannel,
                    'outputs' => $targetOutputs,
                    'ok' => false,
                    'code' => $e instanceof ControlError ? $e->errorCode : 'internal',
                    'message' => $e->getMessage(),
                ];
            }
        }
        return [
            'channel' => 'all',
            'profile' => $reference,
            'updated' => $updated,
            'failed' => $failed,
            'results' => $results,
        ];
    }

    /**
     * 同一频道内批量替换输出引用，只落盘一次；输出可用名称或数字索引指定。
     *
     * @param list<string> $outputs
     * @return array<string,mixed>
     */
    private function assignChannelOutputs(string $channel, array $outputs, string $reference, string $ifDigest = ''): array
    {
        $path = $this->tvlistPath($channel);
        if (!is_file($path)) {
            throw new ControlError('config.not_found', "配置不存在: {$channel}", 404);
        }
        $raw = (string)file_get_contents($path);
        $lines = preg_split('/\r\n|\n|\r/', $raw) ?: [];

        $indexes = [];
        foreach ($outputs as $output) {
            $index = ctype_digit((string)$output) ? (int)$output : null;
            if ($index === null) {
                foreach ($lines as $line) {
                    if (preg_match('/^#outputs\.(\d+)\.name\s+(.+)$/', trim($line), $m) === 1 && trim($m[2]) === (string)$output) {
                        $index = (int)$m[1];
                        break;
                    }
                }
            }
            if ($index === null) {
                throw new ControlError('output.not_found', "输出不存在: {$output}", 404);
            }
            $indexes[] = $index;
        }

        foreach (array_values(array_unique($indexes)) as $index) {
            $changed = false;
            foreach ($lines as $i => $line) {
                if (preg_match('/^#outputs\.' . $index . '\.profile\s+/', trim($line)) === 1) {
                    $lines[$i] = '#outputs.' . $index . '.profile ' . $reference;
                    $changed = true;
                    break;
                }
            }
            if (!$changed) {
                $lines[] = '#outputs.' . $index . '.profile ' . $reference;
            }
        }
        $newRaw = implode("\n", $lines) . "\n";

        return $this->saveConfig([
            'channel' => $channel,
            'raw' => $newRaw,
            'if_digest' => $ifDigest,
            'force' => false,
        ]);
    }

    /**
     * 列出引用某编码参数（按名称）的频道输出，供「全部频道」切换使用。
     *
     * @return list<array{channel:string,output:string,reference:string}>
     */
    private function profileAssignments(string $name): array
    {
        $rows = [];
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles((string)$this->config['paths']['tvlist']) as $file) {
            $channel = basename($file, '.tvlist');
            $names = [];
            $profiles = [];
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $trimmed = trim($line);
                if (preg_match('/^#outputs\.(\d+)\.name\s+(.+)$/', $trimmed, $m) === 1) {
                    $names[(int)$m[1]] = trim($m[2]);
                }
                if (preg_match('/^#outputs\.(\d+)\.profile\s+(.+)$/', $trimmed, $m) === 1) {
                    $profiles[(int)$m[1]] = trim($m[2]);
                }
            }
            foreach ($profiles as $index => $reference) {
                if ((preg_replace('/@\d+$/', '', $reference) ?? $reference) !== $name) {
                    continue;
                }
                $rows[] = [
                    'channel' => $channel,
                    'output' => (string)($names[$index] ?? $index),
                    'reference' => $reference,
                ];
            }
        }
        return $rows;
    }

    /**
     * 保存运行设置到 config/runtime.json（白名单 + 范围校验 + 原子写）。
     * 守护进程在下次启动时经 App::load() 合并生效；当前进程不热更新。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function saveSettings(array $payload): array
    {
        $incoming = $payload['runtime'] ?? null;
        $toolsIncoming = $payload['tools'] ?? null;
        $hasRuntime = is_array($incoming) && $incoming !== [];
        $hasTools = is_array($toolsIncoming) && $toolsIncoming !== [];
        if (!$hasRuntime && !$hasTools) {
            throw new ControlError('settings.invalid', '缺少 runtime 或 tools 设置', 422);
        }

        $dir = (string)($this->config['paths']['config'] ?? '');
        if ($dir === '') {
            throw new ControlError('settings.write_failed', '未配置 config 目录', 500);
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $runtime = null;
        if ($hasRuntime) {
            $ranges = [
                'tick_ms' => [100, 60000],
                'max_spawn_per_cycle' => [0, 64],
                'log_keep_days' => [1, 365],
                'log_max_bytes_per_channel' => [1048576, 1099511627776],
                // W66：过期切片兜底清理间隔（秒），0 关闭。
                'segment_sweep_seconds' => [0, 86400],
            ];
            $runtime = is_array($this->config['runtime'] ?? null) ? $this->config['runtime'] : [];
            // 先读盘上的已有设置再合并：只改枚举键时不会把之前保存的数值设置冲回默认。
            $runtimePath = rtrim($dir, '/\\') . '/runtime.json';
            $existing = is_file($runtimePath) ? json_decode((string)@file_get_contents($runtimePath), true) : null;
            if (is_array($existing) && is_array($existing['runtime'] ?? null)) {
                $runtime = \Streaming\Kernel\App::mergeRuntimeOverrides(['runtime' => $runtime], $dir)['runtime'];
            }
            // 字符串枚举键（非数值）：非法值 422，不静默回落。
            $enums = [
                'log_ffmpeg_level' => \Streaming\Contract\RuntimeContext::FFMPEG_LOG_LEVELS,
            ];
            foreach ($incoming as $key => $value) {
                if (isset($enums[$key])) {
                    $level = is_string($value) ? strtolower(trim($value)) : '';
                    if (!in_array($level, $enums[$key], true)) {
                        throw new ControlError(
                            'settings.invalid',
                            "{$key} 只能是 " . implode('/', $enums[$key]),
                            422
                        );
                    }
                    $runtime[$key] = $level;
                    continue;
                }
                // T4-77：log_ffmpeg_full 必须是 JSON 布尔（非 bool 422，不静默转换）。
                if ($key === 'log_ffmpeg_full') {
                    if (!is_bool($value)) {
                        throw new ControlError('settings.invalid', 'log_ffmpeg_full 必须是布尔值 true/false', 422);
                    }
                    $runtime[$key] = $value;
                    continue;
                }
                if (!isset($ranges[$key])) {
                    throw new ControlError('settings.invalid', "不允许修改: {$key}", 422);
                }
                // W66：切片兜底清理间隔允许 off 关闭（落盘为 0）。
                if ($key === 'segment_sweep_seconds' && is_string($value)
                    && in_array(strtolower(trim($value)), ['off', 'false', 'disabled', 'no'], true)) {
                    $value = 0;
                }
                if (!is_numeric($value)) {
                    throw new ControlError('settings.invalid', "{$key} 必须是数字", 422);
                }
                $int = (int)$value;
                [$min, $max] = $ranges[$key];
                if ($int < $min || $int > $max) {
                    throw new ControlError('settings.invalid', "{$key} 超出范围 {$min}-{$max}", 422);
                }
                $runtime[$key] = $int;
            }

            $path = rtrim($dir, '/\\') . '/runtime.json';
            $json = json_encode(['runtime' => $runtime, 'updated_at' => time()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $tmp = $path . '.staging-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, (string)$json) === false) {
                throw new ControlError('settings.write_failed', '写入设置暂存文件失败', 500);
            }
            $ok = @rename($tmp, $path);
            if (!$ok) {
                @unlink($path);
                $ok = @rename($tmp, $path);
            }
            if (!$ok) {
                @unlink($tmp);
                throw new ControlError('settings.write_failed', '替换设置文件失败', 500);
            }
        }

        $tools = null;
        if ($hasTools) {
            $allowed = ['ffmpeg', 'ffprobe', 'tcpdump', 'tshark', 'ip'];
            $toolsFile = rtrim($dir, '/\\') . '/tools.json';
            $tools = [];
            if (is_file($toolsFile)) {
                $existingData = json_decode((string)@file_get_contents($toolsFile), true);
                if (is_array($existingData) && is_array($existingData['tools'] ?? null)) {
                    foreach ($allowed as $key) {
                        if (is_string($existingData['tools'][$key] ?? null)) {
                            $tools[$key] = (string)$existingData['tools'][$key];
                        }
                    }
                }
            }
            foreach ($toolsIncoming as $key => $value) {
                if (!in_array($key, $allowed, true)) {
                    throw new ControlError('settings.invalid', "不允许修改: {$key}", 422);
                }
                if (!is_string($value)) {
                    throw new ControlError('settings.invalid', "{$key} 路径必须是字符串", 422);
                }
                $value = trim($value);
                if (strlen($value) > 512 || str_contains($value, "\n") || str_contains($value, "\r") || str_contains($value, "\0")) {
                    throw new ControlError('settings.invalid', "{$key} 路径无效", 422);
                }
                $tools[$key] = $value;
            }

            $json = json_encode(['tools' => $tools, 'updated_at' => time()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $tmp = $toolsFile . '.staging-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, (string)$json) === false) {
                throw new ControlError('settings.write_failed', '写入工具设置暂存文件失败', 500);
            }
            $ok = @rename($tmp, $toolsFile);
            if (!$ok) {
                @unlink($toolsFile);
                $ok = @rename($tmp, $toolsFile);
            }
            if (!$ok) {
                @unlink($tmp);
                throw new ControlError('settings.write_failed', '替换工具设置文件失败', 500);
            }
        }

        $result = ['note' => '下次启动 transcoderd 后生效'];
        if ($runtime !== null) {
            $result['runtime'] = $runtime;
            $result['path'] = rtrim($dir, '/\\') . '/runtime.json';
        }
        if ($tools !== null) {
            $result['tools'] = $tools;
        }
        return $result;
    }

    /**
     * 轮换 API 访问令牌（T4-50b）：写 var/state/api-token.txt（0600），旧令牌立即失效。
     *
     * @return array<string,mixed>
     */
    private function rotateToken(): array
    {
        $source = (string)($this->config['api']['token_source'] ?? '');
        if ($source === 'env') {
            throw new ControlError('token.env', '当前令牌来自环境变量，请在环境变量中更新后重启服务', 422);
        }
        $file = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\') . '/var/state/api-token.txt';
        try {
            $token = \Streaming\Kernel\ApiToken::rotate($file);
        } catch (\RuntimeException $e) {
            throw new ControlError('token.write_failed', '令牌轮换失败，请检查数据目录权限', 500);
        }
        return ['token' => $token, 'source' => 'file', 'note' => '旧令牌已失效，请更新调用方'];
    }

    /**
     * 创建 API Key（BL-10，2026-12-30）：只落库哈希/前缀，明文只在本次响应返回一次。
     * 审计由 handle() 统一记录（不含明文）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function createApiKey(array $payload): array
    {
        $name = trim((string)($payload['name'] ?? ''));
        if ($name === '') {
            throw new ControlError('apikey.name_invalid', 'API Key 名称必填', 422);
        }
        $nameLength = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
        if ($nameLength > \Streaming\Kernel\ApiKey::MAX_NAME_LENGTH) {
            throw new ControlError('apikey.name_invalid', 'API Key 名称不能超过 ' . \Streaming\Kernel\ApiKey::MAX_NAME_LENGTH . ' 个字符', 422);
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new ControlError('apikey.name_invalid', 'API Key 名称包含非法控制字符', 422);
        }
        $scopes = \Streaming\Kernel\ApiKey::normalizeScopes($payload['scopes'] ?? null);
        if ($scopes === null) {
            throw new ControlError('apikey.scope_invalid', '仅支持 scope: ' . implode(', ', \Streaming\Kernel\ApiKey::SCOPES), 422);
        }
        $expiry = $this->apiKeyExpiryFromPayload($payload)['expires_at'];
        $createdBy = trim((string)($payload['created_by'] ?? ''));
        if (strlen($createdBy) > 120) {
            $createdBy = substr($createdBy, 0, 120);
        }
        $issued = \Streaming\Kernel\ApiKey::issue();
        // 上限检查与插入放在同一事务内，避免并发创建突破 MAX_KEYS。
        $row = $this->store->transaction(function () use ($issued, $name, $scopes, $expiry, $createdBy): array {
            if ($this->store->countActiveApiKeys() >= \Streaming\Kernel\ApiKey::MAX_KEYS) {
                throw new ControlError(
                    'apikey.limit',
                    'API Key 数量已达上限（' . \Streaming\Kernel\ApiKey::MAX_KEYS . ' 个有效 Key）',
                    422
                );
            }
            return $this->store->createApiKey(
                $issued['id'],
                $name,
                $issued['prefix'],
                $issued['hash'],
                $scopes,
                $expiry,
                $createdBy
            );
        });
        return [
            'key' => $issued['key'],
            'api_key' => \Streaming\Kernel\ApiKey::publicRow($row),
            'note' => '密钥仅显示一次，请立即复制保存；服务器只保存哈希',
        ];
    }

    /**
     * 轮换 API Key：同一 Key ID 立即换新密钥，旧明文立即失效。
     * 有效期规则（2026-12-30 收尾）：未显式提供正的 expires_in_days/expires_at 时保留原过期时间，
     * 不得静默清除或延长；原 Key 已过期时必须显式提供新的有效期，否则 422。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function rotateApiKey(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        if (preg_match('/^[a-f0-9]{8}$/', $id) !== 1) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        $row = $this->store->getApiKey($id);
        if ($row === null) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        if ((int)($row['revoked_at'] ?? 0) > 0) {
            throw new ControlError('apikey.revoked', 'API Key 已吊销，无法轮换', 409);
        }
        $expiryInfo = $this->apiKeyExpiryFromPayload($payload);
        if ($expiryInfo['provided']) {
            $expiry = $expiryInfo['expires_at'];
        } else {
            // 保留原有效期：原无过期仍无过期，原有过期时间（含已过期）原样保留。
            $current = (int)($row['expires_at'] ?? 0);
            $expiry = $current > 0 ? $current : null;
            if ($expiry !== null && $expiry <= time()) {
                throw new ControlError(
                    'apikey.expiry_invalid',
                    '已过期 Key 轮换必须提供新的有效期（expires_in_days 或 expires_at）',
                    422
                );
            }
        }
        $issued = \Streaming\Kernel\ApiKey::issue($id);
        // 已过期/非有效 Key 轮换后若变为有效，必须复查有效 Key 上限，防止绕过 MAX_KEYS；
        // 检查与更新放在同一事务内，避免并发轮换突破上限（2026-12-30 QA）。
        $ok = $this->store->transaction(function () use ($id, $row, $issued, $expiry): bool {
            if (\Streaming\Kernel\ApiKey::status($row) !== 'active'
                && $this->store->countActiveApiKeys() >= \Streaming\Kernel\ApiKey::MAX_KEYS
            ) {
                throw new ControlError(
                    'apikey.limit',
                    'API Key 数量已达上限（' . \Streaming\Kernel\ApiKey::MAX_KEYS . ' 个有效 Key）',
                    422
                );
            }
            return $this->store->rotateApiKey($id, $issued['prefix'], $issued['hash'], $expiry, true);
        });
        if (!$ok) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        return [
            'key' => $issued['key'],
            'api_key' => \Streaming\Kernel\ApiKey::publicRow($this->store->getApiKey($id) ?? []),
            'note' => '旧密钥已立即失效，新密钥仅显示一次，请立即复制保存',
        ];
    }

    /**
     * 吊销 API Key：立即失效，密钥材料保留哈希但不再可用于认证。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function revokeApiKey(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        if (preg_match('/^[a-f0-9]{8}$/', $id) !== 1) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        $row = $this->store->getApiKey($id);
        if ($row === null) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        $this->store->revokeApiKey($id);
        return ['api_key' => \Streaming\Kernel\ApiKey::publicRow($this->store->getApiKey($id) ?? [])];
    }

    /**
     * 删除 API Key 记录（已吊销或不再需要的 Key）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function deleteApiKey(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        if (preg_match('/^[a-f0-9]{8}$/', $id) !== 1) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        if (!$this->store->deleteApiKey($id)) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        return ['id' => $id, 'deleted' => true];
    }

    /**
     * 记录 API Key 最近使用时间（每次认证成功后由 HTTP 层触发；不写审计，避免按调用量膨胀）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function touchApiKey(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        if (preg_match('/^[a-f0-9]{8}$/', $id) !== 1) {
            throw new ControlError('apikey.not_found', 'API Key 不存在', 404);
        }
        $row = $this->store->getApiKey($id);
        if ($row === null || (int)($row['revoked_at'] ?? 0) > 0) {
            throw new ControlError('apikey.not_found', 'API Key 不存在或已吊销', 404);
        }
        $this->store->touchApiKeyLastUsed($id);
        return ['id' => $id];
    }

    /**
     * 解析 API Key 有效期：expires_in_days（1..3650）或 expires_at（必须晚于当前时间）。
     * `provided=false` 表示未显式提供“正的有效期”：创建时为永久，轮换时保留原值；
     * 显式 `expires_in_days=0`/空视为未提供（轮换不清除原有效期）。
     *
     * @param array<string,mixed> $payload
     * @return array{provided:bool,expires_at:?int}
     */
    private function apiKeyExpiryFromPayload(array $payload): array
    {
        $now = time();
        if (array_key_exists('expires_at', $payload) && $payload['expires_at'] !== null && $payload['expires_at'] !== '') {
            $raw = $payload['expires_at'];
            if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
                throw new ControlError('apikey.expiry_invalid', 'expires_at 必须是 Unix 时间戳（秒）', 422);
            }
            $ts = (int)$raw;
            if ($ts <= $now) {
                throw new ControlError('apikey.expiry_invalid', '过期时间必须晚于当前时间', 422);
            }
            if ($ts > $now + \Streaming\Kernel\ApiKey::MAX_EXPIRY_DAYS * 86400) {
                throw new ControlError('apikey.expiry_invalid', '过期时间不能超过 ' . \Streaming\Kernel\ApiKey::MAX_EXPIRY_DAYS . ' 天', 422);
            }
            return ['provided' => true, 'expires_at' => $ts];
        }
        if (array_key_exists('expires_in_days', $payload)) {
            $raw = $payload['expires_in_days'];
            if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
                return ['provided' => false, 'expires_at' => null];
            }
            if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
                throw new ControlError('apikey.expiry_invalid', 'expires_in_days 必须是整数天数', 422);
            }
            $days = (int)$raw;
            if ($days < 1 || $days > \Streaming\Kernel\ApiKey::MAX_EXPIRY_DAYS) {
                throw new ControlError('apikey.expiry_invalid', '有效期必须在 1 到 ' . \Streaming\Kernel\ApiKey::MAX_EXPIRY_DAYS . ' 天之间', 422);
            }
            return ['provided' => true, 'expires_at' => $now + $days * 86400];
        }
        return ['provided' => false, 'expires_at' => null];
    }

    /**
     * 保存/更新服务访问入口（config/publish.json）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function savePublish(array $payload): array
    {
        return $this->withPublishLock(fn (): array => $this->savePublishLocked($payload));
    }

    private function savePublishLocked(array $payload): array
    {
        $channel = $this->safeChannelName((string)($payload['channel'] ?? ''));
        if (!is_file($this->tvlistPath($channel))) {
            throw new ControlError('channel.not_found', "频道配置不存在: {$channel}", 404);
        }
        $kind = strtoupper(trim((string)($payload['kind'] ?? 'HLS')));
        if (!in_array($kind, ['HLS', 'DASH'], true)) {
            throw new ControlError('publish.invalid', '媒体类型必须是 HLS 或 DASH', 422);
        }
        $mode = (string)($payload['mode'] ?? 'frampp-subpath');
        if ($mode === 'dedicated-port') {
            throw new ControlError('publish.deprecated', '独立端口发布已取消，请使用默认静态发布路径或子路径入口', 422);
        }
        if (!in_array($mode, ['frampp-subpath', 'dedicated-port', 'none'], true)) {
            throw new ControlError('publish.invalid', '发布模式无效', 422);
        }
        $access = strtolower((string)($payload['access'] ?? 'intranet'));
        if (!in_array($access, ['public', 'intranet', 'custom', 'inherit'], true)) {
            throw new ControlError('publish.invalid', '访问策略无效', 422);
        }
        $allow = \Streaming\Kernel\AccessRule::normalizeList($payload['allow'] ?? []);
        $deny = \Streaming\Kernel\AccessRule::normalizeList($payload['deny'] ?? []);
        foreach (array_merge($allow, $deny) as $cidr) {
            if (\Streaming\Kernel\AccessRule::inCidr('127.0.0.1', (string)$cidr) === false
                && filter_var($cidr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                && preg_match('#^[0-9.]+/\d{1,2}$#', (string)$cidr) !== 1) {
                throw new ControlError('publish.invalid', "IP/CIDR 无效: {$cidr}", 422);
            }
        }

        $channel = (string)$channel;
        $id = trim((string)($payload['id'] ?? ''));
        $registry = $this->publishRegistry();
        $previous = $id !== '' ? $registry->find($id) : null;
        $isAutoEntry = is_array($previous) && !empty($previous['auto_publish']);
        $others = array_values(array_filter(
            $registry->all(),
            static fn (array $e): bool => (string)($e['id'] ?? '') !== $id
        ));

        $path = trim((string)($payload['path'] ?? ''));
        $port = (int)($payload['port'] ?? 0);
        $channelId = '';
        $targetInfo = ['target' => '', 'segment' => ''];
        if ($mode === 'frampp-subpath') {
            // T4-45：发布 URL 一律用频道 ID，不拿可读名裸拼。
            $channelId = $this->channelIdFor($channel);
            if (!\Streaming\Kernel\ChannelId::isValid($channelId)) {
                throw new ControlError('publish.invalid', "频道 ID 不可用于发布: {$channelId}", 422);
            }
            $canonical = '/live/' . $channelId;
            if ($isAutoEntry) {
                // 2026-12-25：自动入口使用服务访问缺省前缀（如 /afc1），编辑时允许原路径/defaultPath；
                // 不能强制 /live/<id>（否则管理自动入口必 422），也不能悄悄把来源改成手动。
                $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
                $defaultBase = \Streaming\Kernel\PublishSettings::basePath((string)$settings['defaultPath'], $channelId);
                $previousPath = rtrim((string)($previous['path'] ?? ''), '/');
                $given = $path !== '' ? rtrim($path, '/') : $previousPath;
                if ($given === $defaultBase) {
                    $path = $defaultBase;
                } elseif ($previousPath !== '' && $given === $previousPath) {
                    $path = $previousPath;
                } elseif ($given === $canonical && $previousPath === '') {
                    $path = $canonical;
                } else {
                    throw new ControlError(
                        'publish.invalid',
                        "自动发布入口路径跟随服务访问缺省路径：{$defaultBase}（如需改前缀请修改服务访问设置）",
                        422
                    );
                }
            } else {
                if ($path !== '' && rtrim($path, '/') !== $canonical) {
                    throw new ControlError('publish.invalid', "发布路径必须为 {$canonical}（URL 使用频道 ID）", 422);
                }
                $path = $canonical;
            }
            foreach ($others as $entry) {
                if ((string)($entry['mode'] ?? '') === 'frampp-subpath' && rtrim((string)($entry['path'] ?? ''), '/') === $path) {
                    throw new ControlError('publish.invalid', "子路径已被占用: {$path}", 409);
                }
            }
            $targetInfo = $this->publishTargetInfo($channel, trim((string)($payload['output'] ?? '')));
            if (($targetInfo['target'] ?? '') === '') {
                throw new ControlError('publish.invalid', '找不到该入口对应的 HLS/DASH 输出目录', 422);
            }
        } elseif ($mode === 'dedicated-port') {
            if ($port < 1024 || $port > 65535) {
                throw new ControlError('publish.invalid', '端口需在 1024-65535', 422);
            }
            foreach ($others as $entry) {
                if ((int)($entry['port'] ?? 0) === $port) {
                    throw new ControlError('publish.invalid', "端口已被占用: {$port}", 409);
                }
            }
        }

        $suffix = $kind === 'DASH' ? 'manifest.mpd' : 'playlist.m3u8';
        $output = trim((string)($payload['output'] ?? ''));
        $url = '';
        if ($mode === 'frampp-subpath') {
            $url = $path . '/' . $suffix;
        } elseif ($mode === 'dedicated-port') {
            $url = 'http://127.0.0.1:' . $port . '/' . $channel . '/' . $suffix;
        }
        if ($id === '') {
            $id = 'svc-' . $channel . '-' . strtolower($kind) . '-' . bin2hex(random_bytes(3));
        }

        $entry = [
            'id' => $id,
            'channel' => $channel,
            'channel_id' => $channelId,
            'output' => $output,
            'kind' => $kind,
            'mode' => $mode,
            'path' => $path,
            'port' => $mode === 'dedicated-port' ? $port : 0,
            'url' => $url,
            'target' => (string)($targetInfo['target'] ?? ''),
            'segment' => (string)($targetInfo['segment'] ?? ''),
            'access' => $access,
            'allow' => $allow,
            'deny' => $deny,
            'status' => $mode === 'none' ? 'disabled' : 'pending',
            'updated_at' => time(),
        ];
        if ($isAutoEntry) {
            // 保留自动来源与已有应用状态字段，避免编辑后变成手动入口。
            // 2026-12-28（QA）：不再把手动入口策略写回自动入口；手动入口在派生层优先，删除后自动入口恢复自身策略。
            $entry['auto_publish'] = true;
        }
        $registry->upsert($entry);
        if (!$isAutoEntry) {
            // 手动入口新增/修改后同步自动入口的访问策略（推导层同时优先手动入口）。
            $this->recomputeAutoAccess($channel);
        }
        // 生成/更新入口后同步站点片段与规则；失败则回滚入口，避免「配置说改了、Caddy 没改」。
        // mode=none 只登记不发布，不需要动站点片段。
        if ($mode === 'none') {
            $registry->upsert($entry);
            return ['entry' => $entry, 'apply' => ['applied' => false, 'pending' => false, 'mode' => 'none', 'groups' => 0]];
        }
        try {
            $synced = $this->syncPublish($registry->all(), true, true);
        } catch (ControlError $e) {
            if ($previous !== null) {
                $registry->upsert($previous);
            } else {
                $registry->delete($id);
            }
            if (!$isAutoEntry) {
                $this->recomputeAutoAccess($channel);
            }
            throw $e;
        }
        $pending = ($synced['pending'] ?? false) === true;
        $entry['applied_at'] = time();
        $entry['apply_mode'] = (string)($synced['mode'] ?? '');
        $entry['apply_state'] = $pending ? 'applying' : 'applied';
        $entry['apply_error'] = '';
        $registry->upsert($entry);
        $deferred = $this->deferFinalize($registry, $synced, \Streaming\Kernel\PublishSettings::resolve($registry->settings()), $id);
        $synced = $deferred['synced'];
        $pending = $deferred['pending'];
        $finalizerError = $deferred['error'];
        if ($finalizerError !== '') {
            $entry['apply_state'] = 'failed';
            $entry['apply_error'] = $finalizerError;
            $registry->upsert($entry);
        }
        if ($finalizerError !== '') {
            $this->store->addEvent(null, $channel, 'publish.apply_failed', 'applying', 'failed', 'control', 'code=publish.apply_failed ' . $finalizerError);
        } elseif (!$pending) {
            $this->store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'id=' . $id . ' groups=' . (int)($synced['groups'] ?? 0));
        }
        $this->store->addEvent(
            null,
            $channel,
            'publish.saved',
            null,
            (string)$entry['apply_state'],
            'control',
            'id=' . $id . ' mode=' . (string)($synced['mode'] ?? '') . ' groups=' . (int)($synced['groups'] ?? 0)
        );
        if ($finalizerError !== '') {
            throw new ControlError('publish.apply_failed', $finalizerError, 500);
        }
        return ['entry' => $entry, 'apply' => $synced];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function deletePublish(array $payload): array
    {
        return $this->withPublishLock(fn (): array => $this->deletePublishLocked($payload));
    }

    private function deletePublishLocked(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        $registry = $this->publishRegistry();
        $entry = $id !== '' ? $registry->find($id) : null;
        if ($entry === null) {
            throw new ControlError('publish.not_found', "服务入口不存在: {$id}", 404);
        }
        $channel = (string)($entry['channel'] ?? '');
        $wasAuto = !empty($entry['auto_publish']);
        $suppressedBefore = !empty($registry->suppressedChannels()[$channel]);
        $registry->delete($id);
        if (!$wasAuto) {
            // 手动入口删除后撤销其给自动入口复制的访问策略（无其它手动入口则回落 intranet）。
            $this->recomputeAutoAccess($channel);
        }
        if ($wasAuto) {
            // 2026-12-25：手动删除自动入口后立即重新应用并抑制自动映射重建，
            // 直到该频道下次保存（策略仍为 auto 时按策略重建），避免“删了入口 URL 仍可访问”。
            $registry->suppressAuto($channel);
        }
        $remaining = $registry->all();
        try {
            $synced = $this->syncPublish($remaining, $remaining !== [], true);
        } catch (ControlError $e) {
            // 片段清理失败：把入口放回去，保持配置与 Caddy 一致。
            $registry->upsert($entry);
            if (!$wasAuto) {
                $this->recomputeAutoAccess($channel);
            }
            if ($wasAuto && !$suppressedBefore) {
                $registry->clearAutoSuppression($channel);
            }
            throw $e;
        }
        $deferred = $this->deferFinalize($registry, $synced, \Streaming\Kernel\PublishSettings::resolve($registry->settings()), $id);
        $synced = $deferred['synced'];
        $pending = $deferred['pending'];
        $finalizerError = $deferred['error'];
        if ($finalizerError !== '') {
            // finalizer 启动失败：恢复被删入口/抑制状态并标失败，返回错误（不能报已删除成功）。
            $registry->upsert(array_merge($entry, ['apply_state' => 'failed', 'apply_error' => $finalizerError]));
            if (!$wasAuto) {
                $this->recomputeAutoAccess($channel);
            }
            if ($wasAuto && !$suppressedBefore) {
                $registry->clearAutoSuppression($channel);
            }
            $this->store->addEvent(null, $channel, 'publish.apply_failed', 'applying', 'failed', 'control', 'code=publish.apply_failed ' . $finalizerError);
            throw new ControlError('publish.apply_failed', $finalizerError, 500);
        }
        if (!$pending) {
            $this->store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'id=' . $id . ' groups=' . (int)($synced['groups'] ?? 0));
        }
        $this->store->addEvent(
            null,
            $channel,
            'publish.deleted',
            null,
            'REMOVED',
            'control',
            'id=' . $id
        );
        return ['id' => $id, 'deleted' => true, 'apply' => $synced, 'auto_suppressed' => $wasAuto];
    }

    /**
     * 用给定 IP 测试访问规则（deny 优先）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function testPublish(array $payload): array
    {
        $ip = trim((string)($payload['ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new ControlError('publish.invalid', 'IP 无效', 422);
        }
        $policy = strtolower((string)($payload['policy'] ?? 'custom'));
        $allow = \Streaming\Kernel\AccessRule::normalizeList($payload['allow'] ?? []);
        $deny = \Streaming\Kernel\AccessRule::normalizeList($payload['deny'] ?? []);
        $allowed = \Streaming\Kernel\AccessRule::allows($ip, $policy, $allow, $deny);
        return ['ip' => $ip, 'policy' => $policy, 'allowed' => $allowed, 'allow' => $allow, 'deny' => $deny];
    }

    /**
     * 下发发布入口：生成站点片段与访问规则 → validate → 重启 → 自测，失败自动回滚。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function applyPublish(array $payload): array
    {
        return $this->withPublishLock(fn (): array => $this->applyPublishLocked($payload));
    }

    private function applyPublishLocked(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        $registry = $this->publishRegistry();
        $entry = $id !== '' ? $registry->find($id) : null;
        if ($entry === null) {
            throw new ControlError('publish.not_found', "服务入口不存在: {$id}", 404);
        }
        if ((string)($entry['mode'] ?? '') !== 'frampp-subpath') {
            throw new ControlError('publish.deprecated', '独立端口发布已取消，请迁移到子路径入口或删除该历史条目', 422);
        }
        if (\Streaming\Kernel\PublishFragment::entryPathsFor($entry) === []) {
            throw new ControlError('publish.invalid', '入口子路径无效，无法生成站点片段', 422);
        }

        $synced = $this->syncPublish($registry->all(), true, true);
        $pending = ($synced['pending'] ?? false) === true;
        $entry['applied_at'] = time();
        $entry['apply_mode'] = (string)($synced['mode'] ?? '');
        $entry['apply_state'] = $pending ? 'applying' : 'applied';
        $entry['apply_error'] = '';
        $registry->upsert($entry);
        $deferred = $this->deferFinalize($registry, $synced, \Streaming\Kernel\PublishSettings::resolve($registry->settings()), $id);
        $synced = $deferred['synced'];
        $pending = $deferred['pending'];
        $finalizerError = $deferred['error'];
        if ($finalizerError !== '') {
            $entry['apply_state'] = 'failed';
            $entry['apply_error'] = $finalizerError;
            $registry->upsert($entry);
        }
        if ($finalizerError !== '') {
            $this->store->addEvent(null, (string)$entry['channel'], 'publish.apply_failed', 'applying', 'failed', 'control', 'code=publish.apply_failed ' . $finalizerError);
        } elseif (!$pending) {
            $this->store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'id=' . $id . ' groups=' . (int)($synced['groups'] ?? 0));
        }
        $this->store->addEvent(
            null,
            (string)$entry['channel'],
            'publish.applied',
            null,
            (string)$entry['apply_state'],
            'control',
            'id=' . $id . ' mode=' . (string)($synced['mode'] ?? '') . ' groups=' . (int)($synced['groups'] ?? 0) . ' port=' . (int)($entry['port'] ?? 0)
        );
        if ($finalizerError !== '') {
            throw new ControlError('publish.apply_failed', $finalizerError, 500);
        }
        return ['entry' => $entry] + $synced;
    }

    /**
     * T4-87：频道输出数据（tvlist）列表，供映射计算/受影响列表使用。
     *
     * @return list<array{channel:string,channel_id:string,data:array<string,mixed>}>
     */
    private function publishChannelList(): array
    {
        $out = [];
        $loader = new ConfigLoader();
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles($this->tvlistDir()) as $file) {
            $name = basename($file, '.tvlist');
            try {
                $config = $loader->loadFile($file);
            } catch (\Throwable $e) {
                continue;
            }
            $out[] = ['channel' => $name, 'channel_id' => $this->channelIdFor($name), 'data' => $config->data];
        }
        return $out;
    }

    private function tvlistDir(): string
    {
        return (string)($this->config['paths']['tvlist'] ?? '');
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function publishSettingsSummary(array $settings, ?string $channelId = null): array
    {
        $resolved = \Streaming\Kernel\PublishSettings::resolve($settings);
        $mappingState = $this->publishRegistry()->mappingState();
        $data = [
            'settings' => $resolved,
            'protocol' => $resolved['protocol'],
            'digest' => \Streaming\Kernel\PublishSettings::digest($resolved),
            'published' => ($mappingState['applied'] ?? false) === true && ($mappingState['pending'] ?? false) !== true && trim((string)($mappingState['error'] ?? '')) === '',
            'mappingState' => $mappingState,
            'auto' => \Streaming\Infrastructure\TmpfsManager::detect(['storage' => (array)($this->config['storage'] ?? [])]),
            'memorySweepSeconds' => \Streaming\Infrastructure\TmpfsManager::settings(['storage' => (array)($this->config['storage'] ?? [])])['memorySweepSeconds'],
        ];
        if ($channelId !== null && $channelId !== '') {
            $data['examples'] = \Streaming\Kernel\PublishSettings::exampleUrls($resolved, $channelId);
        }
        $affected = [];
        foreach ($this->publishChannelList() as $channel) {
            $exposure = \Streaming\Kernel\PublishMapping::exposureForChannel($this->config, $resolved, $channel['channel_id'], $channel['data']);
            if ($exposure['outputs'] !== []) {
                $affected[(string)$channel['channel']] = $exposure;
            }
        }
        $data['channels'] = $affected;
        return $data;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function publishSettingsGet(array $payload): array
    {
        $registry = $this->publishRegistry();
        $channelId = trim((string)($payload['channelId'] ?? ''));
        if ($channelId === '' && ($payload['channel'] ?? '') !== '') {
            $channelId = $this->channelIdFor($this->safeChannelName((string)$payload['channel']));
        }
        return $this->publishSettingsSummary($registry->settings(), $channelId);
    }

    /**
     * 2026-12-28：只读证书/协议前置检查（候选设置，不保存、不应用）。
     */
    private function savePublishSettings(array $payload): array
    {
        return $this->withPublishLock(fn (): array => $this->savePublishSettingsLocked($payload));
    }

    private function savePublishSettingsLocked(array $payload): array
    {
        $registry = $this->publishRegistry();
        $oldRaw = $registry->settings();
        $old = \Streaming\Kernel\PublishSettings::resolve($oldRaw);
        $oldDigest = \Streaming\Kernel\PublishSettings::digest($old);
        $givenDigest = trim((string)($payload['if_digest'] ?? ''));
        if ($givenDigest === '' || $givenDigest !== $oldDigest) {
            throw new ControlError('publish.conflict', 'publish.conflict: 服务访问设置已被修改，请刷新后重试（if_digest 缺失或不匹配）', 409);
        }
        try {
            $new = \Streaming\Kernel\PublishSettings::validate($payload, $this->config, [], $old);
        } catch (\Streaming\Kernel\PublishTlsException $e) {
            throw new ControlError($e->errorCode, $e->getMessage(), 422);
        } catch (\InvalidArgumentException $e) {
            throw new ControlError('publish.invalid', $e->getMessage(), 422);
        }
        $channels = $this->publishChannelList();
        $affected = \Streaming\Kernel\PublishMapping::affected($this->config, $old, $new, $channels);
        // 二次确认：preview=true 只校验并返回受影响频道/输出与新旧 URL，不保存、不应用。
        if (!empty($payload['preview'])) {
            return ['settings' => $new, 'digest' => $oldDigest, 'affected' => $affected, 'preview' => true];
        }
        $registry->saveSettings($new);
        // 2026-12-25（QA）：修改 defaultPath/root/aliases 后重建自动入口，旧路径失效且不产生重复映射。
        $oldEntries = $this->refreshAutoPublishEntries($new);
        try {
            $synced = $this->syncPublish($registry->all(), true, true, true);
        } catch (\Throwable $e) {
            $registry->save($oldEntries);
            if ($registry->hasSettings() && $oldRaw !== []) {
                $registry->saveSettings($oldRaw);
            } elseif ($oldRaw === []) {
                // 恢复为无 settings 状态（publish.json 仅保留 entries）。
                $file = $registry->path();
                $data = json_decode((string)@file_get_contents($file), true);
                if (is_array($data)) {
                    unset($data['settings'], $data['settings_updated_at']);
                    @file_put_contents($file, (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                }
            }
            throw $e;
        }
        $deferred = $this->deferFinalize($registry, $synced, $new, 'settings');
        $synced = $deferred['synced'];
        $pending = $deferred['pending'];
        $finalizerError = $deferred['error'];
        $this->store->addEvent(null, '', 'publish.settings_saved', null, 'ok', 'control', 'defaultPath=' . $new['defaultPath'] . ' root=' . $new['root'] . ' aliases=' . count($new['aliases']) . ' affected=' . count($affected));
        if ($finalizerError !== '') {
            $this->store->addEvent(null, '', 'publish.apply_failed', 'applying', 'failed', 'control', 'code=publish.apply_failed ' . $finalizerError);
        } elseif (!$pending) {
            $this->store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'defaultPath=' . $new['defaultPath'] . ' groups=' . (int)($synced['groups'] ?? 0));
        }
        if ($finalizerError !== '') {
            throw new ControlError('publish.apply_failed', $finalizerError, 500);
        }
        return [
            'settings' => $new,
            'digest' => \Streaming\Kernel\PublishSettings::digest($new),
            'affected' => $affected,
            'apply' => $synced,
        ];
    }

    /**
     * 2026-12-25：按新映射设置重建自动发布入口（路径/URL/target/kind）；不再暴露时移除，
     * 手动入口保持不变。返回重建前的全部入口用于失败回滚。
     *
     * @param array<string,mixed> $settings
     * @return list<array<string,mixed>>
     */
    private function refreshAutoPublishEntries(array $settings): array
    {
        $registry = $this->publishRegistry();
        $old = $registry->all();
        $kept = [];
        foreach ($old as $entry) {
            if (empty($entry['auto_publish'])) {
                $kept[] = $entry;
                continue;
            }
            $channel = (string)($entry['channel'] ?? '');
            $tvlist = $this->tvlistPath($channel);
            if ($channel === '' || !is_file($tvlist)) {
                continue;
            }
            try {
                $config = (new ConfigLoader())->loadFile($tvlist);
            } catch (\Throwable $e) {
                continue;
            }
            if ($this->channelPublishPolicy($config) !== 'auto') {
                continue;
            }
            $channelId = \Streaming\Kernel\ChannelId::isValid((string)($entry['channel_id'] ?? ''))
                ? (string)$entry['channel_id'] : $this->channelIdFor($channel);
            $exposure = \Streaming\Kernel\PublishMapping::exposureForChannel($this->config, $settings, $channelId, $config->data);
            $targets = \Streaming\Kernel\PublishMapping::outputs($this->config, $config->data, $channelId, $settings);
            $outputName = (string)($entry['output'] ?? '');
            $chosen = null;
            $chosenOutput = null;
            foreach ((array)($exposure['outputs'] ?? []) as $index => $outExp) {
                if (empty($outExp['exposed']) || empty($outExp['urls'])) {
                    continue;
                }
                if ($outputName !== '' && (string)($outExp['name'] ?? '') !== $outputName) {
                    continue;
                }
                if (!is_array($targets[(int)$index] ?? null)) {
                    continue;
                }
                $chosen = (int)$index;
                $chosenOutput = $outExp;
                break;
            }
            if ($chosen === null || !is_array($chosenOutput)) {
                continue;
            }
            $outInfo = $targets[$chosen];
            $kind = strtoupper((string)($chosenOutput['kind'] ?? 'HLS'));
            $suffix = $kind === 'DASH' ? 'manifest.mpd' : (!empty($outInfo['abr']) ? 'master.m3u8' : 'playlist.m3u8');
            $defaultBase = \Streaming\Kernel\PublishSettings::basePath((string)$settings['defaultPath'], $channelId);
            $chosenUrl = '';
            foreach ((array)$chosenOutput['urls'] as $candidate) {
                if (str_starts_with((string)$candidate, $defaultBase . '/')) {
                    $chosenUrl = (string)$candidate;
                    break;
                }
            }
            if ($chosenUrl === '') {
                $chosenUrl = (string)($chosenOutput['urls'][0] ?? '');
            }
            if ($chosenUrl === '') {
                continue;
            }
            $path = str_ends_with($chosenUrl, '/' . $suffix)
                ? substr($chosenUrl, 0, -strlen('/' . $suffix)) : $defaultBase;
            $kept[] = array_merge($entry, [
                'channel_id' => $channelId,
                'output' => (string)($chosenOutput['name'] ?? $outputName),
                'kind' => $kind,
                'path' => $path,
                'url' => $chosenUrl,
                'target' => (string)($chosenOutput['target'] ?? ''),
                'segment' => (string)($outInfo['segment'] ?? ''),
                'updated_at' => time(),
            ]);
        }
        $registry->save($kept);
        return $old;
    }

    /**
     * T4-98：高级配置/编辑的目录归属实时校验与类型解析（follow 或自定义路径）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function publishPathCheck(array $payload): array
    {
        $channel = trim((string)($payload['channel'] ?? ''));
        $channelId = $channel !== '' ? $this->channelIdFor($this->safeChannelName($channel)) : trim((string)($payload['channelId'] ?? ''));
        if (!\Streaming\Kernel\ChannelId::isValid($channelId)) {
            throw new ControlError('publish.invalid', '频道 ID 不合法', 422);
        }
        $settings = \Streaming\Kernel\PublishSettings::resolve($this->publishRegistry()->settings());
        $appConfig = ['paths' => $this->config['paths'] ?? [], 'storage' => (array)($this->config['storage'] ?? [])];
        $mode = strtolower(trim((string)($payload['mode'] ?? 'custom')));
        if ($mode === 'follow') {
            $ft = \Streaming\Kernel\PublishSettings::followTarget($appConfig, $settings, $channelId);
            return \Streaming\Kernel\PublishMapping::classifyTarget(
                $appConfig, $settings, $channelId, (string)$ft['root'], (string)($payload['kind'] ?? 'HLS'), (string)$ft['mode'], true, (string)$ft['root']
            ) + ['followRootType' => (string)$ft['type']];
        }
        $path = trim((string)($payload['path'] ?? ''));
        if ($path === '' || preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) !== 1 || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path) === 1) {
            throw new ControlError('publish.invalid', 'publish.path: 输出目录必须是绝对路径且不含 ..', 422);
        }
        $path = rtrim($path, '/\\');
        if (in_array(strtolower(basename($path)), \Streaming\Kernel\PublishSettings::RESERVED_SEGMENTS, true)) {
            throw new ControlError('publish.invalid', 'publish.path: 不能使用保留名作为输出目录', 422);
        }
        $probe = $path;
        while ($probe !== '' && $probe !== '/' && !is_link($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        if (is_link($probe) || \Streaming\Kernel\PublishFragment::containsSymlink($path)) {
            throw new ControlError('publish.invalid', 'publish.path: 输出目录包含符号链接，拒绝使用', 422);
        }
        return \Streaming\Kernel\PublishMapping::classifyTarget(
            $appConfig, $settings, $channelId, $path, (string)($payload['kind'] ?? 'HLS'), (string)($payload['storageMode'] ?? 'disk'), false
        );
    }

    /**
     * 按当前映射设置重新生成并应用多前缀站点映射（显式「应用/发布」）。
     *
     * @return array<string,mixed>
     */
    private function applyPublishMapping(): array
    {
        return $this->withPublishLock(fn (): array => $this->applyPublishMappingLocked());
    }

    private function applyPublishMappingLocked(): array
    {
        $registry = $this->publishRegistry();
        $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
        $synced = $this->syncPublish($registry->all(), true, true, true);
        $deferred = $this->deferFinalize($registry, $synced, $settings, 'mapping');
        $synced = $deferred['synced'];
        $pending = $deferred['pending'];
        $finalizerError = $deferred['error'];
        if ($pending) {
            $this->store->addEvent(null, '', 'publish.mapping_pending', null, 'applying', 'control', 'defaultPath=' . $settings['defaultPath'] . ' groups=' . (int)($synced['groups'] ?? 0));
        } elseif ($finalizerError !== '') {
            $this->store->addEvent(null, '', 'publish.apply_failed', 'applying', 'failed', 'control', 'code=publish.apply_failed ' . $finalizerError);
        } else {
            $this->store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'defaultPath=' . $settings['defaultPath'] . ' aliases=' . count($settings['aliases']) . ' groups=' . (int)($synced['groups'] ?? 0));
        }
        return ['settings' => $settings, 'digest' => \Streaming\Kernel\PublishSettings::digest($settings), 'apply' => $synced];
    }

    /**
     * 2026-12-25：延迟应用的统一收尾——先写 pending mapping_state，再启动 finalizer；
     * 无法启动 finalizer 时立即写失败状态（不留下“发布中”）。非 pending 直接写已应用/失败。
     *
     * @param array<string,mixed> $synced
     * @param array<string,mixed> $publishSettings
     * @return array{pending:bool,error:string,pid:string,synced:array<string,mixed>}
     */
    private function deferFinalize(\Streaming\Kernel\PublishRegistry $registry, array $synced, array $publishSettings, string $id, bool $selfTest = true): array
    {
        // 与 finalizer 共用同一把发布锁：pending/代次/入口状态写入与 finalizer 的检查-写入互斥。
        return $this->withPublishLock(function () use ($registry, $synced, $publishSettings, $id, $selfTest): array {
            $pending = ($synced['pending'] ?? false) === true;
            $error = '';
            $pid = '';
            if ($pending) {
                $registry->saveMappingState([
                    'applied' => false, 'pending' => true, 'at' => time(),
                    'error' => '', 'error_code' => '',
                    'stream_port' => (int)($publishSettings['port'] ?? 0),
                    'stream_site' => (string)($synced['stream_site'] ?? ''),
                    'groups' => (int)($synced['groups'] ?? 0),
                ]);
                $pid = $this->spawnFinalizer($registry->all(), $selfTest, (string)($synced['backup'] ?? ''), $id, $publishSettings);
                if ($pid === '') {
                    $pending = false;
                    $error = '无法启动发布生效任务（缺少发布服务组件或生效脚本）';
                    // 启动失败时恢复 defer 写入前的原始片段，避免留下未生效的新映射。
                    try {
                        $this->restorePublishBackup((string)($synced['backup'] ?? ''));
                    } catch (\Throwable $e) {
                        $error .= '；恢复原站点片段失败：' . $e->getMessage();
                    }
                    $synced['pending'] = false;
                    $synced['applied'] = false;
                    $synced['finalizer_error'] = $error;
                } else {
                    $synced['finalizer_pid'] = $pid;
                }
            }
            if (!$pending) {
                $registry->saveMappingState([
                    'applied' => $error === '',
                    'pending' => false,
                    'at' => time(),
                    'error' => $error,
                    'error_code' => $error !== '' ? 'publish.apply_failed' : '',
                    'stream_port' => (int)($publishSettings['port'] ?? 0),
                    'stream_site' => (string)($synced['stream_site'] ?? ''),
                    'groups' => (int)($synced['groups'] ?? 0),
                ]);
            }
            return ['pending' => $pending, 'error' => $error, 'pid' => $pid, 'synced' => $synced];
        });
    }

    private int $publishLockDepth = 0;

    /**
     * 与 finalizer 共用的发布锁（var/state/publish-finalize.lock）。
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function withPublishLock(callable $fn): mixed
    {
        if ($this->publishLockDepth > 0) {
            // 同一请求内嵌套调用（如 autoPublishChannel -> applyPublishMapping -> deferFinalize）不重复加锁。
            return $fn();
        }
        $root = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\');
        $lockFile = $root . '/var/state/publish-finalize.lock';
        if (!is_dir(dirname($lockFile))) {
            @mkdir(dirname($lockFile), 0700, true);
        }
        $lock = @fopen($lockFile, 'c');
        if (is_resource($lock)) {
            @flock($lock, LOCK_EX);
        }
        $this->publishLockDepth = 1;
        try {
            return $fn();
        } finally {
            $this->publishLockDepth = 0;
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /**
     * 恢复 defer 阶段的原始站点片段/规则（finalizer 启动失败或回滚时使用）。
     */
    private function restorePublishBackup(string $backup): void
    {
        if ($backup === '' || !is_dir($backup)) {
            return;
        }
        (new \Streaming\Kernel\PublishAccessSync($this->config))->restoreBackup($backup);
    }

    /**
     * 同步发布片段：校验所有入口路径、调用 PublishAccessSync，并把异常转成控制面错误码。
     *
     * @param list<array<string,mixed>> $entries
     * @return array<string,mixed>
     */
    private function syncPublish(array $entries, bool $selfTest, bool $defer = false, bool $includeMapping = true): array
    {
        $publishSettings = \Streaming\Kernel\PublishSettings::resolve($this->publishRegistry()->settings());
        // R1：重建片段时始终合并 settings 映射入口；只存/删单个入口不得移除映射 URL。
        $entries = $includeMapping
            ? $this->publishEntries($entries, $publishSettings)
            : $this->enrichPublishEntries($entries);
        $this->validatePublishEntries($entries);
        try {
            if ($this->publishSync !== null) {
                return ($this->publishSync)($entries, $selfTest, $publishSettings);
            }
            return (new \Streaming\Kernel\PublishAccessSync($this->config))->sync($entries, $selfTest, $defer, $publishSettings);
        } catch (\Streaming\Kernel\PublishAccessException $e) {
            throw new ControlError($e->errorCode, $e->getMessage(), $e->status);
        } catch (\RuntimeException $e) {
            throw new ControlError('publish.apply_failed', $e->getMessage(), 500);
        }
    }

    /**
     * R1/R2：延迟应用与 finalize 必须使用同一套 entries（registry 入口 + settings 生成的 mappingEntries）。
     * 先补全入口字段再生成 mappingEntries，避免旧入口 target 为空导致重复映射。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed>|null $publishSettings
     * @return list<array<string,mixed>>
     */
    private function publishEntries(array $entries, ?array $publishSettings = null): array
    {
        // 2026-12-25：与 finalizer 共用构建器；自动入口由当前设置重新派生（不再把旧自动入口当 base），
        // 手动入口与访问策略继承仍来自注册表。构建器会过滤手动删除自动入口后的抑制频道。
        return (new \Streaming\Kernel\PublishEntryBuilder($this->config, $this->store, $this->publishRegistry()))
            ->build($entries, $publishSettings, true);
    }

    /**
     * 延迟应用：管理台请求由即将被重启的 frankenphp 进程处理，同步重启会掐断响应，
     * 所以这里只写好片段并校验，重启+自测交给 detach 的 bin/tva-publish-finalize。
     *
     * @param list<array<string,mixed>> $entries
     */
    private function spawnFinalizer(array $entries, bool $selfTest, string $backup, string $id, array $settings = []): string
    {
        $publishSettings = \Streaming\Kernel\PublishSettings::resolve(
            $settings !== [] ? $settings : $this->publishRegistry()->settings()
        );
        // R2/P2-6：finalize 用与 defer 同步相同的完整 entries 渲染与清理规则，避免删掉仍被片段引用的 rules。
        $entries = $this->publishEntries($entries, $publishSettings);
        $publish = \Streaming\Kernel\PublishLayout::effectivePublish($this->config);
        $frankenphp = (string)$publish['caddy_bin'];
        $root = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\');
        $script = $root . '/bin/tva-publish-finalize';
        if ($backup === '' || !is_file($frankenphp) || !is_file($script)) {
            return '';
        }
        // 2026-12-25：每次调度递增发布代次；finalizer 写回状态前校验代次，避免旧任务覆盖新 pending。
        $generation = $this->publishRegistry()->bumpGeneration();
        $payload = (string)json_encode(
            ['id' => $id, 'entries' => $entries, 'self_test' => $selfTest, 'backup' => $backup,
                'publish_settings' => $publishSettings, 'generation' => $generation],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $log = $root . '/var/log/publish-finalize.log';
        @mkdir(dirname($log), 0700, true);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
        $process = @proc_open(
            [$frankenphp, 'php-cli', $script, $payload],
            $descriptors,
            $pipes,
            $root,
            getenv()
        );
        if (!is_resource($process)) {
            return '';
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        return (string)(proc_get_status($process)['pid'] ?? '');
    }

    /**
     * 修改管理员密码：校验旧密码 → 写入 AdminUserStore → 递增 auth_version。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function userPasswd(array $payload): array
    {
        $username = trim((string)($payload['username'] ?? ''));
        $current = (string)($payload['current'] ?? '');
        $password = (string)($payload['password'] ?? '');
        $users = new \Streaming\Http\AdminUserStore(\Streaming\Http\HttpKernel::adminUserPath($this->config));
        if (!$users->exists()) {
            throw new ControlError('auth.invalid', 'No administrator account initialized', 401);
        }
        $account = $username !== '' ? $username : $users->username();
        if ($current === '' || !$users->verify($account, $current)) {
            throw new ControlError('auth.invalid', 'Current password is incorrect', 401);
        }
        if (strlen($password) < 8) {
            throw new ControlError('auth.weak', 'New password must be at least 8 characters', 422);
        }
        $version = $users->changePassword($password);
        return ['username' => $users->username(), 'auth_version' => $version];
    }

    private function publishRegistry(): \Streaming\Kernel\PublishRegistry
    {
        $dir = (string)($this->config['paths']['config'] ?? '');
        return new \Streaming\Kernel\PublishRegistry(rtrim($dir, '/\\') . '/publish.json');
    }

    /**
     * 频道发布 ID：优先用状态库里的 channel_id，非法/缺失时按规则派生。
     */
    private function channelIdFor(string $channel): string
    {
        $row = $this->store->getChannel($channel);
        $id = (string)($row['channel_id'] ?? '');
        if ($id !== '' && \Streaming\Kernel\ChannelId::isValid($id)) {
            return $id;
        }
        $taken = [];
        foreach ($this->store->listChannels() as $existing) {
            $existingId = (string)($existing['channel_id'] ?? '');
            if ($existingId !== '') {
                $taken[$existingId] = true;
            }
        }
        return \Streaming\Kernel\ChannelId::derive($channel, static fn (string $candidate): bool => isset($taken[$candidate]));
    }

    /**
     * 从 tvlist 找到入口对应的 HLS/DASH 输出目录（T4-45 映射目标）。
     *
     * @return array{target:string,segment:string}
     */
    private function publishTargetInfo(string $channel, string $outputName): array
    {
        $path = $this->tvlistPath($channel);
        if (!is_file($path)) {
            return ['target' => '', 'segment' => ''];
        }
        try {
            $config = (new ConfigLoader())->loadFile($path);
        } catch (\Throwable $e) {
            return ['target' => '', 'segment' => ''];
        }
        // P1-4a：follow 输出的目录由 publish settings 推导，不能只读显式 path/url。
        $appConfig = [
            'paths' => is_array($this->config['paths'] ?? null) ? $this->config['paths'] : [],
            'storage' => is_array($this->config['storage'] ?? null) ? $this->config['storage'] : [],
        ];
        $settings = \Streaming\Kernel\PublishSettings::resolve($this->publishRegistry()->settings());
        $channelId = $this->channelIdFor($channel);
        $info = \Streaming\Kernel\PublishMapping::targetInfo($appConfig, $settings, $channelId, $config->data, $outputName);
        return ['target' => (string)$info['target'], 'segment' => (string)$info['segment']];
    }

    /**
     * 补齐发布入口的 channel_id / target / 规范 URL（T4-45），兼容历史条目。
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    private function enrichPublishEntries(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $channel = (string)($entry['channel'] ?? '');
            if ($channel !== '' && empty($entry['mapping'])) {
                if (!\Streaming\Kernel\ChannelId::isValid((string)($entry['channel_id'] ?? ''))) {
                    $entry['channel_id'] = $this->channelIdFor($channel);
                }
                $info = $this->publishTargetInfo($channel, (string)($entry['output'] ?? ''));
                if ((string)($entry['target'] ?? '') === '') {
                    $entry['target'] = $info['target'];
                }
                if ((string)($entry['segment'] ?? '') === '') {
                    $entry['segment'] = $info['segment'];
                }
                $mode = (string)($entry['mode'] ?? '');
                $channelId = (string)($entry['channel_id'] ?? '');
                if ($channelId !== '' && in_array($mode, ['frampp-subpath', 'root-compat', 'live-path'], true)) {
                    $dash = strtoupper((string)($entry['kind'] ?? 'HLS')) === 'DASH';
                    $suffix = $dash ? 'manifest.mpd' : 'playlist.m3u8';
                    if ($mode === 'frampp-subpath') {
                        $base = '/live/' . $channelId;
                        $entry['path'] = $base;
                        $entry['url'] = $base . '/' . $suffix;
                    } elseif ($mode === 'root-compat') {
                        $base = '/' . $channelId;
                        $entry['path'] = $base;
                        $entry['url'] = $base . '/' . $suffix;
                    } else {
                        // 旧 live-path：/live/<id>.m3u8（DASH .mpd）兼容别名。
                        $entry['path'] = '/live/' . $channelId;
                        $entry['url'] = '/live/' . $channelId . ($dash ? '.mpd' : '.m3u8');
                    }
                }
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * 发布入口安全校验：ID 合法（含保留名）、目标目录在媒体根内、不含符号链接。
     *
     * @param list<array<string,mixed>> $entries
     */
    private function validatePublishEntries(array $entries): void
    {
        $mediaRoot = (string)($this->config['paths']['media'] ?? '');
        // T4-87：允许的发布根集合——媒体根、探测到的可写内存盘挂载点（内存输出 serviceRoot 下）、显式映射根。
        $allowedRoots = [];
        if ($mediaRoot !== '') {
            $allowedRoots[] = $mediaRoot;
        }
        $detect = \Streaming\Infrastructure\TmpfsManager::detect(['storage' => (array)($this->config['storage'] ?? [])]);
        foreach ((array)($detect['mounts'] ?? []) as $mountInfo) {
            if (is_array($mountInfo) && !empty($mountInfo['writable'])) {
                // 只允许内存盘上的服务专属目录 <mount>/<serviceRoot>，不放开整个挂载点。
                $allowedRoots[] = rtrim((string)$mountInfo['mount'], '/') . '/' . (string)($detect['serviceRoot'] ?? 'streaming2026/live-transcoder');
            }
        }
        $settings = \Streaming\Kernel\PublishSettings::resolve($this->publishRegistry()->settings());
        foreach (array_merge([['root' => $settings['root']]], $settings['aliases']) as $mapping) {
            $root = (string)($mapping['root'] ?? 'auto');
            if ($root !== 'auto' && $root !== '') {
                $allowedRoots[] = rtrim($root, '/\\');
            }
        }
        foreach ($entries as $entry) {
            if ((string)($entry['mode'] ?? '') !== 'frampp-subpath') {
                continue;
            }
            $id = (string)($entry['channel_id'] ?? '');
            if (!\Streaming\Kernel\ChannelId::isValid($id)) {
                throw new ControlError('publish.invalid', "频道 ID 不可用于发布: {$id}", 422);
            }
            $target = (string)($entry['target'] ?? '');
            if ($target === '' || str_contains($target, '..')
                || preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $target) !== 1) {
                throw new ControlError('publish.invalid', "发布输出目录无效: {$target}", 422);
            }
            $within = false;
            foreach (array_values(array_unique($allowedRoots)) as $root) {
                if ($root === '') {
                    continue;
                }
                if (is_dir($root)) {
                    if (\Streaming\Kernel\PublishFragment::withinRoot($target, $root)) {
                        $within = true;
                        break;
                    }
                } elseif (\Streaming\Infrastructure\StorageGuard::isTmpfs($root) === true
                    && str_starts_with(rtrim($target, '/') . '/', rtrim($root, '/') . '/')) {
                    // 内存盘服务目录可能尚未创建（频道启动时自动重建）：按路径前缀与挂载点校验。
                    $within = true;
                    break;
                }
            }
            if (!$within) {
                throw new ControlError('publish.invalid', "发布输出目录必须位于媒体根目录、内存盘挂载点或映射根内: {$target}", 422);
            }
            if (\Streaming\Kernel\PublishFragment::containsSymlink($target)) {
                throw new ControlError('publish.invalid', "发布输出目录包含符号链接: {$target}", 422);
            }
        }
    }

    private function profileRegistry(): ProfileRegistry
    {
        return new ProfileRegistry((string)($this->config['paths']['encoding_params'] ?? ''));
    }

    private function profileDir(string $name): string
    {
        return rtrim((string)($this->config['paths']['encoding_params'] ?? ''), '/\\') . '/' . $name;
    }

    /**
     * 原子写入编码参数版本文件。
     *
     * @param array<string,mixed> $data
     */
    private function writeProfile(string $name, int $version, array $data): void
    {
        $dir = $this->profileDir($name);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ControlError('profile.write_failed', '无法创建参数目录', 500);
        }
        $path = $dir . '/v' . $version . '.json';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new ControlError('profile.invalid', '参数无法序列化', 422);
        }
        $tmp = $path . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            throw new ControlError('profile.write_failed', '写入参数暂存文件失败', 500);
        }
        $ok = @rename($tmp, $path);
        if (!$ok) {
            @unlink($path);
            $ok = @rename($tmp, $path);
        }
        if (!$ok) {
            @unlink($tmp);
            throw new ControlError('profile.write_failed', '替换参数文件失败', 500);
        }
        @chmod($path, 0640);
    }

    /**
     * 扫描所有 tvlist，返回 <参数名> => list<引用字符串>（name 或 name@N）。
     *
     * @return array<string,list<string>>
     */
    private function profileReferences(): array
    {
        $refs = [];
        foreach (\Streaming\Kernel\ChannelName::tvlistFiles((string)$this->config['paths']['tvlist']) as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^#outputs\.\d+\.profile\s+(.+)$/', trim($line), $m) !== 1) {
                    continue;
                }
                $reference = trim($m[1]);
                $name = preg_replace('/@\d+$/', '', $reference) ?? $reference;
                $refs[$name][] = $reference;
            }
        }
        return $refs;
    }

    private function safeProfileName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) !== 1) {
            throw new ControlError('profile.invalid', '参数名只能包含字母、数字、点、下划线和短横线', 422);
        }
        return $name;
    }

    private function safeChannelName(string $channel): string
    {
        $channel = trim($channel);
        if (!\Streaming\Kernel\ChannelName::isValid($channel)) {
            throw new ControlError('channel.invalid', '频道名只能包含字母、数字、点、下划线和短横线，且以字母或数字开头，最长 128 字符', 422);
        }
        return $channel;
    }

    private function tvlistPath(string $channel): string
    {
        if (!\Streaming\Kernel\ChannelName::isValid($channel)) {
            throw new ControlError('channel.invalid', '频道名不合法', 422);
        }
        return rtrim((string)$this->config['paths']['tvlist'], '/\\') . DIRECTORY_SEPARATOR . $channel . '.tvlist';
    }

    private function requireChannel(string $channelName): void
    {
        if ($channelName !== '' && $this->store->getChannel($channelName) !== null) {
            return;
        }
        // 首次控制前先做一轮对账，把 tvlist 同步进状态库。
        $this->reconcile->reconcileOnce(0);
        if ($channelName === '' || $this->store->getChannel($channelName) === null) {
            throw new ControlError('channel.not_found', "频道不存在: {$channelName}", 404);
        }
    }

    /**
     * @param resource $client
     * @param array<string,mixed> $response
     */
    private function write($client, array $response): void
    {
        @fwrite($client, json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
}
