<?php

declare(strict_types=1);

namespace Streaming\Contract;

/**
 * 管理面 UI 提供者（插件扩展点）：追加导航项与页面。
 *
 * 页面条目：path => ['methods'=>list<string>, 'public'=>bool, 'render'=>callable(array):string]
 * public=true 表示未登录也可访问（激活页等）。
 */
interface AdminUiProviderInterface
{
    /** @return list<array{group:string,key:string,href:string,label:string,icon?:string}> */
    public function navItems(): array;

    /** @return array<string, array{methods:list<string>, public?:bool, render:callable(array<string,mixed>):string}> */
    public function pages(): array;
}