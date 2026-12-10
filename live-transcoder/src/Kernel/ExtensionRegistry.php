<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ActionMiddlewareInterface;
use Streaming\Contract\AdminUiProviderInterface;
use Streaming\Contract\CapabilityProviderInterface;
use Streaming\Contract\ControlActionProviderInterface;
use Streaming\Contract\HealthContributorInterface;
use Streaming\Contract\RequestMiddlewareInterface;

/**
 * 插件扩展注册表（T6 社区核心 + 私有商用插件）。
 *
 * 核心代码只依赖本类与 src/Contract 下的接口；商用能力由 plugins/premium/plugin.php
 * 声明并在 enterprise 发行形态下加载。community 构建不包含 plugins/ 目录，注册表为空。
 */
final class ExtensionRegistry
{
    public const API_VERSION = 1;

    /** @var list<object> */
    private array $providers = [];

    /** @var list<string> */
    private array $loaded = [];

    private function __construct()
    {
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * @param list<object> $providers
     */
    public static function fromProviders(array $providers): self
    {
        $registry = new self();
        foreach ($providers as $provider) {
            if (is_object($provider)) {
                $registry->providers[] = $provider;
            }
        }
        $registry->loaded[] = 'test';
        return $registry;
    }

    /**
     * 扫描 plugins 目录下的插件入口并按元数据加载扩展（支持 Web 安装的插件）。
     *
     * @param array<string,mixed> $config
     */    public static function fromConfig(array $config): self
    {
        $root = dirname(__DIR__, 2);
        $registry = new self();
        foreach (glob($root . '/plugins/*/plugin.php') ?: [] as $file) {
            $dirName = basename(dirname($file));
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $dirName) !== 1) {
                continue;
            }
            $meta = self::loadMeta($file);
            if ($meta === null) {
                continue;
            }
            $name = (string)($meta['name'] ?? $dirName);
            $api = (int)($meta['apiVersion'] ?? 0);
            if ($api < 1 || $api > self::API_VERSION) {
                error_log('[extension] ' . $name . ' apiVersion unsupported: ' . $api);
                continue;
            }
            $coreVersion = (string)($meta['coreVersion'] ?? '');
            if ($coreVersion !== '' && !self::coreVersionMatches($coreVersion, (string)@file_get_contents($root . '/VERSION'))) {
                error_log('[extension] ' . $name . ' requires core ' . $coreVersion);
                continue;
            }
            $factory = $meta['providers'] ?? null;
            $providers = [];
            if (is_callable($factory)) {
                try {
                    $providers = (array)$factory(['root' => $root, 'config' => $config]);
                } catch (\Throwable $e) {
                    error_log('[extension] ' . $name . ' providers failed: ' . $e->getMessage());
                    continue;
                }
            } else {
                foreach ((array)($meta['providers'] ?? []) as $class) {
                    if (!is_string($class) || !class_exists($class)) {
                        error_log('[extension] ' . $name . ' missing provider class');
                        continue;
                    }
                    try {
                        $providers[] = new $class(['root' => $root, 'config' => $config]);
                    } catch (\Throwable $e) {
                        error_log('[extension] ' . $name . ' provider init failed: ' . $e->getMessage());
                    }
                }
            }
            foreach ($providers as $provider) {
                if (is_object($provider)) {
                    $registry->providers[] = $provider;
                }
            }
            $registry->loaded[] = $name;
        }
        return $registry;
    }

    /** @return array<string,mixed>|null */
    private static function loadMeta(string $file): ?array
    {
        try {
            $meta = require $file;
        } catch (\Throwable $e) {
            error_log('[extension] plugin.php load failed: ' . $e->getMessage());
            return null;
        }
        return is_array($meta) ? $meta : null;
    }
    private static function coreVersionMatches(string $constraint, string $version): bool
    {
        $version = trim($version);
        if ($version === '') {
            return true;
        }
        if (preg_match('/^>=\s*([0-9][0-9A-Za-z.\-]*)$/', trim($constraint), $m) === 1) {
            return version_compare($version, $m[1], '>=');
        }
        return true;
    }

    /** @return list<string> */
    public function loaded(): array
    {
        return $this->loaded;
    }

    /** @return list<RequestMiddlewareInterface> */
    public function middlewares(): array
    {
        return array_values(array_filter($this->providers, static fn ($p): bool => $p instanceof RequestMiddlewareInterface));
    }

    /** @return list<ActionMiddlewareInterface> */
    public function actionMiddlewares(): array
    {
        return array_values(array_filter($this->providers, static fn ($p): bool => $p instanceof ActionMiddlewareInterface));
    }

    /** @return array<string, callable> */
    public function actions(): array
    {
        $actions = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof ControlActionProviderInterface) {
                foreach ($provider->actions() as $name => $handler) {
                    if (is_string($name) && $name !== '' && is_callable($handler)) {
                        $actions[$name] = $handler;
                    }
                }
            }
        }
        return $actions;
    }

    /** @return list<array<string,mixed>> */
    public function navItems(): array
    {
        $items = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof AdminUiProviderInterface) {
                foreach ($provider->navItems() as $item) {
                    if (is_array($item)) {
                        $items[] = $item;
                    }
                }
            }
        }
        return $items;
    }

    /** @return array<string, array<string,mixed>> */
    public function pages(): array
    {
        $pages = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof AdminUiProviderInterface) {
                foreach ($provider->pages() as $path => $page) {
                    if (is_string($path) && is_array($page) && is_callable($page['render'] ?? null)) {
                        $pages[$path] = $page;
                    }
                }
            }
        }
        return $pages;
    }

    /** @return array<string,mixed> */
    public function health(): array
    {
        $payload = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof HealthContributorInterface) {
                foreach ($provider->health() as $key => $value) {
                    $payload[$key] = $value;
                }
            }
        }
        return $payload;
    }

    /** @return list<string> */
    public function doctorLines(): array
    {
        $lines = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof HealthContributorInterface) {
                foreach ($provider->doctorLines() as $line) {
                    if (is_string($line)) {
                        $lines[] = $line;
                    }
                }
            }
        }
        return $lines;
    }
    /**
     * 插件注册的可用能力键（CapabilityProviderInterface）。
     *
     * @return list<string>
     */
    public function capabilities(): array
    {
        $keys = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof CapabilityProviderInterface) {
                foreach ($provider->capabilities() as $key) {
                    if (is_string($key) && $key !== '') {
                        $keys[$key] = true;
                    }
                }
            }
        }
        return array_keys($keys);
    }

    /**
     * 能力目录状态（ledger 元数据 + 插件注册）。
     *
     * @return array<string, array{name:string,location:string,upgrade_text:string,state:string}>
     */
    public function capabilityStates(): array
    {
        return CapabilityCatalog::states($this->capabilities());
    }
}