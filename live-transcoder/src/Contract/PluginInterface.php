<?php

declare(strict_types=1);

namespace Streaming\Contract;

interface PluginInterface
{
    public static function key(): string;

    public function manifest(): PluginManifest;

    public function schema(): ConfigSchema;

    public function plan(ChannelConfig $config, RuntimeContext $context): TaskPlan;

    public function cleanupPlan(ChannelConfig $config, RuntimeContext $context): ?array;
}
