<?php

declare(strict_types=1);

namespace Streaming\Contract;

/**
 * HTTP 请求中间件（插件扩展点）：在核心路由前执行。
 * 返回 null 表示放行；返回响应数组表示拦截（status/headers/body）。
 */
interface RequestMiddlewareInterface
{
    /**
     * @return array{status:int,headers?:array<string,string>,body?:string}|null
     */
    public function handle(string $method, string $path): ?array;
}