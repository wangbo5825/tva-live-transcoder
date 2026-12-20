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
        $config = self::mergeRuntimeOverrides($config, dirname(__DIR__, 2) . '/config');
        // 工具路径覆写（T4-48）：config/tools.json 可配，环境变量优先。
        return self::mergeToolOverrides($config, dirname(__DIR__, 2) . '/config');
    }

    /**
     * 合并 config/runtime.json 的运行设置：数值键限白名单，枚举键（log_ffmpeg_level）非法回落默认。
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function mergeRuntimeOverrides(array $config, string $configDir): array
    {
        $overrideFile = rtrim($configDir, '/\\') . '/runtime.json';
        if (!is_file($overrideFile)) {
            return $config;
        }
        $data = json_decode((string)@file_get_contents($overrideFile), true);
        if (!is_array($data) || !is_array($data['runtime'] ?? null)) {
            return $config;
        }
        $allowed = ['tick_ms', 'max_spawn_per_cycle', 'log_keep_days', 'log_max_bytes_per_channel', 'segment_sweep_seconds'];
        $runtime = is_array($config['runtime'] ?? null) ? $config['runtime'] : [];
        foreach ($allowed as $key) {
            if (!isset($data['runtime'][$key])) {
                continue;
            }
            $value = $data['runtime'][$key];
            if (is_numeric($value)) {
                $runtime[$key] = (int)$value;
                continue;
            }
            // W66：切片兜底清理间隔允许 off 关闭（等价 0）。
            if ($key === 'segment_sweep_seconds' && is_string($value)
                && in_array(strtolower(trim($value)), ['off', 'false', 'disabled', 'no'], true)) {
                $runtime[$key] = 0;
            }
        }
        // ffmpeg 日志级别是枚举键：非法值静默回落默认 info（配置加载不能抛异常）。
        $level = $data['runtime']['log_ffmpeg_level'] ?? null;
        if (is_string($level) && in_array($level, RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $runtime['log_ffmpeg_level'] = $level;
        } elseif ($level !== null) {
            $runtime['log_ffmpeg_level'] = RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        // T4-77：是否保存完整输出（布尔键）。非法值（非 JSON 布尔）与级别一致静默回落默认 true；
        // 保存入口（ControlServer settings.save）对非布尔直接 422，不静默。
        $full = $data['runtime']['log_ffmpeg_full'] ?? null;
        if (is_bool($full)) {
            $runtime['log_ffmpeg_full'] = $full;
        } elseif ($full !== null) {
            $runtime['log_ffmpeg_full'] = RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        }
        $config['runtime'] = $runtime;
        return $config;
    }

    /**
     * T4-77：只刷新全局日志记录设置（log_ffmpeg_level / log_ffmpeg_full），供守护进程在
     * 运行设置保存后于下一次计划/对账时读取 config/runtime.json 生效；其余字段保持不变。
     */
    public static function withRuntimeLogSettings(RuntimeContext $context, string $configDir): RuntimeContext
    {
        $overrideFile = rtrim($configDir, '/\\') . '/runtime.json';
        if (!is_file($overrideFile)) {
            return $context;
        }
        $data = json_decode((string)@file_get_contents($overrideFile), true);
        if (!is_array($data) || !is_array($data['runtime'] ?? null)) {
            return $context;
        }
        $merged = self::mergeRuntimeOverrides(['runtime' => []], $configDir);
        $runtime = is_array($merged['runtime'] ?? null) ? $merged['runtime'] : [];
        $level = isset($runtime['log_ffmpeg_level']) && is_string($runtime['log_ffmpeg_level'])
            ? $runtime['log_ffmpeg_level']
            : $context->logFfmpegLevel;
        $full = array_key_exists('log_ffmpeg_full', $runtime) && is_bool($runtime['log_ffmpeg_full'])
            ? $runtime['log_ffmpeg_full']
            : $context->logFfmpegFull;
        if ($level === $context->logFfmpegLevel && $full === $context->logFfmpegFull) {
            return $context;
        }
        return $context->withLogSettings($level, $full);
    }

    /**
     * 合并 config/tools.json 的工具路径（ffmpeg/ffprobe/tcpdump/tshark/ip）。
     * 环境变量 TVA_FFMPEG/TVA_FFPROBE/TVA_TCPDUMP/TVA_TSHARK/TVA_IP 优先于文件。
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function mergeToolOverrides(array $config, string $configDir): array
    {
        $file = rtrim($configDir, '/\\') . '/tools.json';
        if (!is_file($file)) {
            return $config;
        }
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['tools'] ?? null)) {
            return $config;
        }
        $tools = is_array($config['tools'] ?? null) ? $config['tools'] : [];
        foreach (['ffmpeg', 'ffprobe', 'tcpdump', 'tshark', 'ip'] as $key) {
            $env = getenv('TVA_' . strtoupper($key));
            if ($env !== false && $env !== '') {
                continue;
            }
            $value = $data['tools'][$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value === '' || strlen($value) > 512 || str_contains($value, "\n") || str_contains($value, "\r")) {
                continue;
            }
            if ($key === 'ffmpeg' || $key === 'ffprobe') {
                $config[$key] = $value;
            } else {
                $tools[$key] = $value;
            }
        }
        $config['tools'] = $tools;
        return $config;
    }

    public static function context(array $config): RuntimeContext
    {
        $capabilityFile = $config['paths']['root'] . '/var/state/capabilities.json';
        $capabilities = (new CapabilityProbe($config['ffmpeg'], $capabilityFile))->probe();
        $level = (string)($config['runtime']['log_ffmpeg_level'] ?? RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL);
        if (!in_array($level, RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $level = RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        $full = $config['runtime']['log_ffmpeg_full'] ?? RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        if (!is_bool($full)) {
            $full = RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        }
        return new RuntimeContext(
            root: $config['paths']['root'],
            paths: $config['paths'],
            ffmpeg: $config['ffmpeg'],
            ffprobe: $config['ffprobe'],
            capabilities: $capabilities,
            logFfmpegLevel: $level,
            php: (string)($config['php'] ?? ''),
            storage: is_array($config['storage'] ?? null) ? (array)$config['storage'] : [],
            logFfmpegFull: $full,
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
            null,
            (string)($config['ffmpeg'] ?? 'ffmpeg'),
            (string)($tools['ip'] ?? 'ip'),
        );
    }
}
