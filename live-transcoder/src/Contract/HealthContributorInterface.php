<?php

declare(strict_types=1);

namespace Streaming\Contract;

/**
 * 健康信息贡献者（插件扩展点）：合并进 /health 的 data，并追加 doctor 行。
 */
interface HealthContributorInterface
{
    /** @return array<string,mixed> */
    public function health(): array;

    /** @return list<string> */
    public function doctorLines(): array;
}