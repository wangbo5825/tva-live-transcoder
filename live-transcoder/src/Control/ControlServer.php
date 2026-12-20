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
            $this->store->audit($requestId, $actor, $action, $payload['channel'] ?? null, 'ok', 'ok');
            return ['ok' => true, 'request_id' => $requestId, 'code' => 'ok', 'data' => $data];
        } catch (ConfigException $e) {
            $errors = [];
            foreach ($e->errors as $error) {
                $errors[] = ['field' => $error->field, 'message' => $error->message];
            }
            $this->store->audit($requestId, $actor, $action, $payload['channel'] ?? null, 'error', 'config.invalid', $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => 'config.invalid', 'message' => $e->getMessage(), 'errors' => $errors];
        } catch (PreflightException $e) {
            $this->store->audit($requestId, $actor, $action, $payload['channel'] ?? null, 'error', 'preflight.failed', $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => 'preflight.failed', 'message' => $e->getMessage(), 'data' => $e->results];
        } catch (ControlError $e) {
            $this->store->audit($requestId, $actor, $action, $payload['channel'] ?? null, 'error', $e->errorCode, $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'status' => $e->status];
        } catch (\Throwable $e) {
            $this->store->audit($requestId, $actor, $action, $payload['channel'] ?? null, 'error', 'internal', $e->getMessage());
            return ['ok' => false, 'request_id' => $requestId, 'code' => 'internal', 'message' => $e->getMessage()];
        }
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
            'publish.save' => $this->savePublish($payload),
            'publish.delete' => $this->deletePublish($payload),
            'publish.test' => $this->testPublish($payload),
            'publish.apply' => $this->applyPublish($payload),
            'publish.settings' => $this->publishSettingsGet($payload),
            'publish.settings.save' => $this->savePublishSettings($payload),
            'publish.apply_mapping' => $this->applyPublishMapping(),
            'publish.path_check' => $this->publishPathCheck($payload),
            'user.passwd' => $this->userPasswd($payload),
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
            foreach (\Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($this->config, $config->data, $this->channelIdOf($channelName)) as $memOut) {
                \Streaming\Infrastructure\TmpfsManager::clearChannelDir($this->config, $memOut['mount'], $this->channelIdOf($channelName));
            }
        }
        return ['stopped' => $result['stopped'], 'channel' => $this->store->getChannel($channelName)];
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
        if (is_file($path)) {
            $currentRaw = @file_get_contents($path);
            if ($currentRaw === false) {
                throw new ControlError('config.read_failed', '无法读取当前配置', 500);
            }
            $previousDigest = (new ConfigLoader())->loadString($currentRaw, $channel, $path)->digest;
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
        if ((new ConfigLoader())->loadString($raw, $channel)->type === '') {
            throw new ControlError('config.invalid', '缺少 #type', 422);
        }
        try {
            $validation = $this->reconcile->planRaw($channel, $raw, false);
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
        $current = $existingRow;
        if (is_array($current) && $validation['config']->enabled() !== (bool)($current['enabled'] ?? false)) {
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
            'channel_state' => $this->store->getChannel($channel),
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
        $target = $archiveDir . DIRECTORY_SEPARATOR . $channel . '.' . date('YmdHis') . '.tvlist';
        $deletedConfig = $this->channelConfig($channel);
        if (!@rename($path, $target)) {
            throw new ControlError('config.archive_failed', '归档配置文件失败', 500);
        }

        $this->store->setDesiredState($channel, 'off');
        $this->supervisor->stopChannel($channel);
        $this->store->setObservedState($channel, 'STOPPED');
        $this->store->addEvent(null, $channel, 'config.deleted', null, 'STOPPED', 'control', 'archive=' . basename($target));
        // T4-80：频道删除时只删 <mount>/<serviceRoot>/<channelId>/（内存输出目录）。
        if ($deletedConfig !== null) {
            $deletedId = $this->channelIdOf($channel);
            foreach (\Streaming\Infrastructure\TmpfsManager::channelMemoryOutputs($this->config, $deletedConfig->data, $deletedId) as $memOut) {
                \Streaming\Infrastructure\TmpfsManager::removeChannelDir($this->config, $memOut['mount'], $deletedId);
            }
        }
        $summary = $this->reconcile->reconcileOnce((int)($this->config['runtime']['max_spawn_per_cycle'] ?? 3));

        return [
            'channel' => $channel,
            'archived_to' => $target,
            'reconcile' => $summary,
            'channel_state' => $this->store->getChannel($channel),
        ];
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
        foreach (glob(rtrim((string)$this->config['paths']['tvlist'], '/\\') . '/*.tvlist') ?: [] as $file) {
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
     * 保存/更新服务访问入口（config/publish.json）。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function savePublish(array $payload): array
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
        if (!in_array($mode, ['frampp-subpath', 'dedicated-port', 'none'], true)) {
            throw new ControlError('publish.invalid', '发布模式无效', 422);
        }
        $access = strtolower((string)($payload['access'] ?? 'intranet'));
        if (!in_array($access, ['public', 'intranet', 'custom'], true)) {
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
        $others = array_values(array_filter(
            $registry->all(),
            static fn (array $e): bool => (string)($e['id'] ?? '') !== $id
        ));

        $path = trim((string)($payload['path'] ?? ''));
        $port = (int)($payload['port'] ?? 0);
        $channelId = '';
        $targetInfo = ['target' => '', 'segment' => ''];
        if ($mode === 'frampp-subpath') {
            // T4-45：发布 URL 一律用频道 ID（/live/<channel_id>/），不拿可读名裸拼。
            $channelId = $this->channelIdFor($channel);
            if (!\Streaming\Kernel\ChannelId::isValid($channelId)) {
                throw new ControlError('publish.invalid', "频道 ID 不可用于发布: {$channelId}", 422);
            }
            $canonical = '/live/' . $channelId;
            if ($path !== '' && rtrim($path, '/') !== $canonical) {
                throw new ControlError('publish.invalid', "发布路径必须为 {$canonical}（URL 使用频道 ID）", 422);
            }
            $path = $canonical;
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
        $previous = $registry->find($id);
        $registry->upsert($entry);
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
            throw $e;
        }
        $entry['applied_at'] = time();
        $entry['apply_mode'] = (string)($synced['mode'] ?? '');
        $entry['apply_state'] = ($synced['pending'] ?? false) === true ? 'applying' : 'applied';
        $registry->upsert($entry);
        if (($synced['pending'] ?? false) === true) {
            $pid = $this->spawnFinalizer($registry->all(), true, (string)($synced['backup'] ?? ''), $id);
            if ($pid === '') {
                $entry['apply_state'] = 'pending';
                $registry->upsert($entry);
            }
            $synced['finalizer_pid'] = $pid;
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
        return ['entry' => $entry, 'apply' => $synced];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function deletePublish(array $payload): array
    {
        $id = trim((string)($payload['id'] ?? ''));
        $registry = $this->publishRegistry();
        $entry = $id !== '' ? $registry->find($id) : null;
        if ($entry === null) {
            throw new ControlError('publish.not_found', "服务入口不存在: {$id}", 404);
        }
        $registry->delete($id);
        $remaining = $registry->all();
        try {
            $synced = $this->syncPublish($remaining, $remaining !== [], true);
        } catch (ControlError $e) {
            // 片段清理失败：把入口放回去，保持配置与 Caddy 一致。
            $registry->upsert($entry);
            throw $e;
        }
        if (($synced['pending'] ?? false) === true) {
            $synced['finalizer_pid'] = $this->spawnFinalizer($remaining, $remaining !== [], (string)($synced['backup'] ?? ''), $id);
        }
        $this->store->addEvent(
            null,
            (string)$entry['channel'],
            'publish.deleted',
            null,
            'REMOVED',
            'control',
            'id=' . $id
        );
        return ['id' => $id, 'deleted' => true, 'apply' => $synced];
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
        $id = trim((string)($payload['id'] ?? ''));
        $registry = $this->publishRegistry();
        $entry = $id !== '' ? $registry->find($id) : null;
        if ($entry === null) {
            throw new ControlError('publish.not_found', "服务入口不存在: {$id}", 404);
        }
        if ((string)($entry['mode'] ?? '') !== 'frampp-subpath') {
            throw new ControlError('publish.invalid', '当前仅支持 frampp-subpath 入口下发（独立端口见 T4-51）', 422);
        }
        if (\Streaming\Kernel\PublishFragment::entryPathsFor($entry) === []) {
            throw new ControlError('publish.invalid', '入口子路径无效，无法生成站点片段', 422);
        }

        $synced = $this->syncPublish($registry->all(), true, true);
        $entry['applied_at'] = time();
        $entry['apply_mode'] = (string)($synced['mode'] ?? '');
        $entry['apply_state'] = ($synced['pending'] ?? false) === true ? 'applying' : 'applied';
        $registry->upsert($entry);
        if (($synced['pending'] ?? false) === true) {
            $pid = $this->spawnFinalizer($registry->all(), true, (string)($synced['backup'] ?? ''), $id);
            if ($pid === '') {
                $entry['apply_state'] = 'pending';
                $registry->upsert($entry);
            }
            $synced['finalizer_pid'] = $pid;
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
        foreach (glob(rtrim($this->tvlistDir(), '/\\') . '/*.tvlist') ?: [] as $file) {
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
            'digest' => \Streaming\Kernel\PublishSettings::digest($resolved),
            'published' => ($mappingState['applied'] ?? false) === true && ($mappingState['pending'] ?? false) !== true,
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
     * T4-87：保存服务访问映射设置（if_digest 冲突 409）→ 生成站点映射 → 应用/探针，失败回滚设置。
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function savePublishSettings(array $payload): array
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
            $new = \Streaming\Kernel\PublishSettings::validate($payload, $this->config);
        } catch (\InvalidArgumentException $e) {
            throw new ControlError('publish.invalid', $e->getMessage(), 422);
        }
        // W90：专用流端口校验——0 关闭；不得与管理端口相同，也不得与旧独立端口入口冲突。
        if ((int)$new['port'] !== 0) {
            $managementPort = (int)($this->config['publish']['port'] ?? 18100);
            if ((int)$new['port'] === $managementPort) {
                throw new ControlError('publish.invalid', 'publish.port 不能与管理端口相同', 422);
            }
            foreach ($registry->all() as $existingEntry) {
                if ((string)($existingEntry['mode'] ?? '') === 'dedicated-port' && (int)($existingEntry['port'] ?? 0) === (int)$new['port']) {
                    throw new ControlError('publish.invalid', 'publish.port 与已有独立端口入口冲突: ' . (int)$new['port'], 409);
                }
            }
        }
        $channels = $this->publishChannelList();
        $affected = \Streaming\Kernel\PublishMapping::affected($this->config, $old, $new, $channels);
        // 二次确认：preview=true 只校验并返回受影响频道/输出与新旧 URL，不保存、不应用。
        if (!empty($payload['preview'])) {
            return ['settings' => $new, 'digest' => $oldDigest, 'affected' => $affected, 'preview' => true];
        }
        $registry->saveSettings($new);
        try {
            $synced = $this->syncPublish($registry->all(), true, true, true);
        } catch (\Throwable $e) {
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
        $pid = '';
        if (($synced['pending'] ?? false) === true) {
            $pid = $this->spawnFinalizer($registry->all(), true, (string)($synced['backup'] ?? ''), 'settings', $new);
            $synced['finalizer_pid'] = $pid;
        }
        $registry->saveMappingState([
            'applied' => ($synced['pending'] ?? false) !== true,
            'pending' => ($synced['pending'] ?? false) === true,
            'at' => time(),
            'stream_port' => (int)$new['port'],
            'stream_site' => (string)($synced['stream_site'] ?? ''),
            'groups' => (int)($synced['groups'] ?? 0),
        ]);
        $this->store->addEvent(null, '', 'publish.settings_saved', null, 'ok', 'control', 'defaultPath=' . $new['defaultPath'] . ' root=' . $new['root'] . ' aliases=' . count($new['aliases']) . ' affected=' . count($affected));
        return [
            'settings' => $new,
            'digest' => \Streaming\Kernel\PublishSettings::digest($new),
            'affected' => $affected,
            'apply' => $synced,
        ];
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
        $registry = $this->publishRegistry();
        $settings = \Streaming\Kernel\PublishSettings::resolve($registry->settings());
        $synced = $this->syncPublish($registry->all(), true, true, true);
        if (($synced['pending'] ?? false) === true) {
            $synced['finalizer_pid'] = $this->spawnFinalizer($registry->all(), true, (string)($synced['backup'] ?? ''), 'mapping', $settings);
        }
        $registry->saveMappingState([
            'applied' => ($synced['pending'] ?? false) !== true,
            'pending' => ($synced['pending'] ?? false) === true,
            'at' => time(),
            'stream_port' => (int)$settings['port'],
            'stream_site' => (string)($synced['stream_site'] ?? ''),
            'groups' => (int)($synced['groups'] ?? 0),
        ]);
        $this->store->addEvent(null, '', 'publish.mapping_applied', null, 'applied', 'control', 'defaultPath=' . $settings['defaultPath'] . ' aliases=' . count($settings['aliases']) . ' groups=' . (int)($synced['groups'] ?? 0));
        return ['settings' => $settings, 'digest' => \Streaming\Kernel\PublishSettings::digest($settings), 'apply' => $synced];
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
        $publishSettings = $publishSettings !== null
            ? $publishSettings
            : \Streaming\Kernel\PublishSettings::resolve($this->publishRegistry()->settings());
        $base = $this->enrichPublishEntries($entries);
        $mappingEntries = \Streaming\Kernel\PublishMapping::mappingEntries(
            $this->config,
            $publishSettings,
            $this->publishChannelList(),
            $base
        );
        return $this->enrichPublishEntries(array_merge($base, $mappingEntries));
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
        $publish = is_array($this->config['publish'] ?? null) ? $this->config['publish'] : [];
        $frankenphp = (string)($publish['caddy_bin'] ?? '');
        $root = rtrim((string)($this->config['paths']['root'] ?? ''), '/\\');
        $script = $root . '/bin/tva-publish-finalize';
        if ($backup === '' || !is_file($frankenphp) || !is_file($script)) {
            return '';
        }
        $payload = (string)json_encode(
            ['id' => $id, 'entries' => $entries, 'self_test' => $selfTest, 'backup' => $backup,
                'publish_settings' => $publishSettings],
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
        foreach (glob(rtrim((string)$this->config['paths']['tvlist'], '/\\') . '/*.tvlist') ?: [] as $file) {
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
        if ($channel === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $channel) !== 1) {
            throw new ControlError('channel.invalid', '频道名只能包含字母、数字、点、下划线和短横线', 422);
        }
        return $channel;
    }

    private function tvlistPath(string $channel): string
    {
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
