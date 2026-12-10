<?php

declare(strict_types=1);

namespace Streaming\Contract;

/**
 * 能力提供者（插件扩展点）：注册本插件可用的能力键。
 */
interface CapabilityProviderInterface
{
    /** @return list<string> */
    public function capabilities(): array;
}