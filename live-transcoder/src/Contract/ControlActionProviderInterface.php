<?php

declare(strict_types=1);

namespace Streaming\Contract;

/**
 * 控制面动作提供者（插件扩展点）：注册额外的 action。
 */
interface ControlActionProviderInterface
{
    /**
     * @return array<string, callable(array<string,mixed>):array<string,mixed>>
     */
    public function actions(): array;
}