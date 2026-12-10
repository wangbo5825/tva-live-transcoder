<?php

declare(strict_types=1);

namespace Streaming\Contract;

/**
 * 控制面动作中间件（插件扩展点）：在动作分发前执行。
 * 返回 null 表示放行；返回数组表示拒绝（沿用控制面响应结构）。
 */
interface ActionMiddlewareInterface
{
    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|null
     */
    public function beforeAction(string $action, array $payload): ?array;
}