<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;
use Streaming\Contract\ConfigError;
use Streaming\Contract\PluginInterface;
use Streaming\Contract\RuntimeContext;
use Streaming\Contract\TaskPlan;

final class ConfigException extends \RuntimeException
{
    /**
     * @param list<ConfigError> $errors
     */
    public function __construct(public readonly array $errors, string $message = '配置校验失败')
    {
        parent::__construct($message);
    }
}

final class Planner
{
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly ConfigValidator $validator,
    ) {}

    public function pluginFor(ChannelConfig $config): PluginInterface
    {
        return $this->registry->create($config->type);
    }

    public function validate(ChannelConfig $config): PluginInterface
    {
        $plugin = $this->pluginFor($config);
        $errors = $this->validator->validate($plugin->schema(), $config->data);
        if ($errors !== []) {
            throw new ConfigException($errors);
        }
        return $plugin;
    }

    public function plan(ChannelConfig $config, RuntimeContext $context): TaskPlan
    {
        $plugin = $this->validate($config);
        return $plugin->plan($config, $context);
    }
}
