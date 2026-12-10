<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\RuntimeContext;
use Streaming\Infrastructure\ProcessBackend;
use Streaming\Infrastructure\StateStore;

final class App
{
    public static function load(): array
    {
        $config = require dirname(__DIR__, 2) . '/config/app.php';
        if (!is_array($config)) {
            throw new \RuntimeException('config/app.php 必须返回数组');
        }
        // 运行设置覆写：只合并白名单键，避免把任意内容注入配置。
        $overrideFile = dirname(__DIR__, 2) . '/config/runtime.json';
        if (is_file($overrideFile)) {
            $data = json_decode((string)@file_get_contents($overrideFile), true);
            if (is_array($data) && is_array($data['runtime'] ?? null)) {
                $allowed = ['tick_ms', 'max_spawn_per_cycle', 'log_keep_days', 'log_max_bytes_per_channel'];
                $runtime = is_array($config['runtime'] ?? null) ? $config['runtime'] : [];
                foreach ($allowed as $key) {
                    if (isset($data['runtime'][$key]) && is_numeric($data['runtime'][$key])) {
                        $runtime[$key] = (int)$data['runtime'][$key];
                    }
                }
                $config['runtime'] = $runtime;
            }
        }
        return $config;
    }

    public static function context(array $config): RuntimeContext
    {
        $capabilityFile = $config['paths']['root'] . '/var/state/capabilities.json';
        $capabilities = (new CapabilityProbe($config['ffmpeg'], $capabilityFile))->probe();
        return new RuntimeContext(
            root: $config['paths']['root'],
            paths: $config['paths'],
            ffmpeg: $config['ffmpeg'],
            ffprobe: $config['ffprobe'],
            capabilities: $capabilities,
        );
    }

    public static function planner(array $config): Planner
    {
        $registry = PluginRegistry::fromFile($config['paths']['config'] . '/plugins.php');
        return new Planner($registry, new ConfigValidator());
    }

    /** 插件扩展注册表（community 构建为空）。 */
    public static function extensions(array $config): ExtensionRegistry
    {
        return ExtensionRegistry::fromConfig($config);
    }

    public static function store(array $config): StateStore
    {
        return StateStore::open($config['paths']['state']);
    }

    public static function backend(array $config): ProcessBackend
    {
        return new ProcessBackend($config['paths']['logs'], $config['paths']['media']);
    }

    public static function reconcile(
        array $config,
        RuntimeContext $context,
        StateStore $store,
        bool $skipPreflight = false,
        ?Supervisor $supervisor = null,
    ): ReconcileEngine {
        return new ReconcileEngine(
            store: $store,
            loader: new ConfigLoader(),
            planner: self::planner($config),
            preflight: new PreflightRunner(),
            supervisor: $supervisor ?? self::supervisor($config, $store),
            context: $context,
            tvlistDir: $config['paths']['tvlist'],
            skipPreflight: $skipPreflight,
        );
    }

    public static function supervisor(array $config, StateStore $store): Supervisor
    {
        $hooksDir = (string)($config['paths']['hooks'] ?? (rtrim((string)($config['paths']['config'] ?? ''), '/\\') . '/hooks'));
        return new Supervisor($store, self::backend($config), new HookRunner($store, $hooksDir));
    }

    public static function streamTools(array $config): StreamTools
    {
        $tools = is_array($config['tools'] ?? null) ? $config['tools'] : [];
        $workDir = (string)($config['paths']['tools_work'] ?? (dirname((string)($config['paths']['state'] ?? '')) . '/tmp'));
        return new StreamTools(
            (string)($config['ffprobe'] ?? 'ffprobe'),
            (string)($tools['tcpdump'] ?? 'tcpdump'),
            (string)($tools['tshark'] ?? ''),
            $workDir,
        );
    }
}
