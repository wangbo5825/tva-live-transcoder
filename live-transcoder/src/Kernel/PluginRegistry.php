<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\PluginInterface;

final class PluginRegistry
{
    /** @var array<string,class-string<PluginInterface>> */
    private array $map;

    public function __construct(array $map)
    {
        $this->map = $map;
    }

    public static function fromFile(string $file): self
    {
        $map = require $file;
        if (!is_array($map)) {
            throw new \RuntimeException("插件注册表无效: {$file}");
        }
        return new self($map);
    }

    public function create(string $type): PluginInterface
    {
        if (!isset($this->map[$type])) {
            throw new \RuntimeException("未知插件类型: {$type}");
        }
        $class = $this->map[$type];
        if (!class_exists($class)) {
            throw new \RuntimeException("插件类不存在: {$class}");
        }
        $plugin = new $class();
        if (!$plugin instanceof PluginInterface) {
            throw new \RuntimeException("插件未实现 PluginInterface: {$class}");
        }
        return $plugin;
    }

    /**
     * @return array<string,class-string<PluginInterface>>
     */
    public function all(): array
    {
        return $this->map;
    }
}
