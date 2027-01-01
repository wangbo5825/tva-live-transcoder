<?php

declare(strict_types=1);

namespace Streaming\Http;

/**
 * 服务端渲染视图。仅依赖数组数据，便于 API 与页面复用同一份状态。
 */
final class View
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * T4-79 D1：只读展示源地址/URL 前统一掩码凭据（复用 RunOutput → IncidentRecorder::sanitize），
     * 原始值只用于实际运行与可编辑表单的回填/提交。
     */
    private static function maskSource(mixed $value): string
    {
        return \Streaming\Kernel\RunOutput::sanitizeText((string)$value);
    }

    /**
     * 应用版本：读取发布包根目录 VERSION（缺失时回落 0.0.0），避免侧栏硬编码过期版本。
     */
    private static function appVersion(): string
    {
        $file = dirname(__DIR__, 2) . '/VERSION';
        $version = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        return $version !== '' ? $version : '0.0.0';
    }

    /**
     * 2026-12-28：静态资源版本参数（内容哈希）——部署后浏览器立即取新 app.js/app.css，避免旧缓存导致图卡停在“连接中”。
     */
    private static function assetUrl(string $path): string
    {
        $file = dirname(__DIR__, 2) . '/public' . $path;
        if (!is_file($file)) {
            return $path;
        }
        $hash = @hash_file('sha256', $file);
        return $path . ($hash !== false ? '?v=' . substr($hash, 0, 12) : '');
    }

    public static function layout(string $title, string $active, string $body, array $ctx = []): string
    {
        $csrf = self::e($ctx['csrf'] ?? '');
        $user = self::e($ctx['user'] ?? 'admin');
        $crumb = self::e($ctx['crumb'] ?? $title);
        $sub = self::e($ctx['sub'] ?? '');
        $online = (bool)($ctx['online'] ?? false);

        // 导航按原型分组：观测（总览/监控）、直播（频道/编码参数/服务访问）、系统。
        $nav = [
            ['group' => '观测', 'key' => 'dashboard', 'href' => '/', 'label' => '总览', 'icon' => 'grid'],
            ['group' => '观测', 'key' => 'monitor', 'href' => '/monitor', 'label' => '监控与告警', 'icon' => 'bell'],
            ['group' => '直播', 'key' => 'channels', 'href' => '/channels', 'label' => '频道', 'icon' => 'list'],
            ['group' => '直播', 'key' => 'profiles', 'href' => '/profiles', 'label' => '编码参数', 'icon' => 'layers'],
            ['group' => '直播', 'key' => 'services', 'href' => '/services', 'label' => '服务访问', 'icon' => 'globe'],
            ['group' => '系统', 'key' => 'system', 'href' => '/system', 'label' => '系统', 'icon' => 'sliders'],
            ['group' => '系统', 'key' => 'api', 'href' => '/system/api', 'label' => 'API 与集成', 'icon' => 'layers'],
        ];

        $navHtml = '';
        $lastGroup = null;
        foreach ($nav as $item) {
            if ($item['group'] !== $lastGroup) {
                $navHtml .= '<div class="nav-group">' . self::e($item['group']) . '</div>';
                $lastGroup = $item['group'];
            }
            $isActive = $active === $item['key'] ? ' active' : '';
            $navHtml .= '<a class="nav-item' . $isActive . '" href="' . self::e($item['href']) . '">'
                . self::icon($item['icon'])
                . '<span class="nav-label">' . self::e($item['label']) . '</span></a>';
        }

        // 插件追加的导航项（与核心导航并列，按 group 分组）。
        foreach ((array)($ctx['navItems'] ?? []) as $item) {
            if (!is_array($item) || (string)($item['href'] ?? '') === '') {
                continue;
            }
            $group = (string)($item['group'] ?? '');
            if ($group !== '' && $group !== $lastGroup) {
                $navHtml .= '<div class="nav-group">' . self::e($group) . '</div>';
                $lastGroup = $group;
            }
            $isActive = $active === (string)($item['key'] ?? '') ? ' active' : '';
            $navHtml .= '<a class="nav-item' . $isActive . '" href="' . self::e((string)$item['href']) . '">'
                . self::icon((string)($item['icon'] ?? 'grid'))
                . '<span class="nav-label">' . self::e((string)($item['label'] ?? '')) . '</span></a>';
        }

        $health = $online
            ? '<span class="health-pill"><span class="dot"></span>服务正常</span>'
            : '<span class="health-pill warn"><span class="dot"></span>服务异常</span>';

        return '<!doctype html>
<html lang="zh-CN" class="mode-simple">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="' . $csrf . '">
<meta name="app-base" content="/admin">
<title>' . self::e($title) . ' · Live Transcoder</title>
<script>try{var m=localStorage.getItem("tva_ui_mode");document.documentElement.className=(m==="advanced"?"mode-advanced":"mode-simple");}catch(e){document.documentElement.className="mode-simple";}</script>
<link rel="stylesheet" href="' . self::assetUrl('/assets/app.css') . '">
<link rel="icon" href="data:,">
</head>
<body data-page="' . self::e($active) . '">
<div class="app">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mark">' . self::icon('play') . '</div>
      <div>
        <div class="brand-title">Live Transcoder</div>
        <div class="brand-sub">streaming2026</div>
      </div>
    </div>
    <nav class="nav" aria-label="主导航">
      <div class="nav-group">控制台</div>
      ' . $navHtml . '
    </nav>
    <div class="sidebar-foot">
      live-transcoder ' . self::e(self::appVersion()) . '<br>
      <a href="/legacy">兼容模式（旧版界面）</a>
    </div>
  </aside>

  <div class="main">
    <header class="topbar">
      <div class="crumb"><strong>' . $crumb . '</strong><span>' . $sub . '</span></div>
      <div class="top-actions">
        ' . $health . '
        <button class="btn btn-sm mode-toggle" type="button" data-action="toggle-ui-mode" title="切换简单模式 / 高级模式">高级模式</button>
        <button class="btn btn-sm" data-action="refresh">刷新</button>
        <a class="btn btn-sm" href="/account/password">改密</a>
        <span class="avatar" title="' . $user . '">' . self::e(strtoupper(substr((string)($ctx['user'] ?? 'a'), 0, 1))) . '</span>
        <form method="post" action="/logout" class="inline-form">
          <input type="hidden" name="_csrf" value="' . $csrf . '">
          <button class="btn btn-sm btn-ghost" type="submit">退出</button>
        </form>
      </div>
    </header>
    <main class="content">' . $body . '</main>
  </div>
</div>
<div class="toast" id="toast" aria-live="polite"></div>
<div id="modal-root"></div>
<script src="' . self::assetUrl('/assets/app.js') . '"></script>
</body>
</html>';
    }

    public static function login(string $error = '', string $csrf = '', bool $changed = false): string
    {
        $errorHtml = $error !== '' ? '<div class="inline-note warn">' . self::e($error) . '</div>' : '';
        $changedHtml = $changed ? '<div class="inline-note ok">密码已修改，请使用新密码重新登录。</div>' : '';
        return '<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>登录 · Live Transcoder</title>
<link rel="stylesheet" href="' . self::assetUrl('/assets/app.css') . '">
<link rel="icon" href="data:,">
</head>
<body class="login-body">
  <div class="login-card">
    <div class="login-brand">
      <div class="brand-mark">' . self::icon('play') . '</div>
      <div>
        <div class="brand-title">Live Transcoder</div>
        <div class="brand-sub">streaming2026 管理台</div>
      </div>
    </div>
    <p class="login-hint">请输入管理员用户名与密码。账号由命令行 <code>tvatask user:init</code> 初始化，不提供页面自助注册。</p>
    ' . $changedHtml . $errorHtml . '
    <form method="post" action="/login" class="stack-form">
      <input type="hidden" name="_csrf" value="' . self::e($csrf) . '">
      <div class="field">
        <label for="username">用户名</label>
        <input id="username" name="username" type="text" autocomplete="username" autofocus required>
      </div>
      <div class="field">
        <label for="password">密码 <span class="login-help"><details><summary>?</summary><div class="hint">忘记密码可在服务器执行 <code>bin/tvatask user:passwd</code>；守护进程未运行也可用。</div></details></span></label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
      </div>
      <button class="btn btn-primary btn-block" type="submit">登录</button>
    </form>
  </div>
</body>
</html>';
    }

    /**
     * 修改密码页（新界面，中文）。
     *
     * @param array<string,mixed> $ctx
     */
    public static function accountPassword(string $error, array $ctx): string
    {
        $errorHtml = $error !== '' ? '<div class="inline-note bad">' . self::e($error) . '</div>' : '';
        $csrf = self::e($ctx['csrf'] ?? '');
        $body = '
<div class="page-head">
  <div><h1 class="page-title">修改密码</h1><div class="page-sub">修改后当前会话失效，需重新登录</div></div>
  <div class="page-actions"><a class="btn" href="/">返回总览</a></div>
</div>
' . $errorHtml . '
<section class="card" style="max-width:520px">
  <div class="card-hd"><div><h3 class="card-title">管理员密码</h3><div class="card-sub">至少 8 位；忘记密码可用 CLI 重置</div></div></div>
  <div class="card-bd">
    <form method="post" action="/account/password" class="stack-form">
      <input type="hidden" name="_csrf" value="' . $csrf . '">
      <div class="field"><label for="current">当前密码</label>
        <input id="current" name="current" type="password" autocomplete="current-password" required></div>
      <div class="field"><label for="newpass">新密码</label>
        <input id="newpass" name="password" type="password" autocomplete="new-password" minlength="8" required></div>
      <div class="field"><label for="confirm">确认新密码</label>
        <input id="confirm" name="confirm" type="password" autocomplete="new-password" minlength="8" required></div>
      <button class="btn btn-primary" type="submit">保存新密码</button>
    </form>
  </div>
</section>';
        return self::layout('修改密码', 'dashboard', $body, $ctx + ['crumb' => '账户 / 修改密码', 'sub' => '安全']);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */

    /**
     * 授权激活页（未登录可访问；T4-71）。
     *
     * @param array<string,mixed> $data
     */
    /**
     * 2026-12-28：主机资源图卡骨架（实际曲线由 app.js 自绘 SVG 更新）。
     */
    private static function hostChartCard(string $key, string $title, string $subtitle, string $unit, string $color): string
    {
        return '<article class="host-chart-card" data-host-metric="' . self::e($key) . '" data-host-unit="' . self::e($unit) . '" style="--host-color:' . self::e($color) . '">'
            . '<header class="host-chart-head"><div><div class="host-chart-title"><span class="host-legend-dot"></span>' . self::e($title) . '</div>'
            . '<div class="host-chart-sub">' . self::e($subtitle) . '</div></div>'
            . '<div class="host-chart-now"><strong data-host-current>—</strong><span data-host-current-unit>' . self::e($unit) . '</span></div></header>'
            . '<div class="host-chart-canvas" data-host-canvas><svg class="host-svg" viewBox="0 0 720 170" preserveAspectRatio="none" aria-hidden="true"></svg>'
            . '<div class="host-chart-empty" data-host-empty hidden></div></div>'
            . '<footer class="host-chart-foot"><span data-host-meta>峰值 — · 均值 —</span><span data-host-note></span></footer></article>';
    }

    public static function dashboard(array $data, array $ctx): string
    {
        $stats = $data['stats'] ?? [];
        $events = $data['events'] ?? [];
        $channels = $data['channels'] ?? [];
        $hostSeries = is_array($data['hostSeries'] ?? null) ? $data['hostSeries'] : null;
        $hostJson = json_encode(
            $hostSeries ?? [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        ) ?: '{}';
        $hostRanges = ['5m' => '5 分钟', '30m' => '30 分钟', '1h' => '1 小时', '6h' => '6 小时', '24h' => '24 小时'];
        $hostRangeHtml = '';
        foreach ($hostRanges as $rangeKey => $rangeLabel) {
            $hostRangeHtml .= '<button type="button" class="host-range' . ($rangeKey === '30m' ? ' active' : '') . '" data-host-range="' . $rangeKey . '">' . $rangeLabel . '</button>';
        }
        $hostCards = self::hostChartCard('cpu', 'CPU 使用率', '处理器', '%', '#0ea5e9')
            . self::hostChartCard('memory', '内存使用率', '物理内存', '%', '#8b5cf6')
            . self::hostChartCard('network', '网络吞吐', 'rx / tx 聚合（排除 lo）', 'B/s', '#10b981')
            . self::hostChartCard('gpu', 'GPU 使用率', '显存与利用率', '%', '#f59e0b');

        $rows = '';
        foreach (array_slice($channels, 0, 8) as $channel) {
            $rows .= self::channelRowCompact($channel);
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="5"><div class="empty">还没有频道，创建后会自动出现在这里。</div></td></tr>';
        }

        $body = '
<div class="page-head">
  <div><h1 class="page-title">总览</h1><div class="page-sub">频道状态、任务与最近事件</div></div>
  <div class="page-actions"><a class="btn" href="/channels">频道列表</a><a class="btn btn-primary" href="/system">系统状态</a></div>
</div>
<div class="kpi-grid">
  <div class="kpi"><div class="kpi-label">频道总数</div><div class="kpi-value">' . (int)($stats['total'] ?? 0) . '</div><div class="kpi-foot">已配置</div></div>
  <div class="kpi green"><div class="kpi-label">运行中</div><div class="kpi-value">' . (int)($stats['running'] ?? 0) . '</div><div class="kpi-foot">当前运行</div></div>
  <div class="kpi amber"><div class="kpi-label">降级</div><div class="kpi-value">' . (int)($stats['degraded'] ?? 0) . '</div><div class="kpi-foot">输出异常</div></div>
  <div class="kpi red"><div class="kpi-label">失败</div><div class="kpi-value">' . (int)($stats['failed'] ?? 0) . '</div><div class="kpi-foot">启动失败或已暂停</div></div>
  <div class="kpi gray"><div class="kpi-label">已停止</div><div class="kpi-value">' . (int)($stats['stopped'] ?? 0) . '</div><div class="kpi-foot">当前停止</div></div>
  <div class="kpi"><div class="kpi-label">任务运行</div><div class="kpi-value">' . (int)($stats['tasks_running'] ?? 0) . ' / ' . (int)($stats['tasks_total'] ?? 0) . '</div><div class="kpi-foot">转码任务</div></div>
</div>

<section class="card host-monitor" id="host-monitor" data-endpoint="/api/v1/host/metrics" data-range="30m" data-sample-seconds="2">
  <div class="card-hd host-monitor-hd">
    <div><h3 class="card-title">主机资源</h3><div class="card-sub">CPU / 内存 / 网络 / GPU · Netdata 风格历史曲线（每 2 秒采样，保留 24 小时）</div></div>
    <div class="host-toolbar"><div class="host-ranges" role="group" aria-label="时间范围">' . $hostRangeHtml . '</div><span class="host-live" id="host-live"><span class="host-live-dot"></span>连接中…</span></div>
  </div>
  <div class="card-bd">
    <div class="host-charts" id="host-charts">' . $hostCards . '</div>
    <div class="host-empty" id="host-empty" hidden></div>
    <div class="host-tooltip" id="host-tooltip" hidden></div>
  </div>
</section>
<script type="application/json" id="host-series-init">' . $hostJson . '</script>

<div class="grid-2">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">频道概览</h3><div class="card-sub">最高 8 个频道</div></div><a class="btn btn-sm" href="/channels">全部频道</a></div>
    <div class="table-wrap"><table>
      <thead><tr><th>频道</th><th>状态</th><th>主源</th><th>输出</th><th class="right">操作</th></tr></thead>
      <tbody>' . $rows . '</tbody>
    </table></div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">最近事件</h3><div class="card-sub">最近 8 条</div></div></div>
    <div class="card-bd" style="padding-top:4px">' . self::eventList($events, 8) . '</div>
  </section>
</div>';

        return self::layout('总览', 'dashboard', $body, $ctx + ['crumb' => '总览', 'sub' => '系统与任务健康']);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */
    public static function channels(array $data, array $ctx): string
    {
        $channels = $data['channels'] ?? [];
        $rows = '';
        foreach ($channels as $channel) {
            $name = (string)$channel['name'];
            $key = self::stateKey((string)$channel['observed']);
            $outputs = implode(' / ', array_map(
                static fn (array $output): string => (string)($output['type'] ?: $output['name']),
                $channel['outputs'] ?? []
            ));
            $quality = is_array($channel['quality'] ?? null) ? $channel['quality'] : null;
            $channelId = (string)($channel['channel_id'] ?? '');
            $type = (string)($channel['type'] ?? '');
            $update = is_array($channel['recent_update'] ?? null) ? $channel['recent_update'] : null;
            $cache = is_array($channel['cache'] ?? null) ? $channel['cache'] : null;
            $recentUpdateText = '—';
            if ($update !== null) {
                $uState = (string)($update['state'] ?? 'unknown');
                if (in_array($uState, ['stopped', 'paused', 'idle'], true)) {
                    $recentUpdateText = self::updateStateLabel($uState);
                } elseif (($update['age_ms'] ?? null) !== null) {
                    $recentUpdateText = self::formatDurationMs((int)$update['age_ms']) . '前'
                        . ($uState !== 'normal' && $uState !== 'unknown' ? ' · ' . self::updateStateLabel($uState) : '');
                }
            }
            $cacheText = self::cacheCellText($cache);
            $bitrate = $channel['bitrate_kbps'] ?? null;
            $uptime = $channel['uptime_seconds'] ?? null;
            $restarts = (int)($channel['restarts'] ?? 0);
            $lastEvent = is_array($channel['last_event'] ?? null) ? $channel['last_event'] : null;
            $lastEventText = $lastEvent === null
                ? '—'
                : self::eventKindLabel((string)($lastEvent['kind'] ?? '')) . ' · ' . self::formatAge((int)($lastEvent['at'] ?? 0));
            $maskedSource = self::maskSource($channel['source'] ?? '');
            $sourceHtml = '<span class="source-url" title="' . self::e($maskedSource) . '">' . self::e($maskedSource ?: '—') . '</span>';
            $publish = is_array($channel['publish'] ?? null) ? $channel['publish'] : null;
            $rows .= '<tr data-status="' . self::e($key) . '" data-quality="' . self::e((string)($quality['state'] ?? 'none')) . '" data-search="' . self::e(strtolower($name . ' ' . $maskedSource)) . '">'
                . '<td><a class="name" href="/channels/' . rawurlencode($name) . '">' . self::e($name) . '</a>'
                . '<div class="sub">' . ($channelId !== '' ? '#' . self::e($channelId) : '') . '<span class="adv-only">' . ($channelId !== '' ? ' · ' : '') . self::e($type) . '</span>'
                . (!empty($channel['publish_custom']) ? ' · 自定义输出目录，未通过服务访问提供' : '')
                . ($publish !== null ? ' · ' . self::publishPill($publish) : '') . '</div></td>'
                . '<td>' . self::statePill((string)$channel['observed']) . '<div class="sub">' . self::e(self::comboInfo((string)$channel['desired'], (string)$channel['observed'])['text']) . '</div></td>'
                . '<td>' . self::qualityCell($quality) . '</td>'
                . '<td class="adv-only">' . self::e($type ?: '—') . '</td>'
                . '<td class="simple-only">' . $sourceHtml . '</td>'
                . '<td class="adv-only">' . $sourceHtml . '</td>'
                . '<td class="adv-only">' . self::e($outputs ?: '—') . '<div class="sub">' . count($channel['outputs'] ?? []) . ' 路输出</div></td>'
                . '<td class="simple-only">' . self::e($recentUpdateText) . '</td>'
                . '<td class="simple-only">' . self::e($cacheText) . '</td>'
                . '<td class="adv-only">' . ($bitrate !== null && $bitrate !== '' ? self::e((string)(int)$bitrate) . ' kbps' : '—') . '</td>'
                . '<td class="adv-only">—</td>'
                . '<td class="adv-only">' . $restarts . ' 次<div class="sub">' . ($uptime !== null ? '运行 ' . self::e(self::formatDurationSeconds((int)$uptime)) : '未运行') . '</div></td>'
                . '<td class="adv-only">' . self::e($lastEventText) . '</td>'
                . '<td class="right"><div class="row-actions">'
                . self::actionButtons($name, (string)$channel['observed'], (string)$channel['desired'])
                . '<a class="btn btn-sm" href="/channels/' . rawurlencode($name) . '">详情</a></div></td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="5"><div class="empty">暂无频道</div></td></tr>';
        }

        $headCells = '<th>频道</th><th>状态</th><th>质量</th>'
            . '<th class="adv-only">类型</th>'
            . '<th class="simple-only">输入摘要</th><th class="adv-only">主源</th>'
            . '<th class="adv-only">输出</th>'
            . '<th class="simple-only">最近更新</th><th class="simple-only">缓存大小</th>'
            . '<th class="adv-only">当前码率</th><th class="adv-only">CPU / 内存</th>'
            . '<th class="adv-only">重启 / 运行时长</th><th class="adv-only">最近事件</th>'
            . '<th class="right">操作</th>';

        $body = '
<div class="page-head">
  <div><h1 class="page-title">频道</h1><div class="page-sub">' . count($channels) . ' 个频道 · 实时状态</div></div>
  <div class="page-actions"><a class="btn btn-primary" href="/channels/new">新建频道</a></div>
</div>
<div class="toolbar">
  <div class="seg" id="status-filter">
    <button class="active" data-filter="all">全部</button>
    <button data-filter="running">运行</button>
    <button data-filter="degraded">降级</button>
    <button data-filter="failed">失败</button>
    <button data-filter="stopped">停止</button>
  </div>
  <div class="search">
    ' . self::icon('search') . '
    <input id="channel-search" type="text" placeholder="搜索频道或源地址">
  </div>
</div>
<section class="card">
  <div class="table-wrap"><table>
    <thead><tr>' . $headCells . '</tr></thead>
    <tbody id="channel-rows">' . $rows . '</tbody>
  </table></div>
</section>
<div class="empty" id="channel-empty" style="display:none">没有匹配的频道</div>';

        $body = '<div class="toolbar adv-only">'
            . '<a class="btn" href="/profiles" title="在编码参数页点击「切换版本」，频道可选择全部频道">批量切换版本</a>'
            . '</div>' . $body;

        return self::layout('频道', 'channels', $body, $ctx + ['crumb' => '频道', 'sub' => '列表与批量操作']);
    }

    /**
     * @param array<string,mixed> $ctx
     */
    public static function newChannel(array $ctx): string
    {
        // W65：默认输出目录从配置的媒体根目录（paths.media）派生，不再写死固定盘路径。
        $media = rtrim((string)($ctx['media'] ?? ''), '/\\');
        $defaultTarget = $media !== '' ? $media . '/hls/new-channel' : '';
        $profiles = [];
        foreach ((array)($ctx['profiles'] ?? []) as $profile) {
            if (is_array($profile) && (string)($profile['name'] ?? '') !== '') {
                $profiles[] = (string)$profile['name'];
            }
        }
        $defaultProfile = '';
        foreach (['h264-720', 'h264-360'] as $candidate) {
            if (in_array($candidate, $profiles, true)) {
                $defaultProfile = $candidate;
                break;
            }
        }
        if ($defaultProfile === '' && $profiles !== []) {
            $defaultProfile = $profiles[0];
        }
        $prefill = is_array($ctx['prefill'] ?? null) ? $ctx['prefill'] : [];
        $prefillName = (string)($prefill['name'] ?? '');
        $prefillId = (string)($prefill['channel_id'] ?? '');
        $prefillUrl = (string)($prefill['url'] ?? '');
        $prefillProfile = (string)($prefill['profile'] ?? '');
        if ($prefillProfile === '' || ($profiles !== [] && !in_array($prefillProfile, $profiles, true))) {
            $prefillProfile = $defaultProfile;
        }
        $prefillDesc = (string)($prefill['description'] ?? '');
        $advanced = (bool)($ctx['advanced'] ?? false);
        // T4-81：有可用内存盘时新配置默认输出存储为 memory（deleteThreshold 1）；否则磁盘并提示。
        $tmpfs = is_array($ctx['tmpfs'] ?? null) ? $ctx['tmpfs'] : [];
        $tmpfsDefaultMount = (string)($tmpfs['default'] ?? '');
        $tmpfsDefaultFree = 0;
        foreach ((array)($tmpfs['mounts'] ?? []) as $entry) {
            if (is_array($entry) && (string)($entry['mount'] ?? '') === $tmpfsDefaultMount) {
                $tmpfsDefaultFree = (int)($entry['free'] ?? 0);
                break;
            }
        }
        $tmpfsDefaultQuota = 0;
        if ($tmpfsDefaultMount !== '') {
            $tmpfsDefaultQuota = (int)min(1073741824, floor($tmpfsDefaultFree * 0.5));
            $tmpfsDefaultQuota = max(min($tmpfsDefaultQuota, (int)floor($tmpfsDefaultFree * 0.8)), min(16777216, (int)floor($tmpfsDefaultFree * 0.8)));
        }
        $useMemoryDefault = $tmpfsDefaultMount !== '';
        $serviceRoot = (string)($tmpfs['serviceRoot'] ?? 'streaming2026/live-transcoder');
        // T4-98：快速配置默认输出目录跟随服务访问缺省根（<缺省根>/<频道ID>/）。
        $pubSettingsForHint = is_array($ctx['publishSettings']['settings'] ?? null) ? (array)$ctx['publishSettings']['settings'] : [];
        $followForHint = \Streaming\Kernel\PublishSettings::followTarget(
            ['paths' => ['media' => $media], 'storage' => ['tmpfs' => ['serviceRoot' => $serviceRoot, 'preferMount' => ''], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1]],
            $pubSettingsForHint,
            'new-channel'
        );
        if ((string)(\Streaming\Kernel\PublishSettings::resolve($pubSettingsForHint)['root'] ?? 'auto') === 'auto' && $tmpfsDefaultMount === '') {
            $followForHint = ['type' => 'disk', 'root' => $media !== '' ? $media . '/hls/new-channel' : '', 'mode' => 'disk', 'mount' => ''];
        }
        $followTypeLabel = ['memory' => '内存盘', 'disk' => '磁盘', 'custom' => '自定义目录'][$followForHint['type']] ?? '磁盘';
        $followPrefix = (string)(\Streaming\Kernel\PublishSettings::resolve($pubSettingsForHint)['defaultPath'] ?? '/');
        $quickStorageHint = '默认输出目录跟随服务访问：缺省路径 ' . self::e($followPrefix) . ' 根下 &lt;频道ID&gt;/（'
            . self::e($followTypeLabel) . '，目录类型 ' . self::e($followTypeLabel) . '）'
            . ($useMemoryDefault ? '；内存盘配额默认 '
                . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes($tmpfsDefaultQuota))
                . '（可显式覆盖，留空自动派生 min(1GiB, 可用×50%)），停止或删除频道会清空内存输出' : '')
            . '；需要自定义目录或调整配额请展开高级配置';

        if ($advanced) {
            // T4-85/T4-89：展开高级配置（原完整步骤向导），带入已填的 5 项。
            $values = [
                'channel' => $prefillName, 'type' => 'transcode', 'enabled' => 'true', 'desc' => $prefillDesc,
                'publishPolicy' => 'auto',
                'channel_id' => $prefillId,
                'inputs' => [['url' => $prefillUrl !== '' ? $prefillUrl : 'rtsp://127.0.0.1/live/new-channel', 'proto' => 'auto', 'priority' => '10']],
                'outputs' => [[
                    'name' => 'hls', 'type' => 'hls', 'profile' => $prefillProfile,
                    'pathMode' => 'follow', 'target' => '', 'segment' => '10', 'list' => '6',
                    'deleteThreshold' => $useMemoryDefault ? '1' : '3',
                    'storageMode' => $useMemoryDefault ? 'memory' : 'disk',
                    'storageMount' => '',
                    'storageRoot' => '',
                ]],
                // W70/T4-46：存储类型与内存盘配额/保留期/根目录（新配置默认 disk/无 type；内存输出用配额）。
                'storage' => [
                    'type' => 'disk', 'root' => '',
                    'maxBytes' => $useMemoryDefault ? (string)$tmpfsDefaultQuota : '',
                    'maxAge' => $useMemoryDefault ? '10m' : '0',
                ],
            ];
            $template = "#type transcode\n#enabled true\n"
                . ($prefillDesc !== '' ? "#description {$prefillDesc}\n" : '')
                . '#inputs.0.url ' . ($prefillUrl !== '' ? $prefillUrl : 'rtsp://127.0.0.1/live/new-channel') . "\n"
                . "#outputs.0.name hls\n#outputs.0.type hls\n#outputs.0.profile " . $prefillProfile . "\n"
                . "#outputs.0.pathMode follow\n"
                . ($useMemoryDefault
                    ? "#outputs.0.storage.mode memory\n#storage.maxBytes {$tmpfsDefaultQuota}\n#storage.maxAge 10m\n#outputs.0.deleteThreshold 1\n"
                    : "#outputs.0.storage.mode disk\n#outputs.0.deleteThreshold 3\n");
            return self::layout('新建频道（高级配置）', 'channels', self::wizard('new', $values, $template, '', $ctx),
                $ctx + ['crumb' => '频道 / 新建 / 高级配置', 'sub' => '高级配置与预检']);
        }

        // T4-85：快速配置（默认）——只暴露 5 项：频道名、频道 ID、输入地址、编码配置、描述。
        $profileOptions = '';
        foreach ($profiles as $pName) {
            $profileOptions .= '<option value="' . self::e($pName) . '"' . ($pName === $prefillProfile ? ' selected' : '') . '>' . self::e($pName) . '</option>';
        }
        if ($profileOptions === '') {
            $profileOptions = '<option value="">（尚未配置编码参数）</option>';
        }
        $quick = '
<div class="page-head">
  <div><h1 class="page-title">新建频道</h1><div class="page-sub">填写 5 项即可创建；其余使用默认值，需要时再展开高级配置</div></div>
  <div class="page-actions"><a class="btn" href="/channels">返回</a></div>
</div>
<section class="card" id="quick-create-card">
  <div class="card-hd"><div><h3 class="card-title">快速配置</h3><div class="card-sub">频道名 → 描述 → 频道 ID → 输入地址 → 编码配置</div></div><span class="pill info">5 项</span></div>
  <div class="card-bd">
    <form id="quick-create-form" autocomplete="off">
      <div class="form-grid">
        <div class="field"><label for="new-channel-name">频道名 *</label>
          <input id="new-channel-name" name="name" type="text" value="' . self::e($prefillName) . '" required pattern="[A-Za-z0-9][A-Za-z0-9._-]{0,127}" placeholder="例如 cctv1">
          <div class="hint">仅字母、数字、点、下划线、短横线，且以字母或数字开头；不支持中文和空格；最长 128 字符</div></div>
        <div class="field full"><label for="new-channel-desc">描述</label>
          <input id="new-channel-desc" name="description" type="text" value="' . self::e($prefillDesc) . '" maxlength="200" placeholder="可选，最多 200 字">
          <div class="hint">位于频道名下方；仅备注与展示，不影响运行、不改动其他配置</div></div>
        <div class="field"><label for="new-channel-id">频道 ID</label>
          <div class="config-actions">
            <input id="new-channel-id" type="text" value="' . self::e($prefillId) . '" placeholder="4–12 位小写字母或数字" pattern="[a-z0-9]{4,12}">
            <button class="btn" type="button" data-action="suggest-channel-id">重新生成</button>
          </div>
          <div class="hint">默认按频道名自动生成；可手填，创建后不可修改</div></div>
        <div class="field full"><label for="new-channel-url">输入地址 *</label>
          <input id="new-channel-url" name="url" type="text" value="' . self::e($prefillUrl) . '" required placeholder="rtsp://… / http://… / 本地文件路径">
          <div class="hint">只填一个主源地址，协议自动识别</div></div>
        <div class="field"><label for="new-channel-profile">编码配置 *</label>
          <select id="new-channel-profile">' . $profileOptions . '</select>
          <div class="hint"><a href="/profiles">管理编码参数</a></div></div>
      </div>
      <div class="inline-note" id="quick-storage-hint" style="margin-top:8px">' . $quickStorageHint . '</div>
      <div class="config-actions" style="margin-top:14px">
        <button class="btn btn-primary" type="submit" data-action="quick-create">创建频道</button>
        <button class="btn" type="button" data-action="quick-expand-advanced">展开高级配置</button>
        <a class="btn" href="/channels">取消</a>
        <span class="hint">创建后默认启用并自动启动，同时自动发布；启动或发布失败都会保留频道并提示重试</span>
      </div>
      <div id="quick-create-result"></div>
    </form>
  </div>
</section>';
        return self::layout('新建频道', 'channels', $quick, $ctx + ['crumb' => '频道 / 新建', 'sub' => '快速配置']);
    }

    /**
     * 编辑频道：与新建共用同一向导，字段从现有 tvlist 回填（支持多输入/多输出）。
     *
     * @param array<string,mixed> $info
     * @param array<string,mixed> $ctx
     */
    public static function editChannel(string $name, array $info, array $ctx): string
    {
        $raw = (string)($info['raw'] ?? '');
        $fields = self::wizardArrays($raw);
        $fields['channel'] = $name;
        $fields['channel_id'] = (string)($info['channel_id'] ?? '');
        $digest = (string)($info['digest'] ?? '');
        return self::layout('编辑频道', 'channels', self::wizard('edit', $fields, $raw, $digest, $ctx),
            $ctx + ['crumb' => '频道 / ' . $name . ' / 编辑', 'sub' => '编辑与预检']);
    }

    /**
     * 从 tvlist 原文提取向导字段与输入/输出数组。
     *
     * @return array{channel:string,type:string,enabled:string,desc:string,inputs:list<array<string,string>>,outputs:list<array<string,string>>}
     */
    private static function wizardArrays(string $raw): array
    {
        $map = [];
        $desc = '';
        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '//')) {
                if ($desc === '') {
                    $desc = trim(substr($line, 2));
                }
                continue;
            }
            if (!str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s+/', trim(substr($line, 1)), 2) ?: [];
            if (isset($parts[1])) {
                $map[trim($parts[0])] = trim($parts[1]);
            }
        }

        $inputs = [];
        $outputs = [];
        foreach ($map as $key => $value) {
            if (preg_match('/^inputs\.(\d+)\.(.+)$/', $key, $m) === 1) {
                $inputs[(int)$m[1]][$m[2]] = $value;
            } elseif (preg_match('/^outputs\.(\d+)\.(.+)$/', $key, $m) === 1) {
                $outputs[(int)$m[1]][$m[2]] = $value;
            }
        }
        ksort($inputs);
        ksort($outputs);

        $inList = [];
        foreach ($inputs as $row) {
            $kind = strtolower((string)($row['kind'] ?? 'url')) === 'test' ? 'test' : 'url';
            $inList[] = [
                'url' => (string)($row['url'] ?? ''),
                'proto' => (string)($row['format'] ?? ($row['protocol'] ?? 'auto')),
                'format' => (string)($row['format'] ?? 'auto'),
                'role' => (string)($row['role'] ?? 'video'),
                'rtspTransport' => (string)($row['rtspTransport'] ?? 'tcp'),
                'bufferSize' => (string)($row['bufferSize'] ?? '0'),
                'timeout' => (string)($row['timeout'] ?? '0'),
                'priority' => (string)($row['priority'] ?? '10'),
                'kind' => $kind,
                'loop' => filter_var($row['loop'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
                'pattern' => (string)($row['test.pattern'] ?? 'smptebars'),
                'size' => (string)($row['test.size'] ?? '1280x720'),
                'rate' => (string)($row['test.rate'] ?? '25'),
                'duration' => (string)($row['test.duration'] ?? ''),
                'audio' => (string)($row['test.audio'] ?? 'sine'),
                'frequency' => (string)($row['test.frequency'] ?? '1000'),
                'timecode' => filter_var($row['test.timecode'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
                'font' => (string)($row['test.fontFile'] ?? ''),
            ];
        }
        $outList = [];
        foreach ($outputs as $row) {
            $outList[] = [
                'name' => (string)($row['name'] ?? ''),
                'type' => (string)($row['type'] ?? 'hls'),
                'profile' => (string)($row['profile'] ?? ''),
                'target' => (string)($row['path'] ?? ($row['url'] ?? '')),
                'segment' => (string)($row['segment'] ?? '10'),
                'list' => (string)($row['list'] ?? '6'),
                'deleteThreshold' => (string)($row['deleteThreshold'] ?? ''),
                // T4-81：输出级存储（memory/disk、mount、root）回填到向导。
                'storageMode' => strtolower(trim((string)($row['storage.mode'] ?? ''))),
                'storageMount' => (string)($row['storage.mount'] ?? ''),
                'storageRoot' => (string)($row['storage.root'] ?? ''),
                // T4-98：输出目录模式（follow=跟随服务访问缺省根 / custom=自定义目录）。
                'pathMode' => strtolower(trim((string)($row['pathMode'] ?? ''))),
            ];
        }
        if ($inList === []) {
            $inList[] = [
                'url' => '', 'proto' => 'auto', 'priority' => '10', 'kind' => 'url', 'loop' => 'false',
                'pattern' => 'smptebars', 'size' => '1280x720', 'rate' => '25', 'duration' => '',
                'audio' => 'sine', 'frequency' => '1000', 'timecode' => 'true', 'font' => '',
            ];
        }
        if ($outList === []) {
            $outList[] = ['name' => 'hls', 'type' => 'hls', 'profile' => '', 'target' => '', 'segment' => '10', 'list' => '6', 'deleteThreshold' => '', 'storageMode' => '', 'storageMount' => '', 'storageRoot' => '', 'pathMode' => ''];
        }

        $enabled = $map['enabled'] ?? 'false';
        $desc = trim((string)($map['description'] ?? $desc));
        return [
            'channel' => '',
            'type' => $map['type'] ?? 'transcode',
            'enabled' => in_array(strtolower($enabled), ['true', 'yes', 'on'], true) ? 'true' : 'false',
            'desc' => $desc,
            'publishPolicy' => strtolower(trim((string)($map['publish.policy'] ?? 'auto'))) === 'none' ? 'none' : 'auto',
            'inputs' => $inList,
            'outputs' => $outList,
            // W70/T4-46：存储类型/根目录/配额/保留期回填到向导。
            'storage' => [
                'type' => strtolower((string)($map['storage.type'] ?? 'disk')) === 'tmpfs' ? 'tmpfs' : 'disk',
                'root' => (string)($map['storage.root'] ?? ''),
                'maxBytes' => (string)($map['storage.maxBytes'] ?? ''),
                'maxAge' => (string)($map['storage.maxAge'] ?? '0'),
            ],
            // 2026-12-31（1.0.5）：预览图生成配置回填到向导。
            'preview' => [
                'enabled' => in_array(strtolower((string)($map['preview.enabled'] ?? 'false')), ['true', 'yes', 'on', '1'], true) ? 'true' : 'false',
                'interval' => (string)($map['preview.interval'] ?? '60s'),
                'size' => (string)($map['preview.size'] ?? '320x180'),
                'format' => in_array(strtolower((string)($map['preview.format'] ?? 'jpg')), ['jpg', 'png', 'webp'], true)
                    ? strtolower((string)($map['preview.format'] ?? 'jpg'))
                    : 'jpg',
                'retention' => (string)($map['preview.retention'] ?? '6h'),
                'path' => (string)($map['preview.path'] ?? ''),
            ],
        ];
    }

    /**
     * 新建/编辑共用的 4 步向导（多输入/多输出）。
     *
     * @param array<string,mixed> $v
     */
    private static function wizard(string $mode, array $v, string $raw, string $digest, array $ctx = []): string
    {
        $isEdit = $mode === 'edit';
        $title = $isEdit ? '编辑频道' : '新建频道';
        $publishPolicy = (string)($v['publishPolicy'] ?? 'auto') === 'none' ? 'none' : 'auto';
        $submitLabel = $isEdit ? '保存并校验' : '创建频道';
        $action = $isEdit ? 'config-save' : 'create-channel';
        $hidden = $isEdit
            ? '<input type="hidden" id="wiz-digest" value="' . self::e($digest) . '">'
            : '';
        $nameReadonly = $isEdit ? ' readonly' : '';
        $idReadonly = $isEdit ? ' readonly' : '';
        $profiles = [];
        foreach ((array)($ctx['profiles'] ?? []) as $profile) {
            if (is_array($profile) && (string)($profile['name'] ?? '') !== '') {
                $profiles[] = ['name' => (string)$profile['name'], 'latest' => (int)($profile['latest'] ?? 0)];
            }
        }
        $media = rtrim((string)($ctx['media'] ?? ''), '/\\');
        $storage = is_array($v['storage'] ?? null) ? $v['storage'] : ['type' => 'disk', 'root' => '', 'maxBytes' => '', 'maxAge' => '0'];
        // 2026-12-31（1.0.5）：预览图生成配置（默认关闭；不改已有频道默认）。
        $previewDefaults = ['enabled' => 'false', 'interval' => '60s', 'size' => '320x180', 'format' => 'jpg', 'retention' => '6h', 'path' => ''];
        $preview = array_merge($previewDefaults, is_array($v['preview'] ?? null) ? $v['preview'] : []);
        $previewEnabled = (string)$preview['enabled'] === 'true';
        $previewFormat = in_array(strtolower((string)$preview['format']), ['jpg', 'png', 'webp'], true)
            ? strtolower((string)$preview['format'])
            : 'jpg';
        $tmpfs = is_array($ctx['tmpfs'] ?? null) ? $ctx['tmpfs'] : ['mounts' => [], 'default' => null, 'serviceRoot' => '', 'hint' => '', 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1];
        $tmpfsInit = [
            'mounts' => array_values((array)($tmpfs['mounts'] ?? [])),
            'default' => $tmpfs['default'] ?? null,
            'serviceRoot' => (string)($tmpfs['serviceRoot'] ?? ''),
            'hint' => (string)($tmpfs['hint'] ?? ''),
            'memorySweepSeconds' => (int)($tmpfs['memorySweepSeconds'] ?? 15),
            'memoryHotInterval' => (int)($tmpfs['memoryHotInterval'] ?? 1),
        ];
        $useMemory = $isEdit ? false : ((string)($tmpfsInit['default'] ?? '') !== '');
        $defaultOutputStorage = [
            'mode' => $useMemory ? 'memory' : 'disk',
            'mount' => $useMemory ? (string)$tmpfsInit['default'] : '',
            'threshold' => $useMemory ? '1' : '3',
        ];
        // T4-98：向导向导脚本提供当前服务访问映射（缺省路径/根与跟随默认解析）。
        $pubInfo = is_array($ctx['publishSettings'] ?? null) ? $ctx['publishSettings'] : [];
        $pubSettingsInit = is_array($pubInfo['settings'] ?? null) ? $pubInfo['settings'] : ['defaultPath' => '/', 'root' => 'auto', 'aliases' => [], 'port' => 0];
        $followInit = \Streaming\Kernel\PublishSettings::followTarget(
            ['paths' => ['media' => $media], 'storage' => ['tmpfs' => ['serviceRoot' => (string)($tmpfsInit['serviceRoot'] ?? ''), 'preferMount' => ''], 'memorySweepSeconds' => 15, 'memoryHotInterval' => 1]],
            $pubSettingsInit,
            'new-channel'
        );
        if ((string)(\Streaming\Kernel\PublishSettings::resolve($pubSettingsInit)['root'] ?? 'auto') === 'auto'
            && (string)($tmpfsInit['default'] ?? '') === '') {
            $followInit = ['type' => 'disk', 'root' => $media !== '' ? $media . '/hls/new-channel' : '', 'mode' => 'disk', 'mount' => ''];
        }
        $init = json_encode(
            [
                'inputs' => $v['inputs'], 'outputs' => $v['outputs'], 'profiles' => $profiles, 'media' => $media,
                'storage' => $storage, 'preview' => $preview, 'tmpfs' => $tmpfsInit, 'defaultOutputStorage' => $defaultOutputStorage,
                'publish' => [
                    'settings' => $pubSettingsInit,
                    'defaultPath' => (string)($pubSettingsInit['defaultPath'] ?? '/'),
                    'followRootType' => (string)$followInit['type'],
                    'followRoot' => (string)$followInit['root'],
                ],
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        ) ?: '{"inputs":[],"outputs":[],"profiles":[],"media":"","storage":{"type":"disk","root":"","maxBytes":"","maxAge":"0"},"tmpfs":{"mounts":[],"default":null},"defaultOutputStorage":{"mode":"disk","mount":"","threshold":"3"}}';

        return '
<div class="page-head">
  <div><h1 class="page-title">' . $title . '</h1><div class="page-sub">分步填写，保存前可预览与校验</div></div>
  <div class="page-actions"><a class="btn" href="/channels">返回</a>'
  . ($isEdit ? '<a class="btn" href="/channels/' . rawurlencode((string)$v['channel']) . '">频道详情</a>' : '') . '</div>
</div>
<div class="inline-note">表单会自动生成配置内容；' . ($isEdit ? '保存前会检查配置是否已被他人修改，' : '') . '也可在最后一步直接编辑（高级模式）。</div>
<section class="card">
  <div class="card-hd"><div><h3 class="card-title">' . $title . '向导</h3><div class="card-sub">基本信息 → 输入 → 输出 → 预检保存</div></div>
    <span class="pill info">4 步</span></div>
  <div class="card-bd">
    <form id="new-channel-form" data-mode="' . $mode . '" data-digest="' . self::e($digest) . '">
      ' . $hidden . '
      <script type="application/json" id="wiz-init">' . $init . '</script>
      <div class="wizard-steps" id="wizard-steps">
        <button type="button" class="wizard-step active" data-step="0">1 基本信息</button>
        <button type="button" class="wizard-step" data-step="1">2 输入</button>
        <button type="button" class="wizard-step" data-step="2">3 输出</button>
        <button type="button" class="wizard-step" data-step="3">4 预检保存</button>
      </div>

      <div class="wizard-pane active" data-pane="0">
        <div class="form-grid">
          <div class="field"><label for="new-channel-name">频道名</label>
            <input id="new-channel-name" name="channel" type="text" value="' . self::e((string)$v['channel']) . '"' . $nameReadonly . ' placeholder="例如 cctv1" pattern="[A-Za-z0-9][A-Za-z0-9._-]{0,127}" required>
            <div class="hint">仅字母、数字、点、下划线、短横线，且以字母或数字开头；不支持中文和空格；最长 128 字符</div></div>
          <div class="field full"><label for="wiz-desc">描述（可选，最多 200 字，仅展示）</label>
            <input id="wiz-desc" type="text" value="' . self::e((string)$v['desc']) . '" maxlength="200" placeholder="可选">
            <div class="hint">位于频道名下方；仅备注与展示，不影响运行</div></div>
          <div class="field"><label for="new-channel-id">频道 ID</label>
            <div class="config-actions">
              <input id="new-channel-id" type="text" value="' . self::e((string)($v['channel_id'] ?? '')) . '"' . $idReadonly . ' placeholder="4–12 位小写字母或数字" pattern="[a-z0-9]{4,12}">
              ' . ($isEdit ? '' : '<button class="btn" type="button" data-action="suggest-channel-id">重新生成</button>') . '
            </div>
            <div class="hint">' . ($isEdit
                ? '创建后不可修改；发布地址按服务访问缺省路径 + 频道 ID 生成'
                : '默认按频道名派生，可修改；创建后不可变') . '</div></div>
          <div class="field"><label for="wiz-type">插件类型</label>
            <select id="wiz-type"><option value="transcode"' . ($v['type'] === 'transcode' ? ' selected' : '') . '>transcode</option><option value="hls"' . ($v['type'] === 'hls' ? ' selected' : '') . '>hls（legacy）</option></select></div>
          <div class="field"><label for="wiz-enabled">启用状态</label>
            <select id="wiz-enabled"><option value="true"' . ($v['enabled'] === 'true' ? ' selected' : '') . '>启用（默认，创建后自动启动）</option><option value="false"' . ($v['enabled'] !== 'true' ? ' selected' : '') . '>停用（创建后不自动启动）</option></select></div>
          <div class="field"><label for="wiz-publish-policy">发布策略</label>
            <select id="wiz-publish-policy" data-original="' . self::e($publishPolicy) . '">
              <option value="auto"' . ($publishPolicy === 'auto' ? ' selected' : '') . '>自动发布（默认，保存后创建发布入口并应用映射）</option>
              <option value="none"' . ($publishPolicy === 'none' ? ' selected' : '') . '>只处理，不发布</option>
            </select>
            <div class="hint">选择“仅处理，不发布”（只处理，不发布）时不创建/不应用发布映射；之后可在此改为自动发布并保存。</div></div>
        </div>
      </div>

      <div class="wizard-pane" data-pane="1">
        <div id="wiz-inputs"></div>
        <button type="button" class="btn btn-sm" data-wiz-add="input" style="margin-top:8px">+ 添加输入</button>
        <div class="inline-note" style="margin-top:12px">支持多个输入（例如独立音频源）。</div>
      </div>

      <div class="wizard-pane" data-pane="2">
        <div id="wiz-outputs"></div>
        <button type="button" class="btn btn-sm" data-wiz-add="output" style="margin-top:8px">+ 添加输出</button>
        <div id="wiz-merge-preview" class="inline-note" style="margin-top:12px"></div>
        <div class="card" style="margin-top:14px">
          <div class="card-hd"><div><h3 class="card-title">存储保护</h3><div class="card-sub">磁盘或内存盘（tmpfs）</div></div></div>
          <div class="card-bd">
            <div class="form-grid">
              <div class="field"><label for="wiz-storage-type">存储位置</label>
                <select id="wiz-storage-type">
                  <option value="disk">磁盘</option>
                  <option value="tmpfs">内存盘（tmpfs，如 /dev/shm/live）</option>
                </select>
                <div class="hint">内存盘断电或重启后数据不保留；必须设置容量上限。使用率 80% 预警、90% 自动清理、95% 暂停低优先级频道。</div></div>
              <div class="field"><label for="wiz-storage-root">存储根目录（可选）</label>
                <input id="wiz-storage-root" type="text" placeholder="/dev/shm/live">
                <div class="hint">对应 #storage.root；输出未填目标时默认落到这里（允许符号链接到内存盘）</div></div>
              <div class="field"><label for="wiz-storage-max-bytes">容量上限（字节）</label>
                <input id="wiz-storage-max-bytes" type="number" min="0" placeholder="内存盘必填，例如 4294967296">
                <div class="hint">跟随服务访问的内存输出留空时自动派生默认配额（min(1GiB, 挂载可用×50%)），可显式覆盖</div>
                <div class="hint">单频道配额；内存盘必须大于 0。可容纳频道数 = 挂载总量 × 90% ÷ 本值</div></div>
              <div class="field"><label for="wiz-storage-max-age">保留期</label>
                <input id="wiz-storage-max-age" type="text" placeholder="0 或 off 不限；如 30s / 10m / 1h / 1d">
                <div class="hint">超过保留期的旧文件在清理时优先删除</div></div>
            </div>
          </div>
        </div>
        <div class="card" style="margin-top:14px" id="wiz-preview-card">
          <div class="card-hd"><div><h3 class="card-title">预览图</h3><div class="card-sub">从 HLS 输出按间隔抽帧；保留期到期自动清理（与 HLS 共用清理周期）</div></div></div>
          <div class="card-bd">
            <div class="form-grid">
              <div class="field"><label for="wiz-preview-enabled">启用预览图</label>
                <select id="wiz-preview-enabled">
                  <option value="false"' . ($previewEnabled ? '' : ' selected') . '>关闭（默认）</option>
                  <option value="true"' . ($previewEnabled ? ' selected' : '') . '>启用</option>
                </select>
                <div class="hint">默认关闭；启用后从 HLS 输出抽帧生成预览图，需要至少一个 HLS 输出</div></div>
              <div class="field"><label for="wiz-preview-interval">生成间隔</label>
                <input id="wiz-preview-interval" type="text" value="' . self::e((string)$preview['interval']) . '" placeholder="60s">
                <div class="hint">如 30s / 1m / 5m / 1h；默认 60s</div></div>
              <div class="field"><label for="wiz-preview-size">尺寸</label>
                <input id="wiz-preview-size" type="text" value="' . self::e((string)$preview['size']) . '" placeholder="320x180">
                <div class="hint">宽x高，如 320x180</div></div>
              <div class="field"><label for="wiz-preview-format">格式</label>
                <select id="wiz-preview-format">
                  <option value="jpg"' . ($previewFormat === 'jpg' ? ' selected' : '') . '>jpg</option>
                  <option value="png"' . ($previewFormat === 'png' ? ' selected' : '') . '>png</option>
                  <option value="webp"' . ($previewFormat === 'webp' ? ' selected' : '') . '>webp</option>
                </select></div>
              <div class="field"><label for="wiz-preview-retention">保留期</label>
                <input id="wiz-preview-retention" type="text" value="' . self::e((string)$preview['retention']) . '" placeholder="6h">
                <div class="hint">默认 6h；off 或 0 表示不自动清理；显式预览目录位于内存盘时需 ≤30m 或 off（否则保存返回 422）</div></div>
              <div class="field full"><label for="wiz-preview-path">预览目录（可选）</label>
                <input id="wiz-preview-path" type="text" value="' . self::e((string)$preview['path']) . '" placeholder="留空自动：内存盘输出 &lt;media&gt;/preview/&lt;频道ID&gt;，磁盘输出 &lt;HLS 输出目录&gt;/preview">
                <div class="hint">绝对路径且不含 ..；留空按输出类型自动落到内存盘/磁盘默认目录；预览图按保留期清理，停止/删除频道会清理该频道预览图片</div></div>
            </div>
          </div>
        </div>
      </div>

      <div class="wizard-pane" data-pane="3">
        <div class="field" style="margin-bottom:12px"><label for="config-raw">配置内容（可直接编辑）</label>
          <textarea id="config-raw" name="raw" spellcheck="false" rows="16">' . self::e($raw) . '</textarea></div>
        <div class="config-actions">
          <button class="btn" type="button" data-action="validate-config">预检</button>
          <button class="btn btn-primary" type="button" data-action="' . $action . '">' . $submitLabel . '</button>
          <span class="hint">' . ($isEdit ? '若配置已被他人修改，保存时会提示冲突' : '预检不会保存；保存前会自动再校验一次') . '</span>
        </div>
        <div data-feedback></div>
      </div>

      <div class="config-actions" id="wizard-nav">
        <button class="btn" type="button" data-wizard="prev" disabled>上一步</button>
        <button class="btn btn-primary" type="button" data-wizard="next">下一步</button>
        <span class="hint">切换步骤时会按当前填写内容重新生成配置</span>
      </div>
    </form>
  </div>
</section>
<section class="card" id="tools-card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">从流生成草稿</h3><div class="card-sub">解析节目/流/PID 或抓取网卡 UDP 会话；由服务端执行，结果不自动保存</div></div></div>
  <div class="card-bd">
    <div class="form-grid">
      <div class="field"><label for="tool-probe-target">解析地址</label><input id="tool-probe-target" type="text" placeholder="udp://@239.1.1.1:5000 或本地 .ts 文件"></div>
      <div class="field"><label for="tool-capture-iface">网卡</label><input id="tool-capture-iface" type="text" placeholder="eth0"></div>
      <div class="field"><label for="tool-capture-seconds">抓包秒数</label><input id="tool-capture-seconds" type="number" min="5" max="300" value="30"></div>
    </div>
    <div class="config-actions">
      <button class="btn" type="button" data-action="tool-probe">解析流</button>
      <button class="btn" type="button" data-action="tool-capture">开始抓包</button>
      <span class="hint" id="tool-hint">需要抓包工具权限；缺少解析工具时会明确提示</span>
    </div>
    <div id="tool-result"></div>
  </div>
</section>';
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */
    public static function channelDetail(array $data, array $ctx): string
    {
        $name = (string)$data['name'];
        $channel = $data['channel'] ?? [];
        $tab = (string)($data['tab'] ?? 'overview');
        $observed = (string)($channel['observed_state'] ?? 'STOPPED');
        $desired = (string)($channel['desired_state'] ?? 'off');
        $type = (string)($channel['type'] ?? '');
        $attempts = 0;
        foreach (($data['tasks'] ?? []) as $task) {
            $attempts += (int)($task['attempts'] ?? 0);
        }
        $combo = self::comboInfo($desired, $observed, $attempts);
        $channelId = (string)($channel['channel_id'] ?? '');
        $publishState = is_array($data['publish_state'] ?? null) ? $data['publish_state'] : null;
        $idMeta = $channelId === '' ? '' :
            '<span>频道 ID <b class="mono">#' . self::e($channelId) . '</b>'
            . '<button class="btn btn-sm" type="button" data-action="copy-text" data-copy="' . self::e($channelId) . '">复制</button></span>';
        $publishMeta = '';
        $publishAction = '';
        if ($publishState !== null) {
            $publishUrl = (string)($publishState['url'] ?? '');
            $publishHint = (string)($publishState['hint'] ?? '');
            $publishMeta = '<span>发布 ' . self::publishPill($publishState)
                . ($publishUrl !== '' ? ' <b class="mono">' . self::e(self::maskSource($publishUrl)) . '</b>' : '')
                . ($publishHint !== '' ? ' <span class="sub">' . self::e($publishHint) . '</span>' : '') . '</span>';
            if (($publishState['policy'] ?? 'auto') === 'auto' && empty($publishState['published']) && !empty($publishState['retryable'])) {
                $publishAction = '<button class="btn btn-sm btn-primary" data-action="publish-channel" data-channel="' . self::e($name) . '">'
                    . (($publishState['state'] ?? '') === 'failed' ? '重试发布' : '发布') . '</button>';
            }
        }

        // 原型 10 tab；quality 为现状附加 tab（原型健康页含质量检查），保留以免丢失既有能力。
        // T4-78：新增「运行输出」常用入口（高级模式 tab；简单模式经「高级信息」进入）。
        $tabs = [
            'overview' => '概览',
            'health' => '健康',
            'quality' => '质量',
            'config' => '配置',
            'sources' => '输入源',
            'transcode' => '转码',
            'outputs' => '输出',
            'outputruns' => '运行输出',
            'runs' => '运行实例',
            'logs' => '日志',
            'preview' => '预览',
            'events' => '事件',
        ];
        $tabHtml = '';
        foreach ($tabs as $key => $label) {
            $tabHtml .= '<a class="tab' . ($tab === $key ? ' active' : '') . '" href="/channels/' . rawurlencode($name) . '?tab=' . $key . '">' . $label . '</a>';
        }
        $advLinks = '<a class="btn btn-sm' . ($tab === 'overview' ? ' active' : '') . '" href="/channels/' . rawurlencode($name) . '">基本视图</a>';
        foreach ($tabs as $key => $label) {
            if ($key === 'overview') {
                continue;
            }
            $advLinks .= '<a class="btn btn-sm' . ($tab === $key ? ' active' : '') . '" href="/channels/' . rawurlencode($name) . '?tab=' . $key . '">' . $label . '</a>';
        }
        $advInfo = '<details class="card adv-info simple-only" id="adv-info" style="margin-top:16px"><summary class="card-hd"><div><h3 class="card-title">高级信息</h3>'
            . '<div class="card-sub">输入源 / 转码 / 输出 / 运行输出 / 运行实例 / 日志 / 预览 / 事件 / 健康 / 质量 / 配置 — 点击展开</div></div></summary>'
            . '<div class="card-bd"><div class="config-actions">' . $advLinks . '</div></div></details>';

        // T4-89/T4-90：简单模式默认显示「服务基本视图」；高级模式标签页保留，概览 = 基本视图 + 原概览内容。
        $overviewContent = self::serviceBasicView($data) . '<div class="adv-only">' . self::detailOverview($data) . '</div>';
        $content = match ($tab) {
            'health' => self::detailHealth($data),
            'quality' => self::detailQuality($data),
            'config' => self::detailConfig($data, $ctx),
            'sources' => self::detailSources($data),
            'transcode' => self::detailTranscode($data),
            'outputs' => self::detailOutputs($data),
            'outputruns' => self::detailOutputRuns($data),
            'runs' => self::detailRuns($data),
            'logs' => self::detailLogs($data),
            'preview' => self::detailPreview($data),
            'events' => self::detailEvents($data),
            default => $overviewContent,
        };
        $backNote = $tab === 'overview' ? '' : '<div class="inline-note" style="margin-bottom:12px">高级信息 · '
            . self::e((string)($tabs[$tab] ?? $tab)) . ' <a href="/channels/' . rawurlencode($name) . '">返回基本视图</a></div>';

        // 头部基础信息：输入地址摘要、编码配置、描述（T4-89/T4-90）。
        $sourceSummary = '';
        foreach ((array)($data['config']['inputs'] ?? []) as $cfgInput) {
            if (is_array($cfgInput) && (string)($cfgInput['url'] ?? '') !== '') {
                $sourceSummary = self::maskSource((string)$cfgInput['url']);
                break;
            }
        }
        $profileSummary = '';
        foreach ((array)($data['config']['outputs'] ?? []) as $cfgOutput) {
            if (is_array($cfgOutput) && (string)($cfgOutput['profile'] ?? '') !== '') {
                $profileSummary = (string)$cfgOutput['profile'];
                break;
            }
        }
        $description = (string)($data['description'] ?? ($data['config']['description'] ?? ''));

        $body = '
<div class="detail-head">
  <div>
    <div class="detail-title">
      <a class="btn btn-sm" href="/channels">返回</a>
      <h1>' . self::e($name) . '</h1>
      ' . self::statePill($observed)
            . (in_array(strtoupper($observed), ['FAILED', 'BACKOFF', 'QUARANTINED', 'ORPHANED'], true)
                ? '<a class="btn btn-sm" href="/channels/' . rawurlencode($name) . '?tab=outputruns&reason=1#exit-summary">查看退出原因</a>'
                : '')
            . '
      <span class="pill ' . $combo['cls'] . '">目标 ' . self::e(self::desiredLabel($desired)) . '</span>
      <span class="pill info">' . self::e(self::typeLabel($type)) . '</span>
    </div>
    ' . ($description !== '' ? '<div class="detail-desc">' . self::e($description) . '</div>' : '') . '
    <div class="detail-meta">
      <span>状态 <b>' . self::e($combo['text']) . '</b></span>
      <span>目标 <b>' . self::e(self::desiredLabel($desired)) . '</b></span>
      <span>实际 <b>' . self::e(self::stateLabel($observed)) . '</b></span>
      ' . $idMeta . '
      ' . $publishMeta . '
      ' . ($sourceSummary !== '' ? '<span>输入 <b class="mono">' . self::e($sourceSummary) . '</b></span>' : '') . '
      ' . ($profileSummary !== '' ? '<span>编码配置 <b>' . self::e($profileSummary) . '</b></span>' : '') . '
      ' . (!empty($data['publishExposure']['custom']) ? '<span>自定义输出目录，未通过服务访问提供</span>' : '') . '
    </div>
  </div>
  <div class="page-actions">
    ' . self::actionButtons($name, $observed, $desired)
    . $publishAction
    . '<a class="btn simple-only" href="/channels/' . rawurlencode($name) . '?tab=config">编辑</a>'
    . '<a class="btn adv-only" href="/channels/' . rawurlencode($name) . '/edit">编辑</a>'
    . '<a class="btn" href="/services">服务访问</a>'
    . '<button class="btn adv-only" data-action="quality-check" data-channel="' . self::e($name) . '">质量检查</button>'
    . '<button class="btn btn-danger" data-action="config-delete" data-channel="' . self::e($name) . '">删除频道</button>'
    . '</div>
</div>
<div class="tabs adv-only">' . $tabHtml . '</div>
<div id="tab-content">' . $backNote . $content . '</div>
' . ($tab === 'overview' ? $advInfo : '');
        if ($tab !== 'overview') {
            $body .= $advInfo;
        }

        return self::layout($name, 'channels', $body, $ctx + ['crumb' => '频道 / ' . $name, 'sub' => $type]);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */
    public static function monitor(array $data, array $ctx): string
    {
        $metrics = $data['metrics'] ?? [];
        $alerts = $data['alerts'] ?? [];
        $events = $data['events'] ?? [];
        $channels = $metrics['channels'] ?? [];
        $tasks = $metrics['tasks'] ?? [];
        $disk = $metrics['disk'] ?? [];
        $details = $metrics['details'] ?? [];
        $daemon = (bool)($metrics['daemon'] ?? false);

        $counts = ['critical' => 0, 'warning' => 0, 'total' => count($alerts)];
        foreach ($alerts as $alert) {
            $level = (string)($alert['level'] ?? 'warning');
            $counts[$level] = ($counts[$level] ?? 0) + 1;
        }

        $alertRows = '';
        foreach ($alerts as $alert) {
            $level = (string)($alert['level'] ?? 'warning');
            $since = (int)($alert['since'] ?? 0);
            $alertRows .= '<tr>'
                . '<td><span class="pill ' . ($level === 'critical' ? 'bad' : 'warn') . '"><span class="dot"></span>' . ($level === 'critical' ? '严重' : '警告') . '</span></td>'
                . '<td class="mono">' . self::e((string)($alert['rule'] ?? '')) . '</td>'
                . '<td>' . self::e((string)($alert['target'] ?? '')) . '</td>'
                . '<td>' . self::e(self::maskSource((string)($alert['message'] ?? ''))) . '</td>'
                . '<td class="num">' . self::e($since > 0 ? date('m-d H:i:s', $since) : '—') . '</td>'
                . '</tr>';
        }
        if ($alertRows === '') {
            $alertRows = '<tr><td colspan="5"><div class="empty">当前无告警，系统运行正常</div></td></tr>';
        }

        $channelRows = '';
        foreach ($details as $detail) {
            $health = is_array($detail['health'] ?? null) ? $detail['health'] : null;
            $quality = is_array($detail['quality'] ?? null) ? $detail['quality'] : null;
            $name = (string)($detail['name'] ?? '');
            $channelRows .= '<tr>'
                . '<td><a class="name" href="/channels/' . rawurlencode($name) . '">' . self::e($name) . '</a></td>'
                . '<td>' . self::statePill((string)($detail['observed'] ?? 'STOPPED')) . '</td>'
                . '<td class="num">' . self::e($health === null ? '—' : round(((int)($health['stall_ms'] ?? 0)) / 1000, 1) . 's') . '</td>'
                . '<td class="num">' . self::e($health === null || $health['bitrate_kbps'] === null ? '—' : (int)$health['bitrate_kbps'] . ' kbps') . '</td>'
                . '<td>' . ($quality === null
                    ? '<span class="pill idle">未检查</span>'
                    : self::qualityCell([
                        'state' => (string)($quality['state'] ?? (($quality['ok'] ?? false) ? 'ok' : 'bad')),
                        'metric' => (string)($quality['metric'] ?? ''),
                        'value' => $quality['value'] ?? null,
                        'threshold' => $quality['threshold'] ?? null,
                        'factor' => $quality['factor'] ?? null,
                    ])) . '</td>'
                . '<td class="num">' . self::e($health === null ? '—' : date('m-d H:i:s', (int)($health['at'] ?? 0))) . '</td>'
                . '</tr>';
        }
        if ($channelRows === '') {
            $channelRows = '<tr><td colspan="6"><div class="empty">暂无频道</div></td></tr>';
        }

        $diskValue = !empty($disk['available'])
            ? number_format((int)$disk['free_bytes'] / 1073741824, 1) . ' GB'
            : '不可用';
        $diskFoot = !empty($disk['available'])
            ? '总 ' . number_format((int)$disk['total_bytes'] / 1073741824, 0) . ' GB · 已用 ' . self::e((string)($disk['used_percent'] ?? '')) . '%'
            : '无法读取磁盘容量';

        $alertKpi = $counts['critical'] > 0 ? 'kpi red' : ($counts['warning'] > 0 ? 'kpi amber' : 'kpi green');

        $host = is_array($metrics['host'] ?? null) ? $metrics['host'] : [];
        $cpu = is_array($host['cpu'] ?? null) ? $host['cpu'] : [];
        $mem = is_array($host['memory'] ?? null) ? $host['memory'] : [];
        $net = is_array($host['network'] ?? null) ? $host['network'] : [];
        $gpu = is_array($host['gpu'] ?? null) ? $host['gpu'] : [];
        $fmtBytes = static fn (?int $bytes): string => $bytes === null
            ? '—'
            : number_format($bytes / 1073741824, 1) . ' GB';
        $fmtRate = static fn (?float $rate): string => $rate === null
            ? '—'
            : number_format($rate / 1048576, 2) . ' MB/s';
        $hostCard = static function (string $label, string $value, string $foot, bool $available): string {
            return '<div class="metric-card"><div class="metric-top"><span>' . self::e($label) . '</span><span>'
                . ($available ? '实时' : '不可用') . '</span></div>'
                . '<div class="metric-val" style="font-size:19px">' . self::e($value) . '</div>'
                . '<div class="res-meta">' . self::e($foot) . '</div></div>';
        };
        $hostCards = '<section class="card" style="margin-top:16px"><div class="card-hd"><div><h3 class="card-title">主机资源</h3>'
            . '<div class="card-sub">CPU / 内存 / 网络 / GPU · 实时采样</div></div></div><div class="card-bd"><div class="monitor-grid">'
            . $hostCard('CPU', !empty($cpu['available']) ? (string)($cpu['percent'] ?? '—') . '%' : '—',
                !empty($cpu['available']) ? '逻辑核 ' . (int)($cpu['cores'] ?? 0) : (string)($cpu['reason'] ?? ''), !empty($cpu['available']))
            . $hostCard('内存', !empty($mem['available']) ? (string)($mem['used_percent'] ?? '—') . '%' : '—',
                !empty($mem['available']) ? $fmtBytes($mem['available_bytes'] ?? null) . ' 可用 / ' . $fmtBytes($mem['total_bytes'] ?? null) : (string)($mem['reason'] ?? ''), !empty($mem['available']))
            . $hostCard('网络', !empty($net['available']) ? $fmtRate($net['rx_bytes_per_sec'] ?? null) : '—',
                !empty($net['available']) ? 'tx ' . $fmtRate($net['tx_bytes_per_sec'] ?? null) : (string)($net['reason'] ?? ''), !empty($net['available']))
            . $hostCard('GPU', !empty($gpu['available']) ? (string)($gpu['util_percent'] ?? '—') . '%' : '—',
                !empty($gpu['available']) ? '显存 ' . number_format((float)($gpu['memory_used_mb'] ?? 0)) . ' / ' . number_format((float)($gpu['memory_total_mb'] ?? 0)) . ' MB' : (string)($gpu['reason'] ?? ''), !empty($gpu['available']))
            . '</div></div></section>';

        // 历史曲线：stall / 码率来自真实健康采样。
        $series = is_array($data['series'] ?? null) ? $data['series'] : [];
        $stallSeries = is_array($series['stall'] ?? null) ? $series['stall'] : [];
        $bitrateSeries = is_array($series['bitrate'] ?? null) ? $series['bitrate'] : [];
        $chartCards = '<section class="card" style="margin-top:16px"><div class="card-hd"><div><h3 class="card-title">历史曲线</h3>'
            . '<div class="card-sub">24h 健康采样 · 采样间隔 ' . (int)($data['sample_interval'] ?? 10) . 's · 保留 ' . (int)($data['retention_hours'] ?? 72) . 'h</div></div>'
            . '<span class="pill info">自动刷新 10s</span></div><div class="card-bd"><div class="grid-2 equal">'
            . '<div><div class="metric-top"><span>输出停滞（秒）</span><span>全部频道聚合</span></div>'
            . self::sparkline($stallSeries, '#dc2626') . '</div>'
            . '<div><div class="metric-top"><span>输出码率（kbps）</span><span>全部频道聚合</span></div>'
            . self::sparkline($bitrateSeries, '#2563eb') . '</div>'
            . '</div><div class="inline-note" style="margin-top:12px">主机资源与 GPU 状态按实际采样显示，暂不可用的指标会明确标注。</div></div></section>';

        $body = '
<div class="page-head">
  <div><h1 class="page-title">监控与告警</h1><div class="page-sub">告警与运行指标 · 10 秒自动刷新</div></div>
  <div class="page-actions"><button class="btn btn-primary" data-action="refresh">刷新</button></div>
</div>
<div class="kpi-grid">
  <div class="' . $alertKpi . '"><div class="kpi-label">告警</div><div class="kpi-value">' . (int)$counts['total'] . '</div><div class="kpi-foot">严重 ' . (int)$counts['critical'] . ' · 警告 ' . (int)$counts['warning'] . '</div></div>
  <div class="kpi ' . ($daemon ? 'green' : 'red') . '"><div class="kpi-label">服务状态</div><div class="kpi-value" style="font-size:18px">' . ($daemon ? '正常' : '异常') . '</div><div class="kpi-foot">' . ($daemon ? '运行中' : '未响应') . '</div></div>
  <div class="kpi"><div class="kpi-label">运行频道</div><div class="kpi-value">' . (int)($channels['running'] ?? 0) . ' / ' . (int)($channels['total'] ?? 0) . '</div><div class="kpi-foot">降级 ' . (int)($channels['degraded'] ?? 0) . ' · 失败 ' . (int)($channels['failed'] ?? 0) . '</div></div>
  <div class="kpi"><div class="kpi-label">任务运行</div><div class="kpi-value">' . (int)($tasks['running'] ?? 0) . ' / ' . (int)($tasks['total'] ?? 0) . '</div><div class="kpi-foot">失败 ' . (int)($tasks['failed'] ?? 0) . '</div></div>
  <div class="kpi ' . (!empty($disk['available']) ? '' : 'amber') . '"><div class="kpi-label">磁盘可用</div><div class="kpi-value" style="font-size:20px">' . self::e($diskValue) . '</div><div class="kpi-foot">' . $diskFoot . '</div></div>
  <div class="kpi ' . (($metrics['integrity'] ?? '') === 'ok' ? 'green' : 'red') . '"><div class="kpi-label">数据存储</div><div class="kpi-value" style="font-size:18px">' . (($metrics['integrity'] ?? '') === 'ok' ? '正常' : '异常') . '</div><div class="kpi-foot">自动校验</div></div>
</div>
' . $hostCards . '
' . $chartCards . '
<section class="card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">告警</h3><div class="card-sub">按规则实时评估</div></div><span class="pill ' . ($counts['total'] > 0 ? ($counts['critical'] > 0 ? 'bad' : 'warn') : 'ok') . '">' . (int)$counts['total'] . ' 条</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>级别</th><th>规则</th><th>目标</th><th>说明</th><th class="right">起始</th></tr></thead>
    <tbody>' . $alertRows . '</tbody>
  </table></div>
</section>
<div class="grid-2" style="margin-top:16px">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">频道指标</h3><div class="card-sub">最新健康与质量采样</div></div></div>
    <div class="table-wrap"><table>
      <thead><tr><th>频道</th><th>状态</th><th class="right">停滞</th><th class="right">码率</th><th>质量</th><th class="right">采样时间</th></tr></thead>
      <tbody>' . $channelRows . '</tbody>
    </table></div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">最近事件</h3><div class="card-sub">最近 12 条</div></div></div>
    <div class="card-bd" style="padding-top:4px">' . self::eventList($events, 12) . '</div>
  </section>
</div>
' . self::qualityHistoryCard(is_array($data['quality'] ?? null) ? $data['quality'] : []);

        return self::layout('监控', 'monitor', $body, $ctx + ['crumb' => '监控', 'sub' => '告警与运行指标']);
    }

    /**
     * 长期质量历史（T4-28）：24h/7d/30d/90d 窗口，断档显示为断点。
     *
     * @param array<string,mixed> $quality
     */
    private static function qualityHistoryCard(array $quality): string
    {
        $window = (string)($quality['window'] ?? '24h');
        $bucket = (int)($quality['bucket'] ?? 60);
        $overall = is_array($quality['overall'] ?? null) ? $quality['overall'] : [];
        $channels = is_array($quality['channels'] ?? null) ? $quality['channels'] : [];
        $windows = ['24h' => '24 小时', '7d' => '7 天', '30d' => '30 天', '90d' => '90 天'];
        $links = '';
        foreach ($windows as $key => $label) {
            $links .= '<a class="btn btn-sm' . ($key === $window ? ' btn-primary' : '') . '" href="?window=' . $key . '">' . $label . '</a>';
        }
        $max = $overall === [] ? null : max($overall);
        $critical = 0;
        $bucketCount = 0;
        foreach ($channels as $points) {
            foreach ($points as $point) {
                if (!empty($point['gap'])) {
                    continue;
                }
                $bucketCount++;
                if (($point['max'] ?? 0) >= 3.0) {
                    $critical++;
                }
            }
        }
        $chart = $overall === [] ? '<div class="empty">暂无质量数据</div>' : self::sparkline($overall, '#0ea5e9');
        $detail = $overall === []
            ? '<div class="res-meta">还没有聚合样本，运行频道后按 ' . ($bucket === 60 ? '1 分钟' : '1 小时') . '桶记录</div>'
            : '<div class="res-meta">桶 ' . ($bucket === 60 ? '1 分钟' : '1 小时') . ' · ' . $bucketCount . ' 个桶 · 最高 ' . number_format((float)$max, 2) . '× · 严重桶 ' . $critical . ' 个 · 断档以断点表示</div>';
        return '<section class="card" style="margin-top:16px"><div class="card-hd">'
            . '<div><h3 class="card-title">输出质量历史</h3><div class="card-sub">最高倍数（max factor）</div></div>'
            . '<div class="page-actions">' . $links . '</div></div>'
            . '<div class="card-bd">' . $chart . $detail . '</div></section>';
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */
    public static function system(array $data, array $ctx): string
    {
        $state = $data['state'] ?? [];
        $capabilities = $data['capabilities'] ?? [];
        $lease = $state['lease'] ?? null;
        $leaseText = is_array($lease)
            ? ((int)($lease['expires_at'] ?? 0) > time() ? '运行中' : '已停止')
            : '未运行';
        $available = (bool)($capabilities['available'] ?? false);
        $paths = $data['paths'] ?? [];
        $tokenSourceKey = (string)($data['api_token']['source'] ?? 'missing');
        $tokenSourceMap = [
            'env' => '环境变量（后台不可轮换）',
            'file' => '配置文件（后台可轮换）',
            'dev' => '开发模式',
            'missing' => '未配置（API 不可用）',
            'invalid' => '无效（请轮换）',
        ];
        $tokenSource = $tokenSourceMap[$tokenSourceKey] ?? '未配置';

        $pathLabels = [
            'root' => '程序目录',
            'config' => '配置目录',
            'tvlist' => '频道配置目录',
            'encoding_params' => '编码参数目录',
            'state' => '数据文件',
            'logs' => '日志目录',
            'media' => '媒体目录',
            'socket' => '通信文件',
        ];
        $pathRows = '';
        foreach ($paths as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $label = (string)($pathLabels[(string)$key] ?? (string)$key);
            $pathRows .= '<div class="k">' . self::e($label) . '</div><div class="v mono">' . self::e($value) . '</div>';
        }
        $diagBlock = '<details class="diag"><summary>诊断信息</summary><div class="diag-body"><div class="kv">'
            . '<div class="k">服务监听地址</div><div class="v mono">' . self::e((string)($data['listen'] ?? '')) . '</div>'
            . '<div class="k">数据文件</div><div class="v mono">' . self::e((string)($state['path'] ?? '')) . '</div>'
            . $pathRows
            . '</div></div></details>';

        $doctorLines = isset($data['doctor']) && is_array($data['doctor'])
            ? \Streaming\Kernel\DoctorReport::lines($data['doctor'])
            : [];
        $doctorBlock = $doctorLines === [] ? ''
            : '<details class="diag"><summary>doctor 结果</summary><div class="diag-body">'
                . '<pre class="mono" style="white-space:pre-wrap;margin:0">' . self::e(implode("\n", $doctorLines)) . '</pre>'
                . '</div></details>';

        $orphans = is_array($data['orphans'] ?? null) ? $data['orphans'] : [];
        if ($orphans === []) {
            $orphanBlock = '<details class="diag"><summary>孤儿进程</summary><div class="diag-body">'
                . '<div class="empty">未发现孤儿进程</div></div></details>';
        } else {
            $orphanRows = '';
            foreach ($orphans as $orphan) {
                if (!is_array($orphan)) {
                    continue;
                }
                $orphanRows .= '<tr><td>' . (int)($orphan['pid'] ?? 0) . '</td>'
                    . '<td class="mono">' . self::e((string)($orphan['cmd'] ?? '')) . '</td></tr>';
            }
            $orphanBlock = '<details class="diag"><summary>孤儿进程（' . count($orphans) . '）</summary><div class="diag-body">'
                . '<div class="table-wrap"><table><thead><tr><th>PID</th><th>命令</th></tr></thead><tbody>'
                . $orphanRows . '</tbody></table></div></div></details>';
        }

        $runtime = is_array($data['runtime'] ?? null) ? $data['runtime'] : [];
        $runtimeField = static function (string $key, string $label, string $hint) use ($runtime): string {
            return '<div class="field"><label for="rt-' . self::e($key) . '">' . self::e($label) . '</label>'
                . '<input id="rt-' . self::e($key) . '" data-runtime="' . self::e($key) . '" type="number" value="' . self::e((string)($runtime[$key] ?? '')) . '">'
                . '<div class="hint">' . self::e($hint) . '</div></div>';
        };
        $levelLabels = [
            'error' => '错误（error，仅错误）',
            'warning' => '警告（warning）',
            'info' => '信息（info，默认；含输入流分析与每秒统计）',
            'verbose' => '详细（verbose）',
            'debug' => '调试（debug）',
            'trace' => '跟踪（trace，最高程度）',
        ];
        $currentLevel = (string)($runtime['log_ffmpeg_level'] ?? \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL);
        if (!in_array($currentLevel, \Streaming\Contract\RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $currentLevel = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        $levelOptions = '';
        foreach ($levelLabels as $value => $text) {
            $levelOptions .= '<option value="' . self::e($value) . '"' . ($currentLevel === $value ? ' selected' : '') . '>' . self::e($text) . '</option>';
        }
        // 页面文案与 DOM 标识用中性词（T4-50：不出现技术栈字样）；配置键仍是 log_ffmpeg_level。
        $levelField = '<div class="field"><label for="rt-log_level">转码日志级别</label>'
            . '<select id="rt-log_level" data-runtime="log_level" data-runtime-type="string">' . $levelOptions . '</select>'
            . '<div class="hint">默认“信息”：记录输入流分析、每秒编码统计与丢包/同步告警，便于判断节目源状态；'
            . '详细/调试/跟踪更细但日志增长更快，跟踪级别输出量最大，请留意每频道日志上限与保留天数。'
            . '「保存完整输出」为开时，错误/警告会自动提升为信息，保证完整输出含标准转码日志；关闭完整输出才允许只记错误/警告。'
            . '保存后下一次运行生效，无需重启服务。</div></div>';
        // T4-77/T4-78：全局「保存完整输出」开关（默认开）；保存为 JSON 布尔。
        $currentFull = $runtime['log_ffmpeg_full'] ?? \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        if (!is_bool($currentFull)) {
            $currentFull = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        }
        $fullField = '<div class="field"><label for="rt-log_full">保存完整输出</label>'
            . '<select id="rt-log_full" data-runtime="log_full" data-runtime-type="bool">'
            . '<option value="true"' . ($currentFull ? ' selected' : '') . '>开（原始全量保存，默认）</option>'
            . '<option value="false"' . (!$currentFull ? ' selected' : '') . '>关（普通实例日志，不保证完整）</option>'
            . '</select>'
            . '<div class="hint">开：每次运行的原始输出全量写入独立日志，不截断、不抽样；关：普通实例日志（允许裁剪）。'
            . '日志级别决定记录多少，本开关保证写下来的不丢；保存后下一次运行生效。</div></div>';

        $body = '
<div class="page-head">
  <div><h1 class="page-title">系统</h1><div class="page-sub">运行状态、参数设置与诊断</div></div>
</div>
<div class="stat-row">
  <div class="stat"><div class="stat-k">频道 / 任务</div><div class="stat-v" style="font-size:15px">' . (int)($state['channels'] ?? 0) . ' / ' . (int)($state['tasks'] ?? 0) . '</div></div>
  <div class="stat"><div class="stat-k">服务</div><div class="stat-v" style="font-size:15px">' . self::e($leaseText) . '</div></div>
  <div class="stat"><div class="stat-k">转码能力</div><div class="stat-v" style="font-size:15px">' . ($available ? '<span class="pill ok">可用</span>' : '<span class="pill bad">不可用</span>') . '</div></div>
  <div class="stat"><div class="stat-k">数据存储</div><div class="stat-v" style="font-size:15px">' . (($state['integrity'] ?? '') === 'ok' ? '正常' : '异常') . '</div></div>
</div>
<div class="grid-2 equal">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">媒体能力</h3><div class="card-sub">探测引擎版本 ' . self::e((string)($capabilities['version'] ?? '—')) . '</div></div></div>
    <div class="card-bd">
      <div class="kv">
        <div class="k">可用</div><div class="v">' . ($available ? '是' : '否') . '</div>
        <div class="k">错误</div><div class="v">' . self::e((string)($capabilities['error'] ?? '—')) . '</div>
        <div class="k">编码器</div><div class="v">' . (int)($capabilities['encoders'] ?? 0) . '</div>
        <div class="k">滤镜</div><div class="v">' . (int)($capabilities['filters'] ?? 0) . '</div>
        <div class="k">协议</div><div class="v">' . (int)($capabilities['protocols'] ?? 0) . '</div>
        <div class="k">封装器</div><div class="v">' . (int)($capabilities['muxers'] ?? 0) . '</div>
        <div class="k">解复用器</div><div class="v">' . (int)($capabilities['demuxers'] ?? 0) . '</div>
      </div>
      <div class="config-actions">
        <button class="btn" type="button" data-action="refresh-capabilities">重新检测</button>
        <span class="hint">重新探测本机媒体能力（刷新缓存）</span>
      </div>
    </div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">数据存储</h3><div class="card-sub">运行数据</div></div></div>
    <div class="card-bd"><div class="kv">
      <div class="k">频道</div><div class="v">' . (int)($state['channels'] ?? 0) . '</div>
      <div class="k">任务</div><div class="v">' . (int)($state['tasks'] ?? 0) . '</div>
      <div class="k">校验</div><div class="v">' . (($state['integrity'] ?? '') === 'ok' ? '正常' : '异常') . '</div>
    </div></div>
  </section>
</div>
' . self::gpuCard((array)($data['gpu'] ?? [])) . '
' . self::storageCard((array)($data['storage'] ?? []), (array)($data['tmpfs'] ?? [])) . '
<section class="card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">运行设置</h3><div class="card-sub">输出记录设置保存后下一次运行生效；其余设置修改后重新启动服务生效</div></div></div>
  <div class="card-bd">
    <div class="form-grid">
      ' . $runtimeField('tick_ms', '调度周期（毫秒）', '100-60000') . '
      ' . $runtimeField('max_spawn_per_cycle', '单轮最大拉起数', '0-64，0 表示不自动拉起') . '
      ' . $runtimeField('log_keep_days', '日志保留天数', '1-365') . '
      ' . $runtimeField('log_max_bytes_per_channel', '每频道日志上限（字节）', '≥ 1 MiB') . '
      ' . $runtimeField('segment_sweep_seconds', '过期切片兜底清理间隔（秒）', '0 关闭，默认 300；定期删除输出目录里未被播放列表引用且超过保留窗口的旧切片') . '
      ' . $levelField . '
      ' . $fullField . '
    </div>
    <div class="config-actions">
      <button class="btn btn-primary" data-action="save-settings">保存设置</button>
      <span class="hint">输出记录设置保存后下一次运行生效；其余设置修改后重新启动服务生效</span>
    </div>
    <div class="kv" style="margin-top:14px">
      <div class="k">兼容令牌（旧全局 Token）</div><div class="v">' . self::e($tokenSource) . '</div>
    </div>
    <div class="config-actions">
      <button class="btn" type="button" data-action="rotate-token" ' . ($tokenSourceKey === 'env' ? 'disabled title="令牌来自环境变量，无法在后台轮换"' : '') . '>轮换令牌</button>
      <span class="hint" id="token-hint">轮换后旧令牌立即失效，新令牌只显示一次</span>
    </div>
    <div id="token-result"></div>
  </div>
</section>
' . self::toolsCard((array)($data['tools'] ?? [])) . '
<section class="card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">诊断</h3><div class="card-sub">排查用信息，日常操作无需关注</div></div></div>
  <div class="card-bd">' . $diagBlock . $doctorBlock . $orphanBlock
    . '<div class="config-actions"><a class="btn" href="/system/diagnostics">下载诊断包</a>'
    . '<span class="hint">包含服务状态、工具检测与脱敏后的日志尾部</span></div>'
    . '</div>
</section>';

        // 2026-12-29（1.0.2）：系统页版本卡片保持中性，不再显示发行形态标签或插件解锁提示。
        $body .= '<section class="card" style="margin-top:16px"><div class="card-hd"><div>'
            . '<h3 class="card-title">版本</h3>'
            . '<div class="card-sub">版本 ' . self::e(self::appVersion()) . '</div></div></div></section>';

        return self::layout('系统', 'system', $body, $ctx + ['crumb' => '系统', 'sub' => '运行状态与诊断']);
    }

    /**
     * 「API 与集成」页面（BL-10，2026-12-30）：管理 API Key + 内置中文 API 文档。
     * 列表/页面不回显任何 Key 明文或哈希；明文只在创建/轮换接口响应中出现一次。
     *
     * @param array<string,mixed> $data
     */
    public static function apiPage(array $data, array $ctx): string
    {
        $keys = is_array($data['api_keys'] ?? null) ? $data['api_keys'] : [];
        $limit = (int)($data['limit'] ?? 50);
        $active = (int)($data['active'] ?? 0);
        $version = (string)($data['app_version'] ?? self::appVersion());
        $versionHtml = self::e($version);
        $httpPort = (int)($data['http_port'] ?? 18100);
        $httpsPort = (int)($data['https_port'] ?? 18443);
        $tokenSourceKey = (string)($data['api_token']['source'] ?? 'missing');
        $tokenSourceMap = [
            'env' => '环境变量（后台不可轮换）',
            'file' => '配置文件（后台可轮换）',
            'dev' => '开发模式',
            'missing' => '未配置',
            'invalid' => '无效',
        ];
        $tokenSource = $tokenSourceMap[$tokenSourceKey] ?? '未配置';

        $fmtTime = static function (mixed $value): string {
            $text = trim((string)($value ?? ''));
            return $text === '' ? '—' : str_replace(['T', 'Z'], [' ', ' UTC'], $text);
        };

        $rows = '';
        foreach ($keys as $key) {
            if (!is_array($key)) {
                continue;
            }
            $id = (string)($key['id'] ?? '');
            $name = (string)($key['name'] ?? '');
            $status = (string)($key['status'] ?? 'active');
            $statusLabel = match ($status) {
                'active' => '有效',
                'expired' => '已过期',
                'revoked' => '已吊销',
                default => $status,
            };
            $statusPill = $status === 'active' ? 'pill ok' : ($status === 'expired' ? 'pill warn' : 'pill bad');
            $scopes = is_array($key['scopes'] ?? null) ? implode(', ', array_map(static function (mixed $scope): string {
                $name = (string)$scope;
                return $name === 'channels:read' ? '频道只读（channels:read）' : $name;
            }, $key['scopes'])) : '';
            $actions = '';
            // 有效：轮换、吊销；已过期：轮换、吊销、删除记录；已吊销：仅删除记录（避免误删有效 Key）。
            if ($status !== 'revoked') {
                $actions .= '<button class="btn btn-sm" type="button" data-action="api-key-rotate" data-key-id="' . self::e($id) . '" data-key-name="' . self::e($name) . '">轮换</button>';
                $actions .= ' <button class="btn btn-sm" type="button" data-action="api-key-revoke" data-key-id="' . self::e($id) . '" data-key-name="' . self::e($name) . '">吊销</button>';
            }
            if ($status !== 'active') {
                $actions .= ' <button class="btn btn-sm btn-ghost" type="button" data-action="api-key-delete" data-key-id="' . self::e($id) . '" data-key-name="' . self::e($name) . '">删除记录</button>';
            }
            $rows .= '<tr>'
                . '<td><strong>' . self::e($name) . '</strong><div class="sub">' . self::e($id) . '</div></td>'
                . '<td class="mono">' . self::e((string)($key['prefix'] ?? '')) . '…</td>'
                . '<td class="mono">' . self::e($scopes) . '</td>'
                . '<td class="num">' . self::e($fmtTime($key['created_at'] ?? '')) . '</td>'
                . '<td class="num">' . self::e(($key['last_used_at'] ?? null) === null ? '从不' : $fmtTime($key['last_used_at'])) . '</td>'
                . '<td class="num">' . self::e(($key['expires_at'] ?? null) === null ? '永不过期' : $fmtTime($key['expires_at'])) . '</td>'
                . '<td><span class="' . $statusPill . '">' . self::e($statusLabel) . '</span></td>'
                . '<td class="right">' . $actions . '</td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="8"><div class="empty">尚未创建 API Key。点击下方「创建 API Key」，明文只在创建或轮换时显示一次。</div></td></tr>';
        }

        $apiDocHtml = <<<HTML
<section class="card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">API 文档</h3><div class="card-sub">系统 API v1 · 只读频道列表 · 当前版本 {$versionHtml}</div></div></div>
  <div class="card-bd">
    <div class="kv">
      <div class="k">主 Base URL</div><div class="v mono">/admin/api/v1</div>
      <div class="k">兼容别名</div><div class="v mono">/api/v1（旧调用方；行为相同）</div>
      <div class="k">管理端口</div><div class="v">HTTP {$httpPort} / HTTPS {$httpsPort}（同一站点；以部署配置为准）</div>
      <div class="k">OpenAPI 3</div><div class="v"><a href="/admin/api/v1/openapi.json" target="_blank" rel="noopener">/admin/api/v1/openapi.json</a>（旧路径 <span class="mono">/api/v1/openapi.json</span>；公开只读，不含密钥/真实域名）</div>
      <div class="k">认证</div><div class="v"><span class="mono">Authorization: Bearer &lt;API Key 或兼容令牌&gt;</span>；也可使用管理员会话 Cookie</div>
    </div>

    <h4>认证与权限范围</h4>
    <ul>
      <li><strong>API Key</strong>：在下方「API Key 管理」创建，请求头携带 <span class="mono">Authorization: Bearer tva_...</span>，也可用 <span class="mono">X-API-Token</span> 头提交。当前仅支持 <span class="mono">channels:read</span> 范围：只能访问 <span class="mono">GET /admin/api/v1/channels</span>，固定返回 summary 投影；访问其它接口返回 <strong>403</strong>。</li>
      <li><strong>兼容令牌（旧全局 Token）</strong>：原有 Bearer Token 继续可用，权限等同管理员；不带 <span class="mono">view</span> 时保持完整响应兼容。兼容令牌不能管理 API Key（管理接口返回 403）。</li>
      <li><strong>管理员会话</strong>：登录管理台后的 Cookie 会话可调用全部 API；写操作需附加 CSRF 令牌（<span class="mono">X-CSRF-Token</span> 或 <span class="mono">_csrf</span>），缺失返回 403。</li>
      <li><strong>公开接口</strong>：<span class="mono">GET /admin/api/v1/health</span> 与 <span class="mono">GET /admin/api/v1/openapi.json</span> 无需认证。</li>
      <li><strong>401 / 403 / 422</strong>：缺少或无效凭证、Key 已过期/已吊销统一返回 401（不区分原因，避免枚举）；Key 无接口权限返回 403；查询参数非法返回 422（<span class="mono">code=channels.invalid_query</span>）。</li>
    </ul>

    <h4>GET /admin/api/v1/channels</h4>
    <p>按 <span class="mono">name</span> 升序稳定排序。API Key 或带 <span class="mono">view=summary</span> 时返回稳定投影并支持筛选/分页；兼容令牌/管理员会话不带 <span class="mono">view</span> 时返回原完整响应（不保证字段稳定）。</p>
    <div class="table-wrap"><table>
      <thead><tr><th>参数</th><th>类型</th><th>说明</th></tr></thead>
      <tbody>
        <tr><td class="mono">view</td><td>string</td><td>固定 <span class="mono">summary</span>；其它值 422</td></tr>
        <tr><td class="mono">limit</td><td>integer</td><td>每页条数，默认 50，最大 200；越界/非整数 422</td></tr>
        <tr><td class="mono">offset</td><td>integer</td><td>偏移量，默认 0；负数/非整数 422</td></tr>
        <tr><td class="mono">q</td><td>string</td><td>按 name / channel_id / description 子串筛选（不区分大小写）</td></tr>
        <tr><td class="mono">state</td><td>string</td><td>按 observed_state 过滤：RUNNING/STARTING/DEGRADED/FAILED/QUARANTINED/ORPHANED/BACKOFF/PENDING/STOPPED/IDLE/PAUSED</td></tr>
        <tr><td class="mono">publish</td><td>string</td><td>按发布状态过滤：published/unpublished/publishing/error</td></tr>
      </tbody>
    </table></div>

    <h4>summary 字段</h4>
    <div class="table-wrap"><table>
      <thead><tr><th>字段</th><th>类型</th><th>说明</th></tr></thead>
      <tbody>
        <tr><td class="mono">name</td><td>string</td><td>频道名</td></tr>
        <tr><td class="mono">channel_id</td><td>string</td><td>最终频道 ID（用于发布路径/输出目录）</td></tr>
        <tr><td class="mono">description</td><td>string</td><td>频道描述（可为空）</td></tr>
        <tr><td class="mono">enabled</td><td>boolean</td><td>配置是否启用</td></tr>
        <tr><td class="mono">desired_state</td><td>string</td><td>期望状态：on / off</td></tr>
        <tr><td class="mono">observed_state</td><td>string</td><td>实际状态：RUNNING / STOPPED 等</td></tr>
        <tr><td class="mono">publish</td><td>object</td><td><span class="mono">{status, url, urls}</span>；status 为 published/unpublished/publishing/error</td></tr>
        <tr><td class="mono">updated_at</td><td>string|null</td><td>UTC ISO 8601（如 2026-12-30T12:00:00Z）；未知为 null</td></tr>
      </tbody>
    </table></div>
    <p class="hint">投影不包含 argv、路径、日志、事件原文、凭据或内部诊断字段。响应外层固定为 <span class="mono">{ok:true, data:{channels, total, limit, offset}}</span>。</p>

    <h4>示例</h4>
    <pre class="code-block">curl -s -H "Authorization: Bearer &lt;API_KEY&gt;" \
  "http://127.0.0.1:{$httpPort}/admin/api/v1/channels?view=summary&amp;limit=50&amp;offset=0"

HTTP/1.1 200 OK
{
  "ok": true,
  "data": {
    "channels": [
      {
        "name": "demo",
        "channel_id": "demo",
        "description": "示例频道",
        "enabled": true,
        "desired_state": "on",
        "observed_state": "RUNNING",
        "publish": {"status": "published", "url": "/demo/playlist.m3u8", "urls": ["/demo/playlist.m3u8"]},
        "updated_at": "2026-12-30T12:00:00Z"
      }
    ],
    "total": 1,
    "limit": 50,
    "offset": 0
  }
}</pre>
    <pre class="code-block">HTTP/1.1 401 Unauthorized
{"ok": false, "code": "unauthorized", "message": "未授权：API 凭证无效、已过期或已吊销"}

HTTP/1.1 403 Forbidden
{"ok": false, "code": "forbidden", "message": "该 API Key 仅允许访问 GET /admin/api/v1/channels（只读）"}

HTTP/1.1 422 Unprocessable Entity
{"ok": false, "code": "channels.invalid_query", "message": "limit 必须是 1-200 的整数"}</pre>

    <h4>管理 ACL、端口与版本政策</h4>
    <ul>
      <li>管理面与 API 走同一组管理 ACL（服务访问页「访问控制与协议」）：允许列表为空表示全部允许、屏蔽优先；回环地址与 <span class="mono">/api/v1/health</span> 探活豁免。管理 ACL 同时作用于 HTTP {$httpPort} 与 HTTPS {$httpsPort}。</li>
      <li>HTTPS {$httpsPort} 默认使用本地自签证书（管理员可自行替换）；客户端需信任对应证书。</li>
      <li>API 版本为 v1，主路径 <span class="mono">/admin/api/v1</span>；旧 <span class="mono">/api/v1</span> 为兼容别名。当前无弃用计划；如需破坏性变更将新增路径版本并在 CHANGELOG 与文档提前公告。</li>
      <li>字段只增不删；新增字段视为兼容变更。响应时间统一为 UTC ISO 8601。</li>
    </ul>
  </div>
</section>
HTML;

        $keysPanel = '<section class="card">
  <div class="card-hd"><div><h3 class="card-title">API Key 管理</h3><div class="card-sub">API Key 用于外部只读调用（scope=channels:read）；明文只在创建/轮换时显示一次，服务器只保存哈希</div></div></div>
  <div class="card-bd">
    <div class="form-grid">
      <div class="field"><label for="api-key-name">名称</label><input id="api-key-name" type="text" maxlength="60" placeholder="例如：监控脚本" autocomplete="off"></div>
      <div class="field"><label for="api-key-scope">权限范围</label><select id="api-key-scope"><option value="channels:read">channels:read（只读频道列表）</option></select></div>
      <div class="field"><label for="api-key-expiry">有效期</label><select id="api-key-expiry"><option value="">永不过期</option><option value="30">30 天</option><option value="90">90 天</option><option value="365">365 天</option></select></div>
    </div>
    <div class="config-actions">
      <button class="btn btn-primary" type="button" data-action="api-key-create">创建 API Key</button>
      <span class="hint">当前有效 ' . $active . ' / 上限 ' . $limit . ' 个；已吊销/已过期的 Key 不占上限</span>
    </div>
    <div id="api-key-result" aria-live="polite"></div>
    <div class="table-wrap" style="margin-top:12px"><table>
      <thead><tr><th>名称 / ID</th><th>前缀</th><th>范围</th><th>创建时间</th><th>最近使用</th><th>有效期至</th><th>状态</th><th class="right">操作</th></tr></thead>
      <tbody>' . $rows . '</tbody>
    </table></div>
    <p class="hint">安全说明：Key 明文不会写入日志、审计或数据库；页面与列表不显示完整 Key。轮换后旧 Key 立即失效；未指定新有效期时保留原有效期，已过期 Key 必须指定新的有效期（否则 422）；吊销后立即不可用；已过期/已吊销的 Key 可删除记录（不影响审计事件）。</p>
  </div>
</section>
<section class="card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">兼容令牌（旧全局 Token）</h3><div class="card-sub">保留给已有调用方，权限等同管理员；不能管理 API Key。建议新集成使用 API Key</div></div></div>
  <div class="card-bd">
    <div class="kv"><div class="k">当前来源</div><div class="v">' . self::e($tokenSource) . '</div></div>
    <div class="config-actions">
      <a class="btn" href="/system">前往系统页管理/轮换</a>
      <span class="hint">兼容令牌由系统页「运行设置」管理；本页仅展示来源，不重复提供轮换入口</span>
    </div>
  </div>
</section>';

        $body = '<div id="api-tabs" class="tabs" role="tablist" aria-label="API 与集成">'
            . '<button class="tab active" type="button" role="tab" aria-selected="true" data-api-tab="keys">API Key 管理</button>'
            . '<button class="tab" type="button" role="tab" aria-selected="false" data-api-tab="docs">API 文档</button>'
            . '</div>'
            . '<div class="tab-panel" data-api-panel="keys">' . $keysPanel . '</div>'
            . '<div class="tab-panel" data-api-panel="docs">' . $apiDocHtml . '</div>';

        return self::layout('API 与集成', 'api', $body, $ctx + ['crumb' => 'API 与集成', 'sub' => 'API Key、认证与接口文档']);
    }

    /**
     * W70/T4-46：内存盘（tmpfs）存储保护卡片——使用率、阈值状态、可用频道数估算。
     *
     * @param list<array<string,mixed>> $rows
     */
    private static function storageCard(array $rows, array $tmpfs = []): string
    {
        $levelLabels = [
            'ok' => ['正常', 'ok'],
            'warn' => ['预警（≥80%）', 'warn'],
            'high' => ['偏高（≥90%，自动清理）', 'warn'],
            'emergency' => ['紧急保护（≥95%，暂停低优先级）', 'bad'],
        ];
        if ($rows === []) {
            $html = '<div class="empty">未配置内存盘存储。频道存储位置可选磁盘或内存盘（如 /dev/shm/live）；内存盘必须设置容量上限，使用率 80% 预警、90% 自动清理、95% 暂停低优先级频道。</div>';
        } else {
            $body = '';
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ratio = (float)($row['ratio'] ?? 0);
                $level = (string)($row['level'] ?? 'ok');
                [$label, $pill] = $levelLabels[$level] ?? [$level, 'idle'];
                $total = (int)($row['total'] ?? 0);
                $used = (int)($row['used'] ?? 0);
                $free = (int)($row['free'] ?? 0);
                $capacity = (int)($row['capacity'] ?? 0);
                $maxBytes = (int)($row['maxBytes'] ?? 0);
                $channels = (int)($row['channels'] ?? 0);
                $paused = (int)($row['paused_channels'] ?? 0);
                $body .= '<tr>'
                    . '<td class="mono">' . self::e((string)($row['mount'] ?? '')) . '</td>'
                    . '<td>' . self::e((string)($row['fstype'] ?? '') !== '' ? (string)$row['fstype'] : '—') . '</td>'
                    . '<td>' . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes($total)) . '</td>'
                    . '<td>' . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes($used))
                    . '（' . sprintf('%.1f%%', $ratio * 100) . '）</td>'
                    . '<td>' . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes($free)) . '</td>'
                    . '<td><span class="pill ' . $pill . '">' . self::e($label) . '</span></td>'
                    . '<td>' . $channels . ' / ' . ($capacity > 0 ? (string)$capacity : '—') . '</td>'
                    . '<td>' . ($paused > 0 ? $paused . ' 个暂停' : '—') . '</td>'
                    . '</tr>';
            }
            $html = '<div class="table-wrap"><table><thead><tr>'
                . '<th>挂载点</th><th>文件系统</th><th>总量</th><th>已用</th><th>可用</th><th>阈值状态</th><th>频道 / 估算上限</th><th>保护暂停</th>'
                . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
                . '<div class="hint" style="margin-top:8px">估算上限 = 挂载总量 × 90% ÷ 每频道容量上限（storage.maxBytes）；'
                . '创建或启动时超过上限或使用率达到 95% 会被拒绝准入并记录原因。</div>';
        }
        $tmpfsSection = '';
        if ($tmpfs !== []) {
            $rowsHtml = '';
            foreach ((array)($tmpfs['mounts'] ?? []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $label = !empty($entry['recommended'])
                    ? '<span class="pill ok">推荐</span>'
                    : (!empty($entry['writable']) ? '<span class="pill idle">可选</span>' : '<span class="pill bad">不可用</span>');
                $srState = !empty($entry['serviceRootExists']) ? '已初始化' : '未初始化';
                $rowsHtml .= '<tr>'
                    . '<td class="mono">' . self::e((string)($entry['mount'] ?? '')) . '</td>'
                    . '<td>' . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes((int)($entry['total'] ?? 0))) . '</td>'
                    . '<td>' . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes((int)($entry['free'] ?? 0))) . '</td>'
                    . '<td>' . (!empty($entry['writable']) ? '可写' : '不可写') . '</td>'
                    . '<td>' . $label . ' <span class="sub">' . self::e((string)($entry['reason'] ?? '')) . '</span></td>'
                    . '<td>' . self::e($srState) . ' · ' . (int)($entry['channelDirs'] ?? 0) . ' 个频道目录 · '
                    . self::e(\Streaming\Infrastructure\StorageGuard::formatBytes((int)($entry['used'] ?? 0))) . '</td>'
                    . '</tr>';
            }
            if ($rowsHtml === '') {
                $rowsHtml = '<tr><td colspan="6"><div class="empty">当前系统未检测到可写内存盘（容器部署可预留共享内存 --shm-size，或输出改用磁盘）</div></td></tr>';
            }
            $tmpfsSection = '<div style="margin-top:14px"><div class="card-sub" style="margin-bottom:6px">系统内存盘探测（服务目录：'
                . self::e((string)($tmpfs['serviceRoot'] ?? '')) . '；内存输出兜底清理 '
                . (int)($tmpfs['memorySweepSeconds'] ?? 15) . ' 秒、健康检查 ' . (int)($tmpfs['memoryHotInterval'] ?? 1) . ' 秒）</div>'
                . '<div class="table-wrap"><table><thead><tr><th>挂载点</th><th>总量</th><th>可用</th><th>可写</th><th>状态</th><th>服务目录 / 频道目录 / 占用</th></tr></thead><tbody>'
                . $rowsHtml . '</tbody></table></div>'
                . (((string)($tmpfs['hint'] ?? '')) !== '' ? '<div class="inline-note" style="margin-top:8px">' . self::e((string)$tmpfs['hint']) . '</div>' : '')
                . '<div class="config-actions" style="margin-top:8px">'
                . '<button class="btn btn-sm" type="button" data-action="tmpfs-refresh">重新检测</button>'
                . '<button class="btn btn-sm" type="button" data-action="tmpfs-prepare">初始化服务目录</button>'
                . '<button class="btn btn-sm" type="button" data-action="tmpfs-cleanup">清理未引用目录</button>'
                . '<span class="hint" id="tmpfs-hint">初始化服务目录幂等；清理只删除服务目录下无对应频道的残留目录</span></div></div>';
        }
        return '<section class="card" style="margin-top:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">内存盘存储保护</h3>'
            . '<div class="card-sub">80% 预警 · 90% 自动清理 · 95% 暂停低优先级频道</div></div></div>'
            . '<div class="card-bd">' . $html . $tmpfsSection . '</div></section>';
    }

    /**
     * GPU 检测（T4-49）：厂商、设备、编码器与三态；只影响编码参数页的可见性。
     *
     * @param list<array<string,mixed>> $gpu
     */
    private static function gpuCard(array $gpu): string
    {
        $labels = ['verified' => '已实测', 'detected' => '已检测·未验证', 'absent' => '不可用', 'unknown' => '未检测'];
        if ($gpu === []) {
            $rows = '<tr><td colspan="4"><div class="empty">未读取到 GPU 检测结果</div></td></tr>';
        } else {
            $rows = '';
            foreach ($gpu as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $state = (string)($row['state'] ?? 'unknown');
                $pill = match ($state) {
                    'verified' => 'ok',
                    'detected' => 'warn',
                    'absent' => 'idle',
                    default => 'idle',
                };
                $encoders = (int)($row['encoders'] ?? 0);
                $device = ($row['value'] ?? '') === 'cpu'
                    ? 'CPU'
                    : ($encoders > 0 ? ($state === 'absent' ? '未检测到设备' : '已检测到设备') : '—');
                $rows .= '<tr>'
                    . '<td>' . self::e((string)($row['label'] ?? $row['value'] ?? '')) . '</td>'
                    . '<td>' . self::e($device) . '</td>'
                    . '<td>' . $encoders . '</td>'
                    . '<td><span class="pill ' . $pill . '" title="' . self::e((string)($row['reason'] ?? '')) . '">'
                    . self::e($labels[$state] ?? $state) . '</span></td>'
                    . '</tr>';
            }
        }

        return '<section class="card" style="margin-top:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">GPU 检测</h3>'
            . '<div class="card-sub">只影响编码参数页的可选厂商；不改变已保存的频道配置</div></div></div>'
            . '<div class="card-bd">'
            . '<div class="table-wrap"><table><thead><tr><th>厂商</th><th>设备</th><th>编码器</th><th>状态</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>'
            . '<div class="config-actions"><a class="btn" href="/system">重新检测</a>'
            . '<span class="hint">重新扫描设备与编码器清单后刷新本页</span></div>'
            . '</div></section>';
    }

    /**
     * 系统工具路径与检测（T4-48）。属管理员配置面，允许显示工具名与路径。
     *
     * @param list<array<string,mixed>> $tools
     */
    private static function toolsCard(array $tools): string
    {
        $rows = '';
        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $key = (string)($tool['key'] ?? '');
            $label = (string)($tool['label'] ?? $key);
            $path = (string)($tool['path'] ?? '');
            $available = (bool)($tool['available'] ?? false);
            $required = (bool)($tool['required'] ?? false);
            $version = (string)($tool['version'] ?? '');
            if ($path === '') {
                $state = '未配置';
                $pill = 'warn';
            } elseif ($available) {
                $state = '可用';
                $pill = 'ok';
            } else {
                $state = '不可用';
                $pill = 'bad';
            }
            $detail = $version !== '' ? $version : (string)($tool['note'] ?? '');
            $rows .= '<tr>'
                . '<td>' . self::e($label) . ($required ? ' <span class="pill idle">必需</span>' : '') . '</td>'
                . '<td><input type="text" data-tool="' . self::e($key) . '" value="' . self::e($path) . '" placeholder="可执行文件路径"></td>'
                . '<td><span class="pill ' . $pill . '" data-tool-state="' . self::e($key) . '">' . self::e($state) . '</span></td>'
                . '<td><span class="muted" data-tool-version="' . self::e($key) . '">' . self::e($detail) . '</span></td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="4"><div class="empty">未读取到工具状态，点「重新检测」刷新</div></td></tr>';
        }

        return '<section class="card" id="tools-config" style="margin-top:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">工具路径</h3>'
            . '<div class="card-sub">管理员配置；环境变量优先于此处；修改后点「保存并检测」</div></div></div>'
            . '<div class="card-bd">'
            . '<div class="table-wrap"><table><thead><tr><th>用途</th><th>路径</th><th>状态</th><th>版本</th></tr></thead><tbody>'
            . $rows
            . '</tbody></table></div>'
            . '<div class="config-actions">'
            . '<button class="btn" type="button" data-action="save-tools">保存并检测</button>'
            . '<button class="btn" type="button" data-action="detect-tools">重新检测</button>'
            . '<span class="hint" id="tools-hint">转码/探测工具缺失会阻断核心功能；抓包/解析/网络工具缺失只禁用对应功能</span>'
            . '</div></div></section>';
    }

    /**
     * 编码参数页：展示真实参数与引用关系，并提供新建/新版本/切换版本/删除（写走控制面）。
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */
    public static function profiles(array $data, array $ctx): string
    {
        $profiles = $data['profiles'] ?? [];
        $gpuLabels = ['verified' => '已实测', 'detected' => '已检测·未验证', 'absent' => '不可用', 'unknown' => '未检测'];
        $rows = '';
        foreach ($profiles as $profile) {
            $gpu = (string)($profile['gpuState'] ?? 'none');
            $gpuPill = $gpu === 'none'
                ? '<span class="pill idle">CPU</span>'
                : '<span class="pill ' . ($gpu === 'detected' ? 'warn' : ($gpu === 'absent' ? 'bad' : 'ok')) . '">'
                    . self::e((string)($profile['hw']['vendorLabel'] ?? $profile['hw']['vendor'] ?? $gpu)) . ' · ' . self::e($gpuLabels[$gpu] ?? $gpu) . '</span>';
            $refs = [];
            foreach (($profile['usedBy'] ?? []) as $ref) {
                $refs[] = self::e(($ref['channel'] ?? '') . '/' . ($ref['output'] ?? '') . '@' . ($ref['reference'] ?? ''));
            }
            $id = (string)($profile['id'] ?? '');
            $watermark = is_array($profile['watermark'] ?? null) ? $profile['watermark'] : [];
            $wmCount = 0;
            if (!empty($watermark['enabled'])) {
                $wmCount = is_array($watermark['items'] ?? null) && $watermark['items'] !== []
                    ? count($watermark['items'])
                    : (count((array)($watermark['files'] ?? [])) > 0 ? 1 : 0);
            }
            $video = $profile['video'] ?? [];
            $detail = trim((string)($video['preset'] ?? ''));
            if (trim((string)($video['profile'] ?? '')) !== '') {
                $detail .= ($detail !== '' ? ' · ' : '') . (string)$video['profile'];
            }
            if (trim((string)($video['rateControl'] ?? '')) !== '') {
                $detail .= ($detail !== '' ? ' · ' : '') . (string)$video['rateControl'];
            }
            $rows .= '<tr>'
                . '<td><span class="name">' . self::e($profile['name'] ?? '') . '</span><div class="sub">' . self::e($id . '@v' . ($profile['version'] ?? 1)) . '</div></td>'
                . '<td>' . self::e(($video['codec'] ?? '—')) . ($detail !== '' ? '<div class="sub">' . self::e($detail) . '</div>' : '') . '</td>'
                . '<td>' . self::e(($video['resolution'] ?? '—') . ' · ' . ($video['bitrate'] ?? '—')) . '</td>'
                . '<td>' . self::e(($profile['audio']['codec'] ?? '—') . ' ' . ($profile['audio']['bitrate'] ?? '')) . '</td>'
                . '<td>' . $gpuPill . '</td>'
                . '<td>' . ($wmCount > 0 ? '<span class="pill info">' . $wmCount . ' 项</span>' : '<span class="pill idle">无</span>') . '</td>'
                . '<td>' . ($refs !== [] ? '<div class="chips"><span class="chip">' . implode('</span><span class="chip">', $refs) . '</span></div>' : '<span class="pill idle">无引用</span>') . '</td>'
                . '<td>' . (!empty($profile['available']) ? '<span class="pill ok">可用</span>' : '<span class="pill bad">不可用</span>') . '</td>'
                . '<td class="right"><div class="row-actions">'
                . '<button class="btn btn-sm" data-action="profile-version" data-profile="' . self::e($id) . '">新版本</button>'
                . '<button class="btn btn-sm" data-action="profile-assign" data-profile="' . self::e($id) . '">切换版本</button>'
                . '<button class="btn btn-sm btn-danger" data-action="profile-delete" data-profile="' . self::e($id) . '">删除</button>'
                . '</div></td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="9"><div class="empty">还没有编码参数</div></td></tr>';
        }

        $init = json_encode(
            ['profiles' => $profiles, 'channels' => $data['channels'] ?? [], 'catalog' => $data['catalog'] ?? []],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        ) ?: '{"profiles":[],"channels":[],"catalog":{}}';

        $body = '<div class="page-head">'
            . '<div><h1 class="page-title">编码参数</h1><div class="page-sub">' . count($profiles) . ' 个参数 · GPU 参数 ' . (int)($data['gpuCount'] ?? 0) . ' 个 · 修改会生成新版本</div></div>'
            . '<div class="page-actions"><button class="btn btn-primary" data-action="profile-new">新建编码参数</button></div>'
            . '</div>'
            . '<script type="application/json" id="profiles-init">' . $init . '</script>'
            . '<div class="kpi-grid" style="grid-template-columns:repeat(4,minmax(0,1fr))">'
            . '<div class="kpi"><div class="kpi-label">参数总数</div><div class="kpi-value">' . count($profiles) . '</div><div class="kpi-foot">可复用的编码设置</div></div>'
            . '<div class="kpi green"><div class="kpi-label">GPU 参数</div><div class="kpi-value">' . (int)($data['gpuCount'] ?? 0) . '</div><div class="kpi-foot">按当前机器能力标注</div></div>'
            . '<div class="kpi"><div class="kpi-label">被引用输出</div><div class="kpi-value">' . array_sum(array_map(static fn ($p): int => count($p['usedBy'] ?? []), $profiles)) . '</div><div class="kpi-foot">被频道引用</div></div>'
            . '<div class="kpi gray"><div class="kpi-label">版本</div><div class="kpi-value" style="font-size:18px">名称@版本</div><div class="kpi-foot">已有频道继续使用原版本</div></div>'
            . '</div>'
            . '<section class="card"><div class="card-hd"><div><h3 class="card-title">参数列表</h3><div class="card-sub">按名称与版本管理 · 正在使用的参数不能删除</div></div></div>'
            . '<div class="table-wrap"><table><thead><tr><th>参数</th><th>视频</th><th>分辨率/码率</th><th>音频</th><th>GPU</th><th>水印</th><th>被引用</th><th>状态</th><th class="right">操作</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';

        return self::layout('编码参数', 'profiles', $body, $ctx + ['crumb' => '编码参数', 'sub' => '命名参数 · 版本与引用']);
    }

    /**
     * 服务访问页：展示/编辑发布入口（config/publish.json），并提供 IP 访问测试。
     * 规则实际下发依赖 frampp caddy-access，页面明确标注未接入。
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     */
    public static function services(array $data, array $ctx): string
    {
        $services = $data['services'] ?? [];
        $modeLabel = static fn (string $mode): string => match ($mode) {
            'frampp-subpath' => 'frampp 子路径',
            'dedicated-port' => '独立端口（已取消）',
            'none' => '不发布',
            default => $mode,
        };
        $listText = static function (mixed $value): string {
            if (is_array($value)) {
                return implode(', ', array_map('strval', $value));
            }
            return (string)$value;
        };
        // 2026-12-28 新口径：固定 18100/18443 双管理端口；流协议 HTTP/HTTPS/都支持；无证书管理界面。
        $psForLabel = is_array($data['publishSettings']['settings'] ?? null)
            ? $data['publishSettings']['settings']
            : \Streaming\Kernel\PublishSettings::resolve([]);
        $protocolForLabel = (string)($psForLabel['protocol'] ?? 'both');
        $httpsPortLabel = 18443;
        $httpsEnabledLabel = $protocolForLabel !== 'http';
        $protocolLabelText = match ($protocolForLabel) {
            'http' => '仅 HTTP',
            'https' => '仅 HTTPS',
            default => 'HTTP+HTTPS',
        };
        $rows = '';
        // 2026-12-25（QA）：自动入口访问策略跟随同频道/同 target 的手动入口时，列表明确标注。
        $manualTargets = [];
        foreach ((array)$services as $svc) {
            if (is_array($svc) && empty($svc['auto_publish']) && (string)($svc['mode'] ?? '') === 'frampp-subpath') {
                $manualTargets[(string)($svc['channel'] ?? '') . '|' . rtrim((string)($svc['target'] ?? ''), '/\\')] = true;
            }
        }
        foreach ($services as $service) {
            $policyFollow = !empty($service['auto_publish'])
                && isset($manualTargets[(string)($service['channel'] ?? '') . '|' . rtrim((string)($service['target'] ?? ''), '/\\')]);
            $deprecatedMode = (string)($service['mode'] ?? '') === 'dedicated-port';
            $status = (string)($service['status'] ?? 'disabled');
            $unpublished = $deprecatedMode || ($service['published'] ?? true) === false || $status === 'unpublished';
            $statusPill = match (true) {
                $deprecatedMode => '<span class="pill bad"><span class="dot"></span>已取消</span>',
                $unpublished => '<span class="pill idle"><span class="dot"></span>未发布</span>',
                $status === 'active' => '<span class="pill ok"><span class="dot"></span>active</span>',
                $status === 'error' => '<span class="pill bad"><span class="dot"></span>error</span>',
                $status === 'pending' => '<span class="pill warn"><span class="dot"></span>pending</span>',
                default => '<span class="pill idle"><span class="dot"></span>disabled</span>',
            };
            $id = (string)($service['id'] ?? '');
            $sourceLabel = ($id !== '' && ($service['published'] ?? true) !== false)
                ? (!empty($service['auto_publish']) ? '自动发布' : '手动')
                : '';
            $serviceUrl = (string)($service['url'] ?? '');
            $httpsUrlHtml = '';
            if ($httpsEnabledLabel && str_starts_with($serviceUrl, '/')) {
                $httpsUrlHtml = '<div class="sub">HTTPS：' . self::e(self::maskSource('https://127.0.0.1:18443' . $serviceUrl)) . '</div>';
            }
            $rows .= '<tr>'
                . '<td><span class="name">' . self::e($service['channel'] ?? '') . '</span><div class="sub">' . self::e($service['output'] ?? '') . ($sourceLabel !== '' ? ' · ' . self::e($sourceLabel) : '') . ($policyFollow ? ' · 策略跟随手动入口' : '') . '</div></td>'
                . '<td><span class="pill ' . (($service['kind'] ?? '') === 'DASH' ? 'info' : 'idle') . '">' . self::e($service['kind'] ?? '') . '</span></td>'
                . '<td>' . self::e($modeLabel((string)($service['mode'] ?? ''))) . '<div class="sub">' . self::e((string)($service['path'] ?? ($service['port'] ?? ''))) . '</div><div class="sub"><span class="pill info">' . self::e($protocolLabelText) . '</span></div></td>'
                . '<td><span class="source-url" title="' . self::e(self::maskSource($serviceUrl)) . '">' . self::e(self::maskSource($serviceUrl)) . '</span>' . $httpsUrlHtml . '</td>'
                . '<td><span class="pill idle">' . self::e((string)($service['access'] ?? '')) . '</span>'
                . ((string)($service['access'] ?? '') === 'custom'
                    ? '<div class="sub">allow ' . self::e($listText($service['allow'] ?? '')) . ' / deny ' . self::e($listText($service['deny'] ?? '')) . '</div>'
                    : '') . '</td>'
                . '<td>' . $statusPill . ($deprecatedMode
                    ? '<div class="sub">独立端口已取消，请迁移到子路径或删除</div>'
                    : ($unpublished ? '<div class="sub">发布后生效</div>' : self::probeMeta($service))) . '</td>'
                . '<td class="right"><div class="row-actions">'
                . ($id !== ''
                    ? '<button class="btn btn-sm" data-action="publish-edit" data-publish="' . self::e($id) . '">编辑</button>'
                        . '<button class="btn btn-sm btn-danger" data-action="publish-delete" data-publish="' . self::e($id) . '">删除</button>'
                    : '<button class="btn btn-sm btn-primary" data-action="publish-publish"'
                        . ' data-channel="' . self::e($service['channel'] ?? '') . '"'
                        . ' data-output="' . self::e($service['output'] ?? '') . '"'
                        . ' data-kind="' . self::e($service['kind'] ?? 'HLS') . '">发布</button>')
                . '</div></td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7"><div class="empty">还没有 HLS/DASH 输出可发布</div></td></tr>';
        }

        // T4-79 D1：嵌在页面里的初始化数据也只放脱敏后的 URL/源地址（前端只用到名称等字段）。
        $initServices = [];
        foreach ($services as $initService) {
            if (!is_array($initService)) {
                continue;
            }
            if (isset($initService['url'])) {
                $initService['url'] = self::maskSource($initService['url']);
            }
            $initServices[] = $initService;
        }
        $initChannels = [];
        foreach ((array)($data['channels'] ?? []) as $initChannel) {
            if (!is_array($initChannel)) {
                continue;
            }
            if (isset($initChannel['source'])) {
                $initChannel['source'] = self::maskSource($initChannel['source']);
            }
            $initChannels[] = $initChannel;
        }
        $init = json_encode(
            ['services' => $initServices, 'channels' => $initChannels],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        ) ?: '{"services":[],"channels":[]}';
        $source = (string)($data['source'] ?? 'derived');
        $sourceLabel = $source === 'publish.json' ? '发布配置' : '频道输出';

        // T4-87：服务访问缺省路径与存储根映射卡。
        $ps = is_array($data['publishSettings'] ?? null) ? $data['publishSettings'] : [];
        $psSettings = is_array($ps['settings'] ?? null) ? $ps['settings'] : \Streaming\Kernel\PublishSettings::resolve([]);
        $psExposure = is_array($ps['exposure'] ?? null) ? $ps['exposure'] : [];
        $aliasHtml = '';
        foreach ((array)($psSettings['aliases'] ?? []) as $i => $alias) {
            if (!is_array($alias)) {
                continue;
            }
            $aliasHtml .= '<div class="form-grid pub-alias-row" style="margin-top:8px">'
                . '<div class="field"><label>额外前缀</label><input type="text" data-alias-field="prefix" value="' . self::e((string)($alias['prefix'] ?? '')) . '" placeholder="/live"></div>'
                . '<div class="field"><label>指向的存储根</label><input type="text" data-alias-field="root" value="' . self::e((string)($alias['root'] ?? 'auto')) . '" placeholder="auto 或绝对目录"></div>'
                . '<div class="field" style="align-self:end"><button class="btn btn-sm btn-danger" type="button" data-action="pub-alias-remove">移除前缀</button></div>'
                . '</div>';
        }
        $exposureRows = '';
        foreach ($psExposure as $channelName => $exp) {
            if (!is_array($exp)) {
                continue;
            }
            foreach ((array)($exp['outputs'] ?? []) as $o) {
                if (!is_array($o)) {
                    continue;
                }
                $urls = (array)($o['urls'] ?? []);
                $exposureRows .= '<tr>'
                    . '<td><span class="name">' . self::e((string)$channelName) . '</span><div class="sub">' . self::e((string)($o['name'] ?? '')) . ' · ' . self::e((string)($o['kind'] ?? 'HLS')) . '</div></td>'
                    . '<td class="mono">' . self::e((string)($o['target'] ?? '')) . '</td>'
                    . '<td>' . ($urls === []
                        ? '<span class="pill idle">未暴露</span><div class="sub">自定义输出目录，未通过服务访问提供</div>'
                        : implode('<br>', array_map(static fn (string $u): string => '<span class="source-url">' . self::e(self::maskSource($u)) . '</span>', $urls)))
                    . '</td></tr>';
            }
        }
        if ($exposureRows === '') {
            $exposureRows = '<tr><td colspan="3"><div class="empty">暂无 HLS/DASH 输出</div></td></tr>';
        }
        $psPublished = !empty($ps['published']);
        $psHasSettings = !empty($ps['hasSettings']);
        $psPort = (int)($psSettings['port'] ?? 0);
        $psStatusText = !$psHasSettings
            ? '尚未保存映射设置：当前按默认 / 与自动存储根解析；保存并应用后生效（未发布 404 属预期）'
            : (!$psPublished
                ? '已保存，应用并发布后生效（未发布 404 属预期）'
                : '已应用并发布；管理端口：HTTP 18100 / HTTPS 18443');
        $psInit = [
            'settings' => $psSettings,
            'digest' => (string)($ps['digest'] ?? ''),
            'exposure' => $psExposure,
            'tmpfs' => is_array($ps['tmpfs'] ?? null) ? $ps['tmpfs'] : [],
            'hasSettings' => (bool)($ps['hasSettings'] ?? false),
            'published' => $psPublished,
            'port' => $psPort,
        ];
        $settingsCard = '<section class="card" id="publish-settings-card" style="margin-top:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">缺省路径与存储根映射</h3>'
            . '<div class="card-sub">缺省前缀（/ → /频道ID/playlist.m3u8；可设 /live）；存储根 auto 跟随各频道输出（内存盘优先），也可指定内存盘目录或磁盘目录；额外前缀可同时提供多条 URL</div></div></div>'
            . '<div class="card-bd">'
            . '<script type="application/json" id="publish-settings-init">' . (json_encode($psInit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}') . '</script>'
            . '<div class="form-grid">'
            . '<div class="field"><label for="pub-default-path">缺省路径</label><input id="pub-default-path" type="text" value="' . self::e((string)($psSettings['defaultPath'] ?? '/')) . '" placeholder="/ 或 /live">'
            . '<div class="hint">/ 开头的段仅小写字母、数字、下划线、连字符；保留名不可用</div></div>'
            . '<div class="field"><label for="pub-root-mode">缺省存储根</label><select id="pub-root-mode">'
            . '<option value="auto"' . (((string)($psSettings['root'] ?? 'auto')) === 'auto' ? ' selected' : '') . '>自动（跟随频道输出存储，内存盘优先）</option>'
            . '<option value="custom"' . (((string)($psSettings['root'] ?? 'auto')) !== 'auto' ? ' selected' : '') . '>指定目录</option></select>'
            . '<input id="pub-root-path" type="text" style="margin-top:6px" value="' . self::e((string)($psSettings['root'] ?? 'auto') === 'auto' ? '' : (string)$psSettings['root']) . '" placeholder="绝对目录，如 /dev/shm/streaming2026/live-transcoder"></div>'
            . '</div>'
            . '<div id="pub-alias-list">' . $aliasHtml . '</div>'
            . '<div class="config-actions" style="margin-top:8px">'
            . '<button class="btn btn-sm" type="button" data-action="pub-alias-add">添加额外前缀</button>'
            . '<button class="btn btn-primary" type="button" data-action="publish-settings-save">保存映射</button>'
            . '<button class="btn" type="button" data-action="publish-settings-apply">应用发布</button>'
            . '<span class="hint" id="publish-settings-hint">' . self::e($psStatusText) . ' · 保存前会显示受影响频道与新旧 URL 供确认</span></div>'
            . '<div class="table-wrap" style="margin-top:12px"><table><thead><tr><th>频道/输出</th><th>输出目录</th><th>访问 URL</th></tr></thead><tbody>'
            . $exposureRows . '</tbody></table></div>'
            . '</div></section>';

        // 2026-12-28 新口径：访问控制与流协议（证书由管理员自行管理，默认自签证书保证 18443 可用；无独立流端口）。
        $psProtocol = (string)($psSettings['protocol'] ?? 'both');
        $psAccess = is_array($psSettings['access'] ?? null) ? $psSettings['access'] : [];
        // 2026-12-29：访问控制列表改为多行文本，每行一个 IP/CIDR（后端仍按空白/逗号拆分）。
        $aclText = static function ($list): string {
            return is_array($list) ? implode("\n", array_map('strval', $list)) : (string)$list;
        };
        $streamAllow = $aclText($psAccess['stream']['allow'] ?? []);
        $streamDeny = $aclText($psAccess['stream']['deny'] ?? []);
        $adminAllow = $aclText($psAccess['admin']['allow'] ?? []);
        $adminDeny = $aclText($psAccess['admin']['deny'] ?? []);
        $protocolOptions = '';
        foreach ([
            'both' => 'HTTP 与 HTTPS 都支持（默认）',
            'http' => '仅 HTTP（HTTPS 流返回 403）',
            'https' => '仅 HTTPS（HTTP 流跳转 HTTPS）',
        ] as $protoValue => $protoText) {
            $protocolOptions .= '<option value="' . self::e($protoValue) . '"' . ($psProtocol === $protoValue ? ' selected' : '') . '>' . self::e($protoText) . '</option>';
        }
        $aclCard = '<section class="card" id="publish-access-card" style="margin-top:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">访问控制与流协议</h3><div class="card-sub">管理面固定为 HTTP 18100 与 HTTPS 18443（同一站点，证书由管理员自行管理，默认自签证书）；流协议可选 HTTP / HTTPS / 都支持；允许列表为空表示全部允许，屏蔽列表优先</div></div></div>'
            . '<div class="card-bd">'
            . '<div class="form-grid">'
            . '<div class="field"><label for="pub-protocol">流访问协议</label><select id="pub-protocol">' . $protocolOptions . '</select>'
            . '<div class="hint">仅作用于流发布路径（静态默认根与例外入口）；管理界面/API 在 18100 与 18443 均可用，不删除、不重载站点片段</div></div>'
            . '<div class="field"><label for="pub-access-stream-allow">流访问允许列表（每行一个 IP/CIDR，空=全部允许）</label><textarea id="pub-access-stream-allow" class="acl-textarea" rows="4" placeholder="每行一个 IP/CIDR，例如：&#10;10.0.0.0/8&#10;203.0.113.10">' . self::e($streamAllow) . '</textarea><div class="hint">每行一个 IP/CIDR，也支持逗号或空格分隔；允许列表为空=全部允许</div></div>'
            . '<div class="field"><label for="pub-access-stream-deny">流访问屏蔽列表（优先）</label><textarea id="pub-access-stream-deny" class="acl-textarea" rows="4" placeholder="每行一个 IP/CIDR，例如：&#10;192.0.2.0/24">' . self::e($streamDeny) . '</textarea><div class="hint">每行一个 IP/CIDR，也支持逗号或空格分隔；deny 优先</div></div>'
            . '<div class="field"><label for="pub-access-admin-allow">管理访问允许列表（每行一个 IP/CIDR，空=全部允许）</label><textarea id="pub-access-admin-allow" class="acl-textarea" rows="4" placeholder="每行一个 IP/CIDR，例如：&#10;10.0.0.0/8">' . self::e($adminAllow) . '</textarea><div class="hint">每行一个 IP/CIDR，也支持逗号或空格分隔；允许列表为空=全部允许</div></div>'
            . '<div class="field"><label for="pub-access-admin-deny">管理访问屏蔽列表（优先）</label><textarea id="pub-access-admin-deny" class="acl-textarea" rows="4" placeholder="每行一个 IP/CIDR，例如：&#10;198.51.100.0/24">' . self::e($adminDeny) . '</textarea><div class="hint">每行一个 IP/CIDR，也支持逗号或空格分隔；deny 优先</div></div>'
            . '</div>'
            . '<div class="config-actions" style="margin-top:8px">'
            . '<button class="btn btn-primary" type="button" data-action="publish-settings-save">保存访问控制与协议</button>'
            . '<span class="hint" id="publish-access-hint">屏蔽优先；允许列表为空=全部允许；本机回环与健康探活始终放行；保存后自动应用</span></div>'
            . '<div class="inline-note" style="margin-top:8px">默认发布静态根 / 例外入口均先应用全局流访问控制，再执行条目自身的 public/intranet/custom 例外策略；管理访问控制作用于 /admin、/api（健康探活除外）与登录入口。</div>'
            . '</div></section>';
        $psStatic = is_array($ps['static'] ?? null) ? $ps['static'] : [];
        $staticNote = '<div class="inline-note" id="pub-static-views" style="margin-top:10px">默认发布静态映射：'
            . (!empty($psStatic['enabled'])
                ? '已启用（' . (int)($psStatic['count'] ?? 0) . ' 个默认频道走静态视图，' . (int)($psStatic['exceptions'] ?? 0)
                    . ' 个例外入口走受管片段；默认访问策略 ' . self::e((string)($psStatic['policy'] ?? 'public')) . '）'
                : '未启用')
            . '</div>';
        // 2026-12-29：服务访问拆为 4 个标签；无 JS 时全部面板仍可读，JS 负责按 hash 切换显示。
        $servicesTabLabels = [
            'entries' => '发布入口',
            'paths' => '缺省路径与存储根',
            'access' => '访问控制与协议',
            'test' => '访问测试',
        ];
        $tabsHtml = '<div class="tabs" id="services-tabs" role="tablist" data-services-tabs data-tab-default="entries">';
        foreach ($servicesTabLabels as $tabKey => $tabLabel) {
            $tabsHtml .= '<a class="tab' . ($tabKey === 'entries' ? ' active' : '') . '" href="#' . $tabKey . '" role="tab"'
                . ' data-services-tab="' . $tabKey . '" aria-controls="svc-panel-' . $tabKey . '"'
                . ' aria-selected="' . ($tabKey === 'entries' ? 'true' : 'false') . '">' . self::e($tabLabel) . '</a>';
        }
        $tabsHtml .= '</div>';

        $entriesPanel = '<div class="tab-panel" id="svc-panel-entries" data-services-panel="entries" role="tabpanel" aria-label="发布入口">'
            . '<div class="page-actions" style="margin-bottom:12px"><button class="btn btn-primary" data-action="publish-new">新建访问入口</button></div>'
            . '<div class="kpi-grid" style="grid-template-columns:repeat(4,minmax(0,1fr))">'
            . '<div class="kpi"><div class="kpi-label">入口</div><div class="kpi-value">' . count($services) . '</div><div class="kpi-foot">HLS / DASH</div></div>'
            . '<div class="kpi green"><div class="kpi-label">已发布</div><div class="kpi-value">' . (int)($data['active'] ?? 0) . '</div><div class="kpi-foot">探针通过</div></div>'
            . '<div class="kpi"><div class="kpi-label">已取消独立端口</div><div class="kpi-value">' . (int)($data['ports'] ?? 0) . '</div><div class="kpi-foot">历史条目需迁移或删除</div></div>'
            . '<div class="kpi gray"><div class="kpi-label">异常</div><div class="kpi-value">' . (int)($data['errors'] ?? 0) . '</div><div class="kpi-foot">探针失败</div></div>'
            . '</div>'
            . '<div class="inline-note">状态来自本机真实探针：HTTP 可访问 + 本地切片新鲜度。规则下发在下一阶段接入。</div>'
            . ($source === 'publish.json'
                ? ''
                : '<div class="inline-note warn" style="margin-top:10px">以下入口由频道输出推导，<b>尚未发布</b>：未发布时 /live 地址会返回 404（这是预期行为，不是故障）。点每行右侧「发布」保存并下发映射，几秒后生效；发布后可再用本页状态确认。</div>')
            . '<section class="card"><div class="card-hd"><div><h3 class="card-title">发布入口</h3><div class="card-sub">输出目录 → frampp 子路径（独立端口已取消）</div></div></div>'
            . '<div class="table-wrap"><table><thead><tr><th>频道/输出</th><th>类型</th><th>模式</th><th>访问 URL</th><th>访问策略</th><th>状态</th><th class="right">操作</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>'
            . '</div>';
        $pathsPanel = '<div class="tab-panel" id="svc-panel-paths" data-services-panel="paths" role="tabpanel" aria-label="缺省路径与存储根">'
            . $settingsCard
            . $staticNote
            . '</div>';
        $accessPanel = '<div class="tab-panel" id="svc-panel-access" data-services-panel="access" role="tabpanel" aria-label="访问控制与协议">'
            . $aclCard
            . '</div>';
        $testPanel = '<div class="tab-panel" id="svc-panel-test" data-services-panel="test" role="tabpanel" aria-label="访问测试">'
            . '<section class="card"><div class="card-hd"><div><h3 class="card-title">访问测试</h3><div class="card-sub">deny 优先 · IPv4/CIDR · 列表支持每行一个，也支持逗号/空格分隔</div></div></div>'
            . '<div class="card-bd"><div class="form-grid">'
            . '<div class="field"><label for="pub-test-ip">客户端 IP</label><input id="pub-test-ip" type="text" placeholder="10.1.2.9"></div>'
            . '<div class="field"><label for="pub-test-policy">策略</label><select id="pub-test-policy"><option value="public">public</option><option value="intranet" selected>intranet</option><option value="custom">custom</option></select></div>'
            . '<div class="field"><label for="pub-test-allow">allow（每行一个 IP/CIDR）</label><textarea id="pub-test-allow" class="acl-textarea" rows="3" placeholder="每行一个 IP/CIDR，例如：&#10;10.0.0.0/8"></textarea></div>'
            . '<div class="field"><label for="pub-test-deny">deny（优先，每行一个 IP/CIDR）</label><textarea id="pub-test-deny" class="acl-textarea" rows="3" placeholder="每行一个 IP/CIDR，例如：&#10;10.1.2.0/24"></textarea></div>'
            . '</div><div class="config-actions"><button class="btn" data-action="publish-test">测试</button>'
            . '<span class="hint" id="pub-test-result">输入 IP 测试是否被允许</span></div></div></section>'
            . '</div>';

        $body = '<div class="page-head">'
            . '<div><h1 class="page-title">服务访问</h1><div class="page-sub">' . count($services) . ' 个入口 · 发布入口 / 缺省路径 / 访问控制与协议 / 访问测试 · 来源 ' . self::e($sourceLabel) . '</div></div>'
            . '</div>'
            . $tabsHtml
            . '<script type="application/json" id="publish-init">' . $init . '</script>'
            . $entriesPanel
            . $pathsPanel
            . $accessPanel
            . $testPanel;

        return self::layout('服务访问', 'services', $body, $ctx + ['crumb' => '服务访问', 'sub' => 'HLS/DASH 发布与访问控制']);
    }

    /**
     * 发布入口探针结果（状态/原因/HTTP/延迟/时间）。
     *
     * @param array<string,mixed> $service
     */
    private static function probeMeta(array $service): string
    {
        $probe = is_array($service['probe'] ?? null) ? $service['probe'] : null;
        if ($probe === null) {
            return '';
        }
        $parts = [(string)($probe['reason'] ?? '')];
        if (!empty($probe['http_status'])) {
            $parts[] = 'HTTP ' . (int)$probe['http_status'];
        }
        if (($probe['latency_ms'] ?? null) !== null) {
            $parts[] = (int)$probe['latency_ms'] . 'ms';
        }
        if (!empty($probe['probed_at'])) {
            $parts[] = date('H:i:s', (int)$probe['probed_at']);
        }
        return '<div class="sub">' . self::e(implode(' · ', array_filter($parts))) . '</div>';
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function detailOverview(array $data): string
    {
        $name = (string)$data['name'];
        $channel = $data['channel'] ?? [];
        $config = $data['config'] ?? [];
        $tasks = $data['tasks'] ?? [];
        $plan = $data['plan'] ?? null;

        $taskRows = '';
        foreach ($tasks as $task) {
            $taskRows .= '<tr>'
                . '<td><span class="name">' . self::e($task['role'] ?? '') . '</span><div class="sub">' . self::e($task['id'] ?? '') . '</div></td>'
                . '<td>' . self::statePill((string)($task['state'] ?? '')) . '</td>'
                . '<td class="num">' . self::e($task['pid'] ?? '—') . '</td>'
                . '<td class="num">' . (int)($task['attempts'] ?? 0) . '</td>'
                . '</tr>';
        }
        if ($taskRows === '') {
            $taskRows = '<tr><td colspan="4"><div class="empty">还没有任务，启动频道后生成</div></td></tr>';
        }

        $planHtml = $plan !== null
            ? '<div class="kv">'
                . '<div class="k">类型</div><div class="v">' . self::e(self::typeLabel((string)($plan['kind'] ?? ''))) . '</div>'
                . '<div class="k">进程</div><div class="v">' . count($plan['processes'] ?? []) . '</div>'
                . '</div>'
            : '<div class="inline-note warn">' . self::e(self::maskSource((string)($data['plan_error'] ?? '无法生成计划'))) . '</div>';

        return '
<div class="stat-row">
  <div class="stat"><div class="stat-k">目标 / 实际</div><div class="stat-v" style="font-size:15px">' . self::e(self::desiredLabel((string)($channel['desired_state'] ?? ''))) . ' / ' . self::e(self::stateLabel((string)($channel['observed_state'] ?? ''))) . '</div></div>
  <div class="stat"><div class="stat-k">输入</div><div class="stat-v">' . count($config['inputs'] ?? []) . '</div></div>
  <div class="stat"><div class="stat-k">输出</div><div class="stat-v">' . count($config['outputs'] ?? []) . '</div></div>
  <div class="stat"><div class="stat-k">任务</div><div class="stat-v">' . count($tasks) . '</div></div>
</div>
<div class="grid-2">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">任务</h3><div class="card-sub">运行状态</div></div></div>
    <div class="table-wrap"><table>
      <thead><tr><th>角色</th><th>状态</th><th class="right">PID</th><th class="right">尝试</th></tr></thead>
      <tbody>' . $taskRows . '</tbody>
    </table></div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">计划</h3><div class="card-sub">保存前预览</div></div><a class="btn btn-sm" href="/channels/' . rawurlencode($name) . '?tab=config">查看配置</a></div>
    <div class="card-bd">' . $planHtml . '</div>
  </section>
</div>
<section class="card" style="margin-top:16px">
  <div class="card-hd"><div><h3 class="card-title">最近事件</h3><div class="card-sub">' . self::e($name) . '</div></div></div>
  <div class="card-bd" style="padding-top:4px">' . self::eventList($data['events'] ?? [], 10) . '</div>
</section>';
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function detailHealth(array $data): string
    {
        $health = $data['health'] ?? [];
        $latest = $health['latest'] ?? null;
        $samples = $health['samples'] ?? [];
        $stall = array_map(static fn (array $row): float => ((int)($row['stall_ms'] ?? 0)) / 1000, $samples);
        $current = is_array($latest) ? (((int)($latest['stall_ms'] ?? 0)) / 1000) . 's' : '—';

        $rows = '';
        foreach (array_slice(array_reverse($samples), 0, 20) as $sample) {
            $rows .= '<tr><td class="num">' . self::e(date('m-d H:i:s', (int)($sample['at'] ?? 0))) . '</td>'
                . '<td class="num">' . ((int)($sample['stall_ms'] ?? 0)) . ' ms</td>'
                . '<td>' . self::statePill((string)($sample['state'] ?? '')) . '</td>'
                . '<td class="right num">' . self::e($sample['bitrate_kbps'] ?? '—') . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="4"><div class="empty">暂无健康采样</div></td></tr>';
        }

        $quality = is_array($data['quality_eval'] ?? null) ? $data['quality_eval'] : null;
        $qSamples = is_array($data['quality_metric_samples'] ?? null) ? $data['quality_metric_samples'] : [];
        $factors = [];
        foreach ($qSamples as $sample) {
            if (isset($sample['factor']) && $sample['factor'] !== null) {
                $factors[] = round((float)$sample['factor'], 2);
            }
        }
        $qualityCard = self::qualityCard($quality, $factors);

        return $qualityCard . '
<div class="grid-2 equal">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">24 小时停滞</h3><div class="card-sub">运行采样</div></div><span class="pill ok">当前 ' . self::e($current) . '</span></div>
    <div class="card-bd">' . self::sparkline($stall, '#dc2626') . '<div class="res-meta">依据播放列表与最新切片时间判断，超过阈值视为异常</div></div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">最近采样</h3><div class="card-sub">' . count($samples) . ' 条（24h）</div></div></div>
    <div class="table-wrap"><table>
      <thead><tr><th>时间</th><th>停滞</th><th>状态</th><th class="right">码率</th></tr></thead>
      <tbody>' . $rows . '</tbody>
    </table></div>
  </section>
</div>';
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function detailQuality(array $data): string
    {
        $quality = $data['quality'] ?? [];
        $latest = $quality['latest'] ?? null;
        $samples = $quality['samples'] ?? [];
        $checks = is_array($latest['checks'] ?? null) ? $latest['checks'] : [];

        $checkRows = '';
        foreach ($checks as $check) {
            $ok = (bool)($check['ok'] ?? false);
            $checkRows .= '<tr><td>' . self::e($check['name'] ?? '') . '</td>'
                . '<td>' . ($ok ? '<span class="pill ok"><span class="dot"></span>通过</span>' : '<span class="pill bad"><span class="dot"></span>异常</span>') . '</td>'
                . '<td class="hint">' . self::e($check['detail'] ?? '') . '</td></tr>';
        }
        if ($checkRows === '') {
            $checkRows = '<tr><td colspan="3"><div class="empty">还没有质量检查结果</div></td></tr>';
        }

        $history = '';
        foreach (array_slice(array_reverse($samples), 0, 20) as $sample) {
            $history .= '<tr><td class="num">' . self::e(date('m-d H:i:s', (int)($sample['at'] ?? 0))) . '</td>'
                . '<td>' . (!empty($sample['ok']) ? '<span class="pill ok">通过</span>' : '<span class="pill bad">异常</span>') . '</td>'
                . '<td class="hint">' . self::e($sample['detail'] ?? '') . '</td></tr>';
        }
        if ($history === '') {
            $history = '<tr><td colspan="3"><div class="empty">暂无历史</div></td></tr>';
        }

        return '
<div class="inline-note">质量检查会读取最新切片，检查流是否存在、时间戳、解码错误与切片完整性；点击右上角“质量检查”可立即执行。</div>
<div class="grid-2 equal">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">最新检查</h3><div class="card-sub">' . self::e((string)($latest['output'] ?? '')) . '</div></div>'
        . (is_array($latest) ? (!empty($latest['ok']) ? '<span class="pill ok">通过</span>' : '<span class="pill bad">异常</span>') : '') . '</div>
    <div class="table-wrap"><table>
      <thead><tr><th>检查</th><th>结果</th><th>详情</th></tr></thead>
      <tbody>' . $checkRows . '</tbody>
    </table></div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">历史</h3><div class="card-sub">最近 20 次</div></div></div>
    <div class="table-wrap"><table>
      <thead><tr><th>时间</th><th>结果</th><th>详情</th></tr></thead>
      <tbody>' . $history . '</tbody>
    </table></div>
  </section>
</div>';
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function detailConfig(array $data, array $ctx = []): string
    {
        $name = (string)$data['name'];
        $config = $data['config'] ?? [];
        $plan = $data['plan'] ?? null;
        $raw = (string)($config['raw'] ?? '');
        $digest = (string)($config['digest'] ?? '');
        $exists = (bool)($config['exists'] ?? false);

        // T4-85：编辑时「配置」tab 顶部固定显示基础字段（快速修改，只作用于基础字段，不重置高级配置）。
        $description = (string)($data['description'] ?? ($config['description'] ?? ''));
        $channelRow = is_array($data['channel'] ?? null) ? $data['channel'] : [];
        $channelId = (string)($channelRow['channel_id'] ?? '');
        $sourceUrl = '';
        foreach ((array)($config['inputs'] ?? []) as $cfgInput) {
            if (is_array($cfgInput) && (string)($cfgInput['url'] ?? '') !== '') {
                $sourceUrl = (string)$cfgInput['url'];
                break;
            }
        }
        $profileName = '';
        foreach ((array)($config['outputs'] ?? []) as $cfgOutput) {
            if (is_array($cfgOutput) && (string)($cfgOutput['profile'] ?? '') !== '') {
                $profileName = (string)$cfgOutput['profile'];
                break;
            }
        }
        $profileOptions = '';
        $seenProfiles = [];
        foreach ((array)($ctx['profiles'] ?? []) as $profileRow) {
            if (!is_array($profileRow) || (string)($profileRow['name'] ?? '') === '') {
                continue;
            }
            $pName = (string)$profileRow['name'];
            $seenProfiles[$pName] = true;
            $profileOptions .= '<option value="' . self::e($pName) . '"' . ($pName === $profileName ? ' selected' : '') . '>' . self::e($pName) . '</option>';
        }
        if ($profileName !== '' && !isset($seenProfiles[$profileName])) {
            $profileOptions .= '<option value="' . self::e($profileName) . '" selected>' . self::e($profileName) . '</option>';
        }
        $quickEdit = '<section class="card" style="margin-bottom:16px" id="basic-edit-card">
  <div class="card-hd"><div><h3 class="card-title">快速修改</h3><div class="card-sub">只改基础字段（描述 / 输入地址 / 编码配置），不重置高级配置</div></div></div>
  <div class="card-bd">
    <form id="basic-edit-form" data-channel="' . self::e($name) . '" data-digest="' . self::e($digest) . '" autocomplete="off">
      <div class="form-grid">
        <div class="field"><label for="basic-name">频道名</label><input id="basic-name" type="text" value="' . self::e($name) . '" readonly></div>
        <div class="field full"><label for="basic-desc">描述</label><input id="basic-desc" type="text" value="' . self::e($description) . '" maxlength="200" placeholder="可选，最多 200 字"></div>
        <div class="field"><label for="basic-channel-id">频道 ID</label><input id="basic-channel-id" type="text" value="' . self::e($channelId) . '" readonly></div>
        <div class="field full"><label for="basic-input-url">输入地址</label><input id="basic-input-url" type="text" value="' . self::e($sourceUrl) . '" placeholder="rtsp://… / http://… / 本地文件路径"></div>
        <div class="field"><label for="basic-profile">编码配置</label><select id="basic-profile">' . $profileOptions . '</select></div>
      </div>
      <div class="config-actions" style="margin-top:12px">
        <button class="btn btn-primary" type="submit" data-action="basic-save" data-channel="' . self::e($name) . '">保存基础修改</button>
        <a class="btn" href="/channels/' . rawurlencode($name) . '/edit">高级配置</a>
        <span class="hint">改地址或编码配置会按规则重启；改描述不重启</span>
      </div>
      <div id="basic-feedback"></div>
    </form>
  </div>
</section>';

        $warnings = '';
        foreach (($plan['warnings'] ?? []) as $warning) {
            $warnings .= '<div class="inline-note warn">' . self::e(self::maskSource(($warning['code'] ?? 'warning') . ': ' . ($warning['message'] ?? json_encode($warning, JSON_UNESCAPED_UNICODE)))) . '</div>';
        }

        $processSummary = '';
        $processDiag = '';
        foreach (($plan['processes'] ?? []) as $index => $process) {
            $role = (string)($process['role'] ?? '');
            $command = is_array($process[ApiKeys::ARGV] ?? null) ? $process[ApiKeys::ARGV] : [];
            $processSummary .= '<span class="chip">' . self::e($role !== '' ? $role : '进程 ' . ($index + 1)) . '</span>';
            $processDiag .= '<div class="source-item"><div class="source-main">'
                . '<div class="source-url">[' . self::e($role) . '] ' . self::e(implode(' ', array_map(static fn ($arg): string => self::maskSource($arg), $command))) . '</div>'
                . '<div class="source-meta">labels: ' . self::e(json_encode($process['labels'] ?? [], JSON_UNESCAPED_UNICODE)) . '</div>'
                . '</div></div>';
        }
        if ($processSummary === '') {
            $processSummary = '<div class="empty">' . self::e(self::maskSource((string)($data['plan_error'] ?? '无法生成计划'))) . '</div>';
        }
        $diagBlock = $processDiag !== ''
            ? '<details class="diag"><summary>诊断信息（进程 argv / labels）</summary><div class="diag-body">' . $processDiag . '</div></details>'
            : '';

        return $quickEdit . '
<div class="inline-note">
  <div style="flex:1">保存前会校验配置并预览转码计划；若配置已被他人修改，会提示冲突。</div>
</div>
' . $warnings . '
<div class="grid-2">
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">配置</h3><div class="card-sub">频道配置</div></div></div>
    <div class="card-bd">
      <form id="config-form" data-channel="' . self::e($name) . '" data-digest="' . self::e($digest) . '">
        <details class="diag"><summary>高级模式：原始配置</summary><div class="diag-body">
          <textarea id="config-raw" name="raw" spellcheck="false" rows="24">' . self::e($raw) . '</textarea>
        </div></details>
        <div class="config-actions">
          <button class="btn" type="button" data-action="validate-config" data-channel="' . self::e($name) . '">预检</button>
          <button class="btn btn-primary" type="button" data-action="config-save" data-channel="' . self::e($name) . '">保存并校验</button>
          <span class="hint">' . ($exists ? '已存在' : '新建') . ' · Ctrl/Cmd + S 保存</span>
        </div>
        <div id="config-feedback"></div>
      </form>
    </div>
  </section>
  <section class="card">
    <div class="card-hd"><div><h3 class="card-title">计划预览</h3><div class="card-sub">保存前预览</div></div>'
        . ($plan !== null ? '<span class="pill info">' . self::e(self::typeLabel((string)($plan['kind'] ?? ''))) . ' · ' . count($plan['processes'] ?? []) . ' 个进程</span>' : '')
        . '</div>
    <div class="card-bd"><div class="chips">' . $processSummary . '</div>' . $diagBlock . '</div>
  </section>
</div>';
    }

    /**
     * 输入源：数据来自 tvlist inputs；探测字段尚未落地，明确标注「—」，不伪造。
     *
     * @param array<string,mixed> $data
     */
    private static function detailSources(array $data): string
    {
        $sources = $data['sources'] ?? [];
        $rows = '';
        foreach ($sources as $source) {
            $rows .= '<div class="source-item">'
                . '<span class="pill ' . ($source['state'] === 'HEALTHY' ? 'ok' : 'idle') . '"><span class="dot"></span>' . self::e($source['state']) . '</span>'
                . '<div class="source-main">'
                . '<div class="source-url" title="' . self::e(self::maskSource($source['url'])) . '">' . self::e(self::maskSource($source['url'])) . '</div>'
                . '<div class="source-meta">' . self::e($source['id'] . ' · ' . $source['role'] . ' · 优先级 ' . $source['priority'] . ' · ' . $source['proto']) . '</div>'
                . '<div class="source-meta">探测 ' . self::e($source['probe']) . ' · 耗时 ' . self::e($source['probe_ms'] === null ? '—' : $source['probe_ms'] . 'ms') . ' · 失败 ' . (int)$source['failures'] . ' 次</div>'
                . '</div></div>';
        }
        if ($rows === '') {
            $rows = '<div class="empty">该频道没有配置输入源</div>';
        }
        return '<section class="card"><div class="card-hd"><div><h3 class="card-title">源池</h3><div class="card-sub">按配置顺序 · 主源优先</div></div>'
            . '<span class="pill info">' . count($sources) . ' 个源</span></div>'
            . '<div class="card-bd">' . $rows . '</div></section>';
    }

    /**
     * 转码：展示 plan 的进程/输出与合并单元，数据来自真实 dry-run。
     *
     * @param array<string,mixed> $data
     */
    private static function detailTranscode(array $data): string
    {
        $plan = is_array($data['plan'] ?? null) ? $data['plan'] : null;
        $processes = is_array($plan['processes'] ?? null) ? $plan['processes'] : [];
        $meta = is_array($plan['meta'] ?? null) ? $plan['meta'] : [];
        $units = is_array($meta['merge_units'] ?? null) ? $meta['merge_units'] : [];
        $rows = '';
        $diag = '';
        foreach ($processes as $index => $process) {
            $role = (string)($process['role'] ?? '');
            $command = is_array($process[ApiKeys::ARGV] ?? null) ? $process[ApiKeys::ARGV] : [];
            $rows .= '<div class="source-item"><div class="source-main">'
                . '<div style="font-weight:700;font-size:12.5px">U' . ($index + 1) . ' · ' . self::e($role) . '</div>'
                . '<div class="source-meta">转码进程</div>'
                . '</div></div>';
            $diag .= '<div class="source-item"><div class="source-main">'
                . '<div class="source-url">[' . self::e($role) . '] ' . self::e(implode(' ', array_map(static fn ($arg): string => self::maskSource($arg), $command))) . '</div>'
                . '<div class="source-meta">labels: ' . self::e(json_encode($process['labels'] ?? [], JSON_UNESCAPED_UNICODE)) . '</div>'
                . '</div></div>';
        }
        if ($rows === '') {
            $rows = '<div class="empty">' . self::e(self::maskSource((string)($data['plan_error'] ?? '无法生成计划'))) . '</div>';
        }
        $diagBlock = $diag !== ''
            ? '<span id="plan-diag"></span><details class="diag"><summary>诊断信息 · 当前计划指令（下一步启动使用，不是已运行的指令）</summary>'
                . '<div class="diag-body"><div class="inline-note" style="margin-bottom:8px">当前计划指令：下一步启动使用，不是已运行的指令；与「运行输出」中本次运行的指令区分。</div>'
                . $diag . '</div></details>'
            : '';
        $unitRows = '';
        foreach ($units as $unit) {
            $unitRows .= '<tr><td>' . self::e($unit['profile'] ?? '—') . '</td>'
                . '<td class="num">' . (int)($unit['outputs'] ?? 0) . '</td></tr>';
        }
        $unitTable = $unitRows !== ''
            ? '<section class="card"><div class="card-hd"><h3 class="card-title">合并单元</h3></div><div class="table-wrap"><table>'
                . '<thead><tr><th>参数</th><th class="right">输出数</th></tr></thead><tbody>' . $unitRows . '</tbody></table></div></section>'
            : '';
        return '<div class="stat-row">'
            . '<div class="stat"><div class="stat-k">进程</div><div class="stat-v">' . count($processes) . '</div></div>'
            . '<div class="stat"><div class="stat-k">合并单元</div><div class="stat-v">' . count($units) . '</div></div>'
            . '<div class="stat"><div class="stat-k">输出</div><div class="stat-v">' . count(is_array($data['outputs'] ?? null) ? $data['outputs'] : []) . '</div></div>'
            . '<div class="stat"><div class="stat-k">类型</div><div class="stat-v" style="font-size:15px">' . self::e(self::typeLabel((string)($plan['kind'] ?? '—'))) . '</div></div>'
            . '</div>'
            . '<div class="inline-note">相同编码参数的多路输出会合并为一个转码单元：只编码一次，通过多输出/tee 分发。</div>'
            . '<section class="card"><div class="card-hd"><h3 class="card-title">转码单元</h3></div><div class="card-bd">' . $rows . $diagBlock . '</div></section>'
            . ($unitTable !== '' ? '<div style="margin-top:16px">' . $unitTable . '</div>' : '');
    }

    /**
     * 输出：来自 tvlist outputs。
     *
     * @param array<string,mixed> $data
     */
    private static function detailOutputs(array $data): string
    {
        $outputs = $data['outputs'] ?? [];
        $cards = '';
        foreach ($outputs as $output) {
            $cards .= '<div class="output">'
                . '<div class="output-top"><span class="output-name">' . self::e($output['name'] ?? '') . '</span>'
                . '<span class="pill idle"><span class="dot"></span>' . self::e($output['type'] ?? '') . '</span></div>'
                . '<div class="output-target">' . self::e($output['target'] ?? '') . '</div>'
                . '<div class="output-meta"><span>' . self::e($output['role'] ?? '') . '</span>'
                . '<span>' . self::e($output['profile'] ?? '') . '</span></div></div>';
        }
        if ($cards === '') {
            $cards = '<div class="empty">该频道没有配置输出</div>';
        }
        return '<div class="output-grid">' . $cards . '</div>';
    }

    private static function logLevelLabel(string $level): string
    {
        return match (strtolower($level)) {
            'inherit' => '继承全局',
            'error' => '错误',
            'warning' => '警告',
            'info' => '信息',
            'verbose' => '详细',
            'debug' => '调试',
            'trace' => '跟踪（最高程度）',
            default => $level !== '' ? $level : '—',
        };
    }

    private static function runStateLabel(string $state): string
    {
        return match (strtoupper($state)) {
            'RUNNING' => '运行中',
            'EXITED' => '已退出',
            'STOPPED' => '已停止',
            'BACKOFF' => '等待重试',
            'QUARANTINED' => '已暂停',
            'DEGRADED' => '输出异常',
            'FAILED' => '启动失败',
            default => self::stateLabel($state),
        };
    }

    private static function logFullLabel(mixed $full): string
    {
        if ($full === true) {
            return '完整记录（原始全量）';
        }
        if ($full === false) {
            return '普通记录（不保证完整）';
        }
        return '未记录';
    }

    private static function runTime(?int $at): string
    {
        return $at !== null && $at > 0 ? date('m-d H:i:s', $at) : '—';
    }

    private static function runEventLabel(string $kind): string
    {
        return match ($kind) {
            'task.started' => '任务已启动',
            'task.stopped' => '任务已停止',
            'task.exited' => '进程已退出',
            'task.backoff' => '进入退避重试',
            'task.quarantined' => '连续失败已隔离',
            'task.spawn_failed' => '启动失败',
            'task.start_blocked' => '启动被阻止',
            'task.restart' => '触发重启',
            'task.recovered' => '任务恢复',
            'task.batch.done' => '批处理完成',
            'task.batch.refresh' => '批处理重新排队',
            'incident.captured' => '已记录故障快照',
            'incident.skipped' => '未生成故障快照',
            'quality.failed' => '质量检查未通过',
            'stream.stalled' => '输出停滞',
            'source.switch' => '已切换输入源',
            'source.exhausted' => '全部输入源不可用',
            default => '系统事件',
        };
    }

    private static function copyBtn(string $value, string $label = '复制'): string
    {
        if ($value === '') {
            return '';
        }
        return '<button class="btn btn-sm" type="button" data-action="copy-text" data-copy="' . self::e($value) . '">' . self::e($label) . '</button>';
    }

    /**
     * T4-78：E4 最近一次异常退出摘要 + 原因面板（「运行输出」与「日志」顶部；正常停止不出现）。
     *
     * @param array<string,mixed> $data
     */
    private static function exitSummaryCard(array $data): string
    {
        $exit = is_array($data['exit_summary'] ?? null) ? $data['exit_summary'] : [];
        $summary = is_array($exit['summary'] ?? null) ? $exit['summary'] : null;
        if ($summary === null) {
            return '';
        }
        $name = (string)($data['name'] ?? '');
        $open = !empty($data['reason_open']);
        $signal = $summary['exit_signal'] ?? null;
        $code = $summary['exit_code'] ?? null;
        $signalInt = $signal !== null ? (int)$signal : null;
        $codeInt = $code !== null ? (int)$code : null;
        $exitText = $signalInt !== null
            ? '信号 ' . $signalInt
            : ($codeInt !== null ? '退出码 ' . $codeInt : '无退出码记录');
        $at = (int)($summary['ended_at'] ?? $summary['started_at'] ?? 0);
        $reasonText = trim((string)($summary['reason_text'] ?? ''));
        if ($reasonText === '') {
            $reasonText = '无具体原因记录';
        }
        $taskState = strtoupper((string)($summary['task_state'] ?? ''));
        $attempts = (int)($summary['attempts'] ?? 0);
        $next = $summary['next_attempt_at'] ?? null;
        $quarantined = !empty($summary['quarantined']) || $taskState === 'QUARANTINED';
        if ($quarantined) {
            $stateText = '隔离中';
        } elseif ($taskState === 'BACKOFF') {
            $stateText = '退避第 ' . max(1, $attempts) . ' 次'
                . ($next !== null ? '，下次重试 ' . date('m-d H:i:s', (int)$next) : '');
        } elseif ($taskState === 'RUNNING') {
            $stateText = '已自动重启运行中';
        } elseif ($taskState !== '') {
            $stateText = self::stateLabel($taskState);
        } else {
            $stateText = '—';
        }
        $headline = '<div class="inline-note warn" style="align-items:center;flex-wrap:wrap">'
            . '<div style="flex:1"><b>异常退出摘要</b> · ' . self::e(self::runTime($at > 0 ? $at : null))
            . ' · ' . self::e($exitText) . ' · ' . self::e($reasonText)
            . ' · <span>' . self::e($stateText) . '</span></div></div>';
        $kv = '<div class="kv">'
            . '<div class="k">原因说明</div><div class="v">' . self::e($reasonText) . '</div>'
            . '<div class="k">原因码</div><div class="v mono">' . self::e((string)($summary['exit_reason'] ?? '—')) . '</div>'
            . '<div class="k">退出码 / 信号</div><div class="v">'
            . self::e(($codeInt !== null ? (string)$codeInt : '—') . ' / ' . ($signalInt !== null ? (string)$signalInt : '—')) . '</div>'
            . '<div class="k">当前状态</div><div class="v">' . self::e($stateText) . '</div>'
            . '<div class="k">尝试次数</div><div class="v">' . $attempts . '</div>'
            . '<div class="k">下次重试</div><div class="v">' . self::e($next !== null ? date('m-d H:i:s', (int)$next) : '—') . '</div>'
            . '<div class="k">是否隔离</div><div class="v">' . ($quarantined ? '是' : '否') . '</div>'
            . '<div class="k">指令记录</div><div class="v">' . (!empty($summary['argv_recorded']) ? '已记录' : '未记录') . '</div>'
            . '<div class="k">日志可用</div><div class="v">' . (!empty($summary['log_available']) ? '可用' : '不可用') . '</div>'
            . '</div>';
        $events = is_array($summary['events'] ?? null) ? $summary['events'] : [];
        $evRows = '';
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $detail = trim((string)($event['detail'] ?? ''));
            if ($detail !== '' && (str_starts_with($detail, '{') || stripos($detail, 'digest') !== false)) {
                $detail = '';
            }
            $reason = trim((string)($event['reason'] ?? ''));
            $evRows .= '<tr><td class="mono">' . self::e(self::runTime(isset($event['at']) ? (int)$event['at'] : null)) . '</td>'
                . '<td>' . self::e(self::runEventLabel((string)($event['kind'] ?? ''))) . '</td>'
                . '<td>' . self::e($reason !== '' ? $reason : '—') . '</td>'
                . '<td>' . self::e($detail !== '' ? $detail : '—') . '</td></tr>';
        }
        $eventsHtml = $evRows !== ''
            ? '<div style="margin-top:10px"><div class="card-sub" style="margin-bottom:6px">最近相关事件</div>'
                . '<div class="table-wrap"><table><thead><tr><th>时间</th><th>事件</th><th>原因</th><th>说明</th></tr></thead>'
                . '<tbody>' . $evRows . '</tbody></table></div></div>'
            : '<div class="hint" style="margin-top:10px">暂无相关事件</div>';
        $incident = is_array($summary['incident'] ?? null) ? $summary['incident'] : null;
        if ($incident !== null) {
            $incidentHtml = '<details class="diag"><summary>查看日志首尾快照</summary><div class="diag-body">'
                . '<div class="log-box">' . self::e((string)($incident['head'] ?? '')) . '</div>'
                . '<div class="log-box" style="margin-top:8px">' . self::e((string)($incident['tail'] ?? '')) . '</div>'
                . '<div class="row-actions"><a class="btn btn-sm" href="/api/v1/incidents/' . (int)($incident['id'] ?? 0) . '/download">下载快照日志</a></div>'
                . '</div></details>';
        } else {
            $incidentHtml = '<div class="hint" style="margin-top:8px">无故障快照</div>';
        }
        $runId = (string)($summary['run_id'] ?? '');
        $target = '/channels/' . rawurlencode($name) . '?tab=outputruns'
            . ($runId !== '' ? '&run_id=' . rawurlencode($runId) : '');
        $actions = '<div class="config-actions" style="margin-top:10px">'
            . '<button class="btn btn-sm btn-primary" type="button" data-action="retry" data-channel="' . self::e($name) . '">重试</button>'
            . '<a class="btn btn-sm" href="' . self::e($target . '#run-output-command') . '">查看本次指令</a>'
            . '<a class="btn btn-sm" href="' . self::e($target . '#run-output-log') . '">查看完整输出</a>'
            . '</div>';
        return '<section class="card" id="exit-summary-card" style="margin-bottom:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">异常退出</h3>'
            . '<div class="card-sub">最近一次异常退出摘要；正常计划内停止不显示</div></div>'
            . '<span class="pill bad">异常</span></div>'
            . '<div class="card-bd">' . $headline
            . '<details class="diag" id="exit-summary"' . ($open ? ' open' : '') . '>'
            . '<summary>查看原因</summary><div class="diag-body">' . $kv . $eventsHtml . $incidentHtml . $actions . '</div></details>'
            . '</div></section>';
    }

    /**
     * T4-78：高级模式频道详情「运行输出」tab（简单模式经「高级信息」进入）。
     * 该视图是技术诊断例外：可显示实际完整指令、原始日志与服务器日志文件位置。
     *
     * @param array<string,mixed> $data
     */
    private static function detailOutputRuns(array $data): string
    {
        $name = (string)($data['name'] ?? '');
        $ro = is_array($data['run_output'] ?? null) ? $data['run_output'] : [];
        $runs = is_array($ro['runs'] ?? null) ? $ro['runs'] : (is_array($data['runs'] ?? null) ? $data['runs'] : []);
        $selectedId = (string)($ro['selected_run_id'] ?? '');
        $run = is_array($ro['run'] ?? null) ? $ro['run'] : null;

        $html = self::exitSummaryCard($data);
        $html .= self::runOutputSettingsCard(is_array($ro['settings'] ?? null) ? $ro['settings'] : [], $name);

        $rows = '';
        foreach ($runs as $r) {
            if (!is_array($r)) {
                continue;
            }
            $rid = (string)($r['id'] ?? '');
            $taskId = (string)($r['task_id'] ?? '');
            $role = str_contains($taskId, ':') ? substr($taskId, strpos($taskId, ':') + 1) : $taskId;
            $state = (string)($r['state'] ?? '');
            $stKey = strtoupper($state);
            $pillCls = $stKey === 'RUNNING' ? 'ok' : (in_array($stKey, ['EXITED', 'STOPPED'], true) ? 'idle' : 'warn');
            $code = $r['exit_code'] ?? null;
            $signal = $r['exit_signal'] ?? null;
            $exitText = $code !== null ? '退出码 ' . (int)$code : ($signal !== null ? '信号 ' . (int)$signal : '—');
            $level = (string)($r['log_level'] ?? '');
            $full = $r['log_full'] ?? null;
            $fullText = $full === true ? '完整' : ($full === false ? '普通' : '未记录');
            $levelText = $level !== '' ? self::logLevelLabel($level) : '—';
            $selected = $rid !== '' && $rid === $selectedId;
            $viewLink = '<a class="btn btn-sm' . ($selected ? ' active' : '') . '" href="'
                . self::e('/channels/' . rawurlencode($name) . '?tab=outputruns&run_id=' . rawurlencode($rid)) . '">'
                . ($selected ? '当前查看' : '查看') . '</a>';
            $rows .= '<tr>'
                . '<td><span class="name mono">' . self::e($rid) . '</span>' . ($selected ? ' <span class="pill ok">当前</span>' : '') . '</td>'
                . '<td class="num">' . (int)($r['attempt'] ?? 0) . '</td>'
                . '<td>' . self::e($role) . '</td>'
                . '<td><span class="pill ' . $pillCls . '">' . self::e(self::runStateLabel($state)) . '</span></td>'
                . '<td class="num">' . self::e(self::runTime(isset($r['started_at']) ? (int)$r['started_at'] : null)) . '</td>'
                . '<td class="num">' . self::e(self::runTime(isset($r['ended_at']) ? (int)$r['ended_at'] : null)) . '</td>'
                . '<td class="num">' . self::e($exitText) . '</td>'
                . '<td>' . self::e($levelText . ' · ' . $fullText) . '</td>'
                . '<td class="right">' . $viewLink . '</td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="9"><div class="empty">暂无运行记录。启动频道后可查看最近运行。</div></td></tr>';
        }
        $html .= '<section class="card" style="margin-bottom:16px"><div class="card-hd"><div><h3 class="card-title">运行列表</h3>'
            . '<div class="card-sub">最近运行（最新在前）；默认选中最近一次，可切换历史运行</div></div>'
            . '<a class="btn btn-sm" href="' . self::e('/channels/' . rawurlencode($name) . '?tab=outputruns') . '">刷新列表</a></div>'
            . '<div class="table-wrap"><table><thead><tr><th>运行</th><th class="right">attempt</th><th>角色</th><th>状态</th>'
            . '<th>开始</th><th>结束</th><th class="right">退出</th><th>级别 · 完整记录</th><th class="right">操作</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div></section>';

        if ($run === null) {
            $html .= '<section class="card"><div class="card-hd"><div><h3 class="card-title">本次运行的完整指令</h3></div></div>'
                . '<div class="card-bd"><div class="empty">暂无可查看的运行记录。</div></div></section>';
            return $html;
        }
        return $html . self::runOutputCommandCard($run, $name) . self::runOutputLogCard($run, $name);
    }

    /**
     * @param array<string,mixed> $settings
     */
    private static function runOutputSettingsCard(array $settings, string $name): string
    {
        $channelLevel = (string)($settings['channel_level'] ?? 'inherit');
        if (!in_array($channelLevel, ['inherit', 'error', 'warning', 'info', 'verbose', 'debug', 'trace'], true)) {
            $channelLevel = 'inherit';
        }
        $channelFull = (string)($settings['channel_full'] ?? 'inherit');
        if (!in_array($channelFull, ['inherit', 'true', 'false'], true)) {
            $channelFull = 'inherit';
        }
        $globalLevel = (string)($settings['global_level'] ?? \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL);
        if (!in_array($globalLevel, \Streaming\Contract\RuntimeContext::FFMPEG_LOG_LEVELS, true)) {
            $globalLevel = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_LEVEL;
        }
        $globalFull = $settings['global_full'] ?? \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        if (!is_bool($globalFull)) {
            $globalFull = \Streaming\Contract\RuntimeContext::DEFAULT_FFMPEG_LOG_FULL;
        }
        $levels = [
            'inherit' => '继承全局',
            'error' => '错误',
            'warning' => '警告',
            'info' => '信息',
            'verbose' => '详细',
            'debug' => '调试',
            'trace' => '跟踪（最高程度）',
        ];
        $levelOptions = '';
        foreach ($levels as $value => $label) {
            $levelOptions .= '<option value="' . self::e($value) . '"' . ($channelLevel === $value ? ' selected' : '') . '>'
                . self::e($label) . '</option>';
        }
        $fulls = [
            'inherit' => '继承全局',
            'true' => '开（原始全量保存）',
            'false' => '关（普通实例日志，不保证完整）',
        ];
        $fullOptions = '';
        foreach ($fulls as $value => $label) {
            $fullOptions .= '<option value="' . self::e($value) . '"' . ($channelFull === $value ? ' selected' : '') . '>'
                . self::e($label) . '</option>';
        }
        return '<section class="card" id="run-output-settings" data-channel="' . self::e($name) . '" style="margin-bottom:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">输出记录设置</h3>'
            . '<div class="card-sub">本频道覆盖全局；保存后配置变化会触发频道滚动重启，下次运行生效</div></div></div>'
            . '<div class="card-bd"><div class="form-grid">'
            . '<div class="field"><label for="run-output-level">日志级别</label>'
            . '<select id="run-output-level" data-run-output="level">' . $levelOptions . '</select>'
            . '<div class="hint">错误 / 警告 / 信息 / 详细 / 调试 / 跟踪（最高程度）；级别越详细日志增长越快。'
            . '「保存完整输出」为开时，错误/警告会自动提升为信息（保证下载到标准完整输出）；关闭完整输出才按原级别记录。</div></div>'
            . '<div class="field"><label for="run-output-full">保存完整输出</label>'
            . '<select id="run-output-full" data-run-output="full">' . $fullOptions . '</select>'
            . '<div class="hint">开：每次运行的原始输出全量保存，不截断不抽样；关：普通实例日志。</div></div>'
            . '</div>'
            . '<div class="inline-note" style="margin-top:12px">继承全局时使用系统设置：当前日志级别为“'
            . self::e(self::logLevelLabel($globalLevel)) . '”，保存完整输出为“' . ($globalFull ? '开' : '关') . '”。'
            . '保存后频道会滚动重启，下次运行生效；跟踪级别输出量很大，请留意每频道日志上限与保留天数。</div>'
            . '<div class="config-actions">'
            . '<button class="btn btn-primary" type="button" data-action="run-output-save" data-channel="' . self::e($name) . '">保存记录设置</button>'
            . '<button class="btn" type="button" data-action="run-output-max" data-channel="' . self::e($name) . '" title="保存完整输出=开 + 日志级别=跟踪（最高程度）">最大程度记录</button>'
            . '<span class="hint">恢复继承全局：两项都选“继承全局”后保存。</span>'
            . '</div><div id="run-output-settings-hint"></div>'
            . '</div></section>';
    }

    /**
     * @param array<string,mixed> $run
     */
    private static function runOutputCommandCard(array $run, string $name): string
    {
        $runId = (string)($run['id'] ?? '');
        $taskId = (string)($run['task_id'] ?? '');
        $role = (string)($run['role'] ?? '');
        if ($role === '') {
            $role = str_contains($taskId, ':') ? substr($taskId, strpos($taskId, ':') + 1) : $taskId;
        }
        $attempt = (int)($run['attempt'] ?? 0);
        $started = self::runTime(isset($run['started_at']) ? (int)$run['started_at'] : null);
        $endedRaw = $run['ended_at'] ?? null;
        $ended = $endedRaw !== null ? self::runTime((int)$endedRaw) : '—';
        $argvRecorded = !empty($run['argv_recorded']);
        $command = (string)($run['command'] ?? '');
        $cmdPath = (string)($run['cmd_path'] ?? '');
        $sub = '运行 ' . $runId . ' · attempt ' . $attempt . ' · 角色 ' . $role . ' · 开始 ' . $started . ' · 结束 ' . $ended . ' · 凭据已隐藏 · 只读';
        $body = '';
        if ($argvRecorded) {
            $body .= '<pre class="log-box" id="run-output-command" style="max-height:220px">' . self::e($command) . '</pre>';
            $body .= '<div class="config-actions" style="margin-top:8px">'
                . self::copyBtn($command, '复制指令')
                . ($cmdPath !== ''
                    ? '<span class="hint">命令文本文件：<code class="mono">' . self::e($cmdPath) . '</code></span>' . self::copyBtn($cmdPath, '复制路径')
                    : '<span class="hint">命令文本文件不可用（可能已随日志清理）</span>')
                . '<span class="hint">凭据已隐藏；复制内容仅为当前显示文本。</span></div>';
        } else {
            $body .= '<div class="inline-note warn">该次运行未记录完整指令（历史运行或升级前数据）。</div>'
                . '<div class="config-actions">'
                . '<a class="btn btn-sm" href="' . self::e('/channels/' . rawurlencode($name) . '?tab=transcode#plan-diag') . '">查看当前计划指令</a>'
                . '<span class="hint">当前计划指令为下一步启动使用，不是该次运行的指令。</span></div>';
        }
        return '<section class="card" id="run-output-command-card" style="margin-bottom:16px">'
            . '<div class="card-hd"><div><h3 class="card-title">本次运行的完整指令</h3><div class="card-sub">' . self::e($sub) . '</div></div></div>'
            . '<div class="card-bd">' . $body . '</div></section>';
    }

    /**
     * @param array<string,mixed> $run
     */
    private static function runOutputLogCard(array $run, string $name): string
    {
        $runId = (string)($run['id'] ?? '');
        $state = (string)($run['state'] ?? '');
        $level = (string)($run['log_level'] ?? '');
        $full = $run['log_full'] ?? null;
        $logAvailable = !empty($run['log_available']);
        $logBytes = (int)($run['log_bytes'] ?? 0);
        $logLines = $run['log_lines'] ?? null;
        $logPath = (string)($run['log_path'] ?? '');
        $cmdPath = (string)($run['cmd_path'] ?? '');
        $running = strtoupper($state) === 'RUNNING';
        $started = self::runTime(isset($run['started_at']) ? (int)$run['started_at'] : null);
        $ended = $running ? '运行中' : self::runTime(isset($run['ended_at']) ? (int)$run['ended_at'] : null);
        $meta = '<div class="kv">'
            . '<div class="k">运行状态</div><div class="v">' . self::e(self::runStateLabel($state))
            . ($running ? '（日志持续写入，可点刷新查看新增）' : '') . '</div>'
            . '<div class="k">本次日志级别</div><div class="v">' . self::e($level !== '' ? self::logLevelLabel($level) : '—') . '</div>'
            . '<div class="k">是否完整记录</div><div class="v">' . self::e(self::logFullLabel($full)) . '</div>'
            . '<div class="k">总大小 / 行数</div><div class="v">' . self::e(self::formatBytes($logBytes)) . ' / '
            . ($logLines !== null ? (int)$logLines . ' 行' : '—') . '</div>'
            . '<div class="k">时间范围</div><div class="v">' . self::e($started . ' ~ ' . $ended) . '</div>'
            . '<div class="k">日志文件位置</div><div class="v mono">' . ($logPath !== '' ? self::e($logPath) : '—') . '</div>'
            . '<div class="k">命令文本位置</div><div class="v mono">' . ($cmdPath !== '' ? self::e($cmdPath) : '—') . '</div>'
            . '</div>';
        $pathActions = '<div class="config-actions" style="margin-top:8px">'
            . self::copyBtn($logPath, '复制日志路径')
            . self::copyBtn($cmdPath, '复制命令文本路径')
            . '<span class="hint">日志文件位置仅在「运行输出」诊断视图显示</span></div>';
        $fullNote = '';
        if ($full === false) {
            $fullNote = '<div class="inline-note warn">本次未开启完整记录：普通实例日志允许裁剪，不保证完整。</div>';
        } elseif ($full === null) {
            $fullNote = '<div class="inline-note">该次运行未记录是否开启完整输出。</div>';
        }
        $viewer = '';
        if (!$logAvailable) {
            $viewer = '<div class="empty">日志文件不可用（已按保留策略清理或尚未生成）。</div>';
        } else {
            $viewer = '<div class="config-actions">'
                . '<button class="btn btn-sm" type="button" data-action="run-output-log-head">跳到首部</button>'
                . '<button class="btn btn-sm" type="button" data-action="run-output-log-more">加载更多</button>'
                . '<button class="btn btn-sm" type="button" data-action="run-output-log-tail">跳到尾部</button>'
                . '<button class="btn btn-sm" type="button" data-action="run-output-log-refresh">刷新</button>'
                . '<a class="btn btn-sm" href="' . self::e('/api/v1/channels/' . rawurlencode($name) . '/runs/' . rawurlencode($runId) . '/log?download=1') . '">下载完整输出</a>'
                . '<span class="hint" id="run-output-log-hint">正在加载完整输出…</span></div>'
                . '<div id="run-output-log" data-channel="' . self::e($name) . '" data-run-id="' . self::e($runId) . '" data-log-available="1"'
                . ' data-total-bytes="' . $logBytes . '" data-log-full="' . ($full === true ? '1' : ($full === false ? '0' : '')) . '">'
                . '<div class="log-box" id="run-output-log-content" style="max-height:520px;min-height:80px"></div></div>';
            if ($logBytes === 0) {
                $viewer .= '<div class="inline-note" style="margin-top:8px">当前日志为空（运行刚开始或尚未产生输出）。</div>';
            }
        }
        return '<section class="card" id="run-output-log-card">'
            . '<div class="card-hd"><div><h3 class="card-title">完整输出</h3>'
            . '<div class="card-sub">凭据已隐藏 · 只读 · 按字节分块加载；下载为脱敏全文</div></div></div>'
            . '<div class="card-bd">' . $meta . $pathActions . $fullNote . $viewer . '</div></section>';
    }

    /**
     * 运行实例：来自 task_runs 真实记录。
     *
     * @param array<string,mixed> $data
     */
    private static function detailRuns(array $data): string
    {
        $runs = $data['runs'] ?? [];
        $name = (string)($data['name'] ?? '');
        $rows = '';
        foreach ($runs as $run) {
            $runId = (string)($run['id'] ?? '');
            $outHref = '/channels/' . rawurlencode($name) . '?tab=outputruns&run_id=' . rawurlencode($runId);
            $exitText = ($run['exit_code'] ?? '-') . '/' . ($run['exit_signal'] ?? '-');
            $hasExit = ($run['exit_code'] ?? null) !== null || ($run['exit_signal'] ?? null) !== null;
            $exitCell = $hasExit
                ? '<a href="' . self::e($outHref . '&reason=1#exit-summary') . '" title="查看退出原因">' . self::e($exitText) . '</a>'
                : self::e($exitText);
            $rows .= '<tr>'
                . '<td><span class="name">' . self::e($runId) . '</span></td>'
                . '<td class="num">' . (int)($run['attempt'] ?? 0) . '</td>'
                . '<td>' . self::statePill((string)($run['state'] ?? '')) . '</td>'
                . '<td class="num">' . self::e(($run['pid'] ?? '-') . ' / ' . ($run['pgid'] ?? '-')) . '</td>'
                . '<td class="num">' . self::e(isset($run['started_at']) ? date('m-d H:i:s', (int)$run['started_at']) : '—') . '</td>'
                . '<td class="num">' . self::e(!empty($run['ended_at']) ? date('m-d H:i:s', (int)$run['ended_at']) : '—') . '</td>'
                . '<td class="num">' . $exitCell . '</td>'
                . '<td class="right"><a class="btn btn-sm" href="' . self::e($outHref) . '">指令</a></td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="8"><div class="empty">还没有运行实例，启动频道后生成</div></td></tr>';
        }
        return '<section class="card"><div class="card-hd"><div><h3 class="card-title">运行实例</h3><div class="card-sub">task_runs · 最新在前 · 每行「指令」打开运行输出</div></div></div>'
            . '<div class="table-wrap"><table><thead><tr><th>run_id</th><th class="right">attempt</th><th>状态</th>'
            . '<th class="right">PID / PGID</th><th>开始</th><th>结束</th><th>退出</th><th class="right">操作</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
    }

    /**
     * 日志：从实例日志文件读取尾部，按文件分块展示。
     *
     * @param array<string,mixed> $data
     */
    private static function detailLogs(array $data): string
    {
        $logs = $data['logs'] ?? [];
        $name = (string)($data['name'] ?? '');
        $runLogMap = is_array($data['run_log_map'] ?? null) ? $data['run_log_map'] : [];
        $blocks = '';
        foreach ($logs as $log) {
            $lines = is_array($log['lines'] ?? null) ? $log['lines'] : [];
            $text = implode("\n", array_map('strval', $lines));
            $fileName = (string)($log['file'] ?? '');
            $runId = (string)($runLogMap[$fileName] ?? '');
            $fullHref = '/channels/' . rawurlencode($name) . '?tab=outputruns'
                . ($runId !== '' ? '&run_id=' . rawurlencode($runId) : '') . '#run-output-log';
            $blocks .= '<div class="card-hd"><div><h3 class="card-title">' . self::e($fileName) . '</h3>'
                . '<div class="card-sub">最近 ' . count($lines) . ' 行</div></div>'
                . '<a class="btn btn-sm" href="' . self::e($fullHref) . '">完整输出</a></div>'
                . '<div class="card-bd"><div class="log-box">' . self::e($text) . '</div></div>';
        }
        if ($blocks === '') {
            $blocks = '<div class="empty">暂无实例日志。启动频道并产生运行实例后可查看。</div>';
        }
        // T4-29：故障快照（首 50 行 + 末 200 行，可展开、可下载完整日志）。
        $incidents = is_array($data['incidents'] ?? null) ? $data['incidents'] : [];
        $incidentBlocks = '';
        foreach ($incidents as $incident) {
            $reason = (string)($incident['reason'] ?? '');
            $label = $reason === 'quality.critical' ? '质量严重异常'
                : ($reason === 'spawn.failed' ? '启动失败' : ($reason === 'task.exited' ? '进程异常退出' : $reason));
            $exit = $incident['exit_code'] === null ? '—' : (string)$incident['exit_code'];
            if ($incident['exit_signal'] !== null) {
                $exit .= ' / signal ' . (string)$incident['exit_signal'];
            }
            $incidentBlocks .= '<div class="source-item"><div class="source-main">'
                . '<div class="source-url">' . self::e($label) . ' · ' . self::e(date('m-d H:i:s', (int)($incident['created_at'] ?? 0))) . '</div>'
                . '<div class="source-meta">退出 ' . self::e($exit) . ' · 日志 ' . self::e((string)($incident['log_path'] ?? '—')) . ' · 原日志 ' . (int)($incident['log_bytes'] ?? $incident['bytes'] ?? 0) . ' 字节 · 快照 ' . (int)($incident['snapshot_bytes'] ?? $incident['bytes'] ?? 0) . ' 字节</div>'
                . '<details class="diag"><summary>查看日志首尾快照</summary><div class="diag-body">'
                . '<div class="log-box">' . self::e((string)($incident['head'] ?? '')) . '</div>'
                . '<div class="log-box" style="margin-top:8px">' . self::e((string)($incident['tail'] ?? '')) . '</div>'
                . '</div></details>'
                . '<div class="row-actions"><a class="btn btn-sm" href="/api/v1/incidents/' . (int)($incident['id'] ?? 0) . '/download">下载完整日志</a></div>'
                . '</div></div>';
        }
        $incidentCard = $incidentBlocks !== ''
            ? '<section class="card" style="margin-bottom:16px"><div class="card-hd"><div><h3 class="card-title">故障快照</h3>'
                . '<div class="card-sub">最近 ' . count($incidents) . ' 条</div></div></div>'
                . '<div class="card-bd">' . $incidentBlocks . '</div></section>'
            : '';
        return self::exitSummaryCard($data) . $incidentCard . '<section class="card">' . $blocks . '</section>';
    }

    /**
     * 2026-12-31（1.0.4）：预览流地址（管理面只读代理）；只输出相对地址，不含服务器路径。
     *
     * @param array<string,mixed> $playlist
     */
    private static function previewStreamUrl(string $name, array $playlist): string
    {
        if (empty($playlist['available'])) {
            return '';
        }
        $entry = (string)($playlist['entry'] ?? basename((string)($playlist['master'] ?? '')));
        if ($entry === '' || preg_match('/^[A-Za-z0-9._-]+$/', $entry) !== 1) {
            return '';
        }
        return '/admin/api/v1/channels/' . rawurlencode($name) . '/preview/' . rawurlencode($entry);
    }

    /**
     * 预览播放器（简单模式卡片与高级「预览」tab 共用）。
     * 无 playlist/不可播时给明确空态；有输出时渲染真实 <video>，由 app.js 选择原生 HLS 或随包本地 hls.js。
     *
     * @param array<string,mixed> $data
     */
    private static function previewPlayerHtml(string $name, array $data): string
    {
        $playlist = is_array($data['playlist'] ?? null) ? $data['playlist'] : [];
        $channel = is_array($data['channel'] ?? null) ? $data['channel'] : [];
        $observed = strtoupper((string)($channel['observed_state'] ?? ''));
        // 频道未运行/已停止时显示真实状态；若已有可读切片仍允许播放，不伪造“运行中”。
        $stateHint = '';
        if ($observed !== '' && !in_array($observed, ['RUNNING', 'STARTING', 'DEGRADED'], true)) {
            $stateHint = '<div class="hint" data-preview-state>频道当前状态：' . self::e(self::stateLabel($observed)) . '</div>';
        }
        $url = self::previewStreamUrl($name, $playlist);
        if ($url === '') {
            $reason = (string)($playlist['reason'] ?? '无输出');
            return $stateHint . '<div class="empty preview-empty" data-preview-empty>暂无可播放的输出：' . self::e($reason) . '</div>';
        }
        $hlsSrc = self::assetUrl('/assets/vendor/hls.light.min.js');
        return $stateHint
            . '<div class="preview-player" data-preview-player>'
            . '<video class="preview-video" data-preview-video data-src="' . self::e($url) . '"'
            . ' data-hls-src="' . self::e($hlsSrc) . '" controls playsinline preload="metadata" aria-label="HLS 预览"></video>'
            . '<div class="hint preview-status" data-preview-status>加载预览…</div>'
            . '</div>';
    }

    /**
     * 预览图相册：真实缩略图（管理面只读图片代理）+ 时间/大小；无图按状态区分空态：
     * - 未开启预览图生成：提示「未开启预览图生成」并提供「高级配置 → 预览图」入口；
     * - 已开启但无 HLS 输出：提示「该频道没有 HLS 输出，无法生成预览图」；
     * - 已开启且有 HLS 输出但暂无图片：提示「暂无预览图，生成后会显示」。
     * 外层 data-preview-gallery-wrap 携带状态，清理后 JS 按同一口径重绘空态（不伪造图片）。
     *
     * @param list<array<string,mixed>> $previews
     * @param array<string,mixed> $data
     */
    private static function previewGalleryHtml(array $previews, string $name, int $limit = 12, array $data = []): string
    {
        $items = '';
        foreach (array_slice($previews, 0, $limit) as $preview) {
            if (!is_array($preview)) {
                continue;
            }
            $file = (string)($preview['name'] ?? '');
            if ($file === '') {
                continue;
            }
            $url = (string)($preview['url'] ?? '');
            if ($url === '') {
                $url = '/admin/api/v1/channels/' . rawurlencode($name) . '/preview-image/' . rawurlencode($file);
            }
            $items .= '<figure class="preview-thumb" data-preview-file="' . self::e($file) . '">'
                . '<a href="' . self::e($url) . '" target="_blank" rel="noopener" title="查看大图">'
                . '<img loading="lazy" src="' . self::e($url) . '" alt="' . self::e($file) . '"></a>'
                . '<figcaption>' . self::e(date('m-d H:i:s', (int)($preview['at'] ?? 0)))
                . ' · ' . self::e(self::formatBytes((int)($preview['size'] ?? 0))) . '</figcaption>'
                . '</figure>';
        }
        $enabled = (bool)($data['preview_enabled'] ?? false);
        $hasHls = (bool)($data['preview_has_hls'] ?? false);
        $editUrl = '/admin/channels/' . rawurlencode($name) . '/edit#wiz-preview-card';
        $wrapAttrs = ' data-preview-enabled="' . ($enabled ? '1' : '0') . '"'
            . ' data-preview-has-hls="' . ($hasHls ? '1' : '0') . '"'
            . ' data-preview-edit-url="' . self::e($editUrl) . '"';
        if ($items === '') {
            if (!$enabled) {
                $empty = '<div class="empty preview-empty" data-preview-empty><div>未开启预览图生成</div>'
                    . '<div class="hint"><a href="' . self::e($editUrl) . '">高级配置 → 预览图</a></div></div>';
            } elseif (!$hasHls) {
                $empty = '<div class="empty preview-empty" data-preview-empty>该频道没有 HLS 输出，无法生成预览图</div>';
            } else {
                $empty = '<div class="empty preview-empty" data-preview-empty>暂无预览图，生成后会显示</div>';
            }
            return '<div class="preview-gallery-wrap" data-preview-gallery-wrap' . $wrapAttrs . '>' . $empty . '</div>';
        }
        return '<div class="preview-gallery-wrap" data-preview-gallery-wrap' . $wrapAttrs . '>'
            . (!$enabled ? '<div class="hint">预览图生成未开启（历史图片仍可查看）</div>' : '')
            . '<div class="preview-gallery" data-preview-gallery>' . $items . '</div></div>';
    }

    /**
     * 1.0.5：预览图保留期展示文案（秒 → 可读；0/off 显示关闭自动清理）。
     *
     * @param array<string,mixed> $data
     */
    private static function previewRetentionText(array $data): string
    {
        $seconds = isset($data['preview_retention_seconds']) ? (int)$data['preview_retention_seconds'] : 21600;
        if ($seconds <= 0) {
            return '保留期 off（关闭自动清理）';
        }
        if ($seconds % 86400 === 0) {
            return '保留期 ' . ($seconds / 86400) . 'd';
        }
        if ($seconds % 3600 === 0) {
            return '保留期 ' . ($seconds / 3600) . 'h';
        }
        if ($seconds % 60 === 0) {
            return '保留期 ' . ($seconds / 60) . 'm';
        }
        return '保留期 ' . $seconds . 's';
    }

    /**
     * 预览：HLS 播放摘要来自 playlist.m3u8 真实文件（旧目录回落 master.m3u8）；
     * 播放器与预览图相册使用管理面只读代理（1.0.4 修复：不再只有 ▶ 占位与服务器路径）。
     *
     * @param array<string,mixed> $data
     */
    private static function detailPreview(array $data): string
    {
        $name = (string)($data['name'] ?? '');
        $playlist = is_array($data['playlist'] ?? null) ? $data['playlist'] : [];
        $previews = is_array($data['previews'] ?? null) ? $data['previews'] : [];
        $available = !empty($playlist['available']);
        $info = '<div class="kv">'
            . '<div class="k">播放列表</div><div class="v">' . self::e($available ? basename((string)($playlist['master'] ?? '')) : '—') . '</div>'
            . '<div class="k">序列号</div><div class="v">' . self::e($playlist['media_sequence'] ?? '—') . '</div>'
            . '<div class="k">结束标记</div><div class="v">' . (!empty($playlist['endlist']) ? '是' : ($available ? '否（持续直播）' : '—')) . '</div>'
            . '<div class="k">档位</div><div class="v">' . self::e($playlist['variants'] ?? '—') . '</div>'
            . '<div class="k">状态</div><div class="v">' . self::e($available ? '输出正常' : (string)($playlist['reason'] ?? '无输出')) . '</div>'
            . '</div>';
        return '<div class="grid-2">'
            . '<section class="card"><div class="card-hd"><div><h3 class="card-title">HLS 预览</h3><div class="card-sub">仅用于验证输出</div></div>'
            . '<span class="pill ' . ($available ? 'ok' : 'idle') . '"><span class="dot"></span>' . ($available ? '可用' : '无输出') . '</span></div>'
            . '<div class="card-bd">' . self::previewPlayerHtml($name, $data) . '</div></section>'
            . '<section class="card"><div class="card-hd"><h3 class="card-title">输出信息</h3></div><div class="card-bd">' . $info . '</div></section>'
            . '</div>'
            . '<section class="card" style="margin-top:16px"><div class="card-hd"><div><h3 class="card-title">预览图</h3><div class="card-sub">最近 12 张 · ' . self::e(self::previewRetentionText($data)) . '</div></div>'
            . '<button class="btn btn-sm" type="button" data-action="preview-cleanup" data-channel="' . self::e($name) . '">清理过期预览图</button></div>'
            . '<div class="card-bd">' . self::previewGalleryHtml($previews, $name, 12, $data) . '</div></section>';
    }

    /**
     * 事件：复用概览的事件列表。
     *
     * @param array<string,mixed> $data
     */
    private static function detailEvents(array $data): string
    {
        return '<section class="card"><div class="card-hd"><div><h3 class="card-title">事件</h3>'
            . '<div class="card-sub">' . self::e((string)($data['name'] ?? '')) . '</div></div></div>'
            . '<div class="card-bd" style="padding-top:4px">' . self::eventList($data['events'] ?? [], 50, (string)($data['name'] ?? '')) . '</div></section>';
    }

    /**
     * @param array<string,mixed> $channel
     */
    private static function channelRowCompact(array $channel): string
    {
        $name = (string)$channel['name'];
        $outputs = implode(' / ', array_map(
            static fn (array $output): string => (string)($output['type'] ?: $output['name']),
            $channel['outputs'] ?? []
        ));
        return '<tr>'
            . '<td><a class="name" href="/channels/' . rawurlencode($name) . '">' . self::e($name) . '</a><div class="sub">' . self::e($channel['type']) . '</div></td>'
            . '<td>' . self::statePill((string)$channel['observed']) . '</td>'
            . '<td><span class="source-url" title="' . self::e(self::maskSource($channel['source'])) . '">' . self::e(self::maskSource($channel['source']) ?: '—') . '</span></td>'
            . '<td>' . self::e($outputs ?: '—') . '</td>'
            . '<td class="right"><a class="btn btn-sm" href="/channels/' . rawurlencode($name) . '">详情</a></td>'
            . '</tr>';
    }

    /**
     * @param list<array<string,mixed>> $events
     */
    private static function eventList(array $events, int $limit, string $channel = ''): string
    {
        if ($events === []) {
            return '<div class="empty">暂无事件</div>';
        }
        $labels = [
            'config.saved' => '配置已保存',
            'config.applied' => '配置已生效',
            'config.deleted' => '频道已删除',
            'config.invalid' => '配置校验失败',
            'plan.failed' => '计划生成失败',
            'channel.missing' => '频道配置缺失',
            'stream.stalled' => '输出停滞',
            'stream.recovered' => '输出恢复',
            'quality.failed' => '质量检查未通过',
            'task.started' => '任务已启动',
            'task.stopped' => '任务已停止',
            'task.exited' => '任务退出',
            'task.recovered' => '任务恢复',
            'task.spawn_failed' => '任务启动失败',
            'restart.scheduled' => '计划重启',
            'publish.saved' => '发布入口已保存',
            'publish.applied' => '发布入口已生效',
            'publish.deleted' => '发布入口已删除',
            'publish.apply_failed' => '发布入口生效失败',
            'storage.high' => '存储空间偏高',
            'storage.warn' => '存储空间预警',
            'storage.emergency' => '存储空间紧张',
            'storage.cleaned' => '已清理过期切片',
        ];
        $html = '';
        foreach (array_slice($events, 0, $limit) as $event) {
            $kind = (string)($event['kind'] ?? '');
            $level = str_contains($kind, 'failed') || str_contains($kind, 'exited')
                ? 'bad'
                : (str_contains($kind, 'degraded') || str_contains($kind, 'stall') || str_contains($kind, 'high') ? 'warn' : 'idle');
            $levelText = $level === 'bad' ? '严重' : ($level === 'warn' ? '警告' : '信息');
            $detail = self::maskSource((string)($event['detail'] ?? ($event['reason'] ?? '')));
            // 技术性明细（digest= / archive= / used= / restart with new digest 等）不进页面，只留可读原因。
            if (preg_match('/^[a-z_]+=/i', $detail) === 1 || stripos($detail, 'digest') !== false) {
                $detail = '';
            }
            $desc = trim(self::e((string)($event['channel'] ?? '')) . ' · ' . self::e($detail), ' ·');
            $reasonLink = '';
            if ($channel !== '' && in_array($kind, [
                'task.exited', 'task.backoff', 'task.quarantined', 'task.spawn_failed', 'task.start_blocked',
                'task.restart', 'quality.failed', 'stream.stalled', 'source.exhausted',
            ], true)) {
                $reasonLink = '<div class="row-actions"><a class="btn btn-sm" href="'
                    . self::e('/channels/' . rawurlencode($channel) . '?tab=outputruns&reason=1#exit-summary')
                    . '">查看退出原因</a></div>';
            }
            $html .= '<div class="event">'
                . '<div class="event-time">' . self::e(date('m-d H:i', (int)($event['at'] ?? 0))) . '</div>'
                . '<div class="event-body"><div class="event-title">' . self::e($labels[$kind] ?? '系统事件') . '</div>'
                . '<div class="event-desc">' . $desc . '</div>' . $reasonLink . '</div>'
                . '<span class="pill ' . $level . '">' . $levelText . '</span>'
                . '</div>';
        }
        return $html;
    }

    private static function publishPill(array $publish): string
    {
        $state = (string)($publish['state'] ?? 'unpublished');
        $label = (string)($publish['label'] ?? '未发布');
        $cls = match ($state) {
            'published' => 'ok',
            'failed' => 'bad',
            'process_only' => 'idle',
            'applying' => 'warn',
            default => 'warn',
        };
        $hint = (string)($publish['hint'] ?? '');
        return '<span class="pill ' . $cls . '"' . ($hint !== '' ? ' title="' . self::e($hint) . '"' : '') . '>' . self::e($label) . '</span>';
    }

    private static function actionButtons(string $name, string $observed, string $desired): string
    {
        // 2026-12-24：列表每行最多 3 个可见按钮（停止/启动 + 重启或重试 + 详情），
        // 重试（解除隔离并立即恢复）覆盖重启，二者不同时出现；已停止/停用只给启动。
        $isOn = $desired === 'on';
        $html = '';
        if ($isOn) {
            $html .= '<button class="btn btn-sm" data-action="stop" data-channel="' . self::e($name) . '">停止</button>';
            // W58：隔离后重启不会自动恢复（避免误绕过熔断），单独给“重试”解除隔离。
            if (strtoupper($observed) === 'QUARANTINED') {
                $html .= '<button class="btn btn-sm btn-primary" data-action="retry" data-channel="' . self::e($name) . '" title="清除失败隔离并立即重试">重试</button>';
            } else {
                $html .= '<button class="btn btn-sm" data-action="restart" data-channel="' . self::e($name) . '">重启</button>';
            }
        } else {
            $html .= '<button class="btn btn-sm btn-primary" data-action="start" data-channel="' . self::e($name) . '">启动</button>';
        }
        return $html;
    }

    /**
     * desired × observed 组合语义（对齐原型 comboInfo）。
     *
     * @return array{text:string,cls:string}
     */
    public static function comboInfo(string $desired, string $observed, int $attempts = 0): array
    {
        $d = strtoupper($desired);
        $o = strtoupper($observed);
        $text = match (true) {
            $d === 'OFF' && $o === 'STOPPED' => '已停止',
            $d === 'ON' && $o === 'STOPPED' && $attempts > 0 => '等待重试',
            $d === 'ON' && $o === 'STOPPED' => '等待启动',
            $d === 'ON' && $o === 'BACKOFF' => '等待重试',
            $d === 'ON' && $o === 'FAILED' => '启动失败',
            $d === 'ON' && $o === 'QUARANTINED' => '多次失败，已暂停',
            $o === 'PAUSED' => '存储保护暂停',
            $o === 'IDLE' => '按需待机',
            $o === 'ORPHANED' => '进程异常',
            $o === 'DEGRADED' => '输出异常',
            $o === 'RUNNING' => '运行中',
            $o === 'STARTING' => '启动中',
            default => '状态同步中',
        };
        $cls = match ($o) {
            'RUNNING' => 'ok',
            'DEGRADED' => 'warn',
            'FAILED', 'QUARANTINED', 'ORPHANED' => 'bad',
            default => 'idle',
        };
        return ['text' => $text, 'cls' => $cls];
    }

    /**
     * 目标状态（desired）的用户文案。
     */
    public static function desiredLabel(string $desired): string
    {
        return match (strtolower($desired)) {
            'on' => '开启',
            'off' => '停止',
            default => $desired,
        };
    }

    /**
     * 实际状态（observed）的用户文案。
     */
    public static function stateLabel(string $state): string
    {
        return match (strtoupper($state)) {
            'RUNNING' => '运行中',
            'STARTING' => '启动中',
            'DEGRADED' => '输出异常',
            'FAILED' => '启动失败',
            'QUARANTINED' => '已暂停',
            'ORPHANED' => '进程异常',
            'BACKOFF' => '等待重试',
            'PENDING' => '等待调度',
            'STOPPED' => '已停止',
            'IDLE' => '空闲',
            'PAUSED' => '存储保护暂停',
            default => $state,
        };
    }

    /**
     * 频道类型的用户文案。
     */
    public static function typeLabel(string $type): string
    {
        return match (strtolower($type)) {
            'transcode' => '转码',
            'hls' => 'HLS 拉流',
            'timeshift' => '时移',
            'streampush' => '转推',
            'service' => '服务',
            'batch' => '批处理',
            'mixed' => '混合',
            default => $type !== '' ? $type : '—',
        };
    }

    /**
     * 对外错误文案：去掉内部路径与技术栈名称，只留可读原因。
     */
    public static function publicMessage(string $text): string
    {
        return \Streaming\Http\PublicMessageSanitizer::sanitize($text);
    }

    /**
     * 列表质量列：徽标 + 倍数/滞后秒数，标题带指标与阈值。
     *
     * @param array<string,mixed>|null $quality
     */
    private static function qualityCell(?array $quality): string
    {
        if ($quality === null) {
            return '<span class="pill idle">—</span>';
        }
        $state = (string)($quality['state'] ?? 'ok');
        $cls = match ($state) {
            'ok' => 'ok',
            'warn' => 'warn',
            'bad', 'critical' => 'bad',
            default => 'idle',
        };
        $label = match ($state) {
            'ok' => '正常',
            'warn' => '滞后',
            'bad' => '严重',
            'critical' => '严重',
            default => '未知',
        };
        $factor = $quality['factor'] === null ? '—' : number_format((float)$quality['factor'], 2) . '×';
        $value = $quality['value'] === null ? '—' : number_format((float)$quality['value'], 1) . 's';
        $threshold = $quality['threshold'] === null ? '—' : number_format((float)$quality['threshold'], 1) . 's';
        $title = self::qualityMetricLabel((string)($quality['metric'] ?? ''))
            . '：当前 ' . $value . '，阈值 ' . $threshold . '，' . $factor;
        return '<span class="pill ' . $cls . '" title="' . self::e($title) . '">' . self::e($label) . '</span>'
            . '<div class="sub">' . self::e($factor . ' · ' . $value) . '</div>';
    }

    /**
     * 健康页质量卡：当前指标 + 倍数曲线。
     *
     * @param array<string,mixed>|null $quality
     * @param list<float|int> $factors
     */
    private static function qualityCard(?array $quality, array $factors): string
    {
        if ($quality === null) {
            return '<section class="card" style="margin-bottom:16px"><div class="card-hd"><div><h3 class="card-title">输出质量</h3>'
                . '<div class="card-sub">尚未产生质量样本</div></div></div><div class="card-bd"><div class="empty">暂无数据</div></div></section>';
        }
        $state = (string)($quality['state'] ?? 'ok');
        $cls = match ($state) {
            'ok' => 'ok',
            'warn' => 'warn',
            'bad', 'critical' => 'bad',
            default => 'idle',
        };
        $factor = $quality['factor'] === null ? '—' : number_format((float)$quality['factor'], 2) . '×';
        $value = $quality['value'] === null ? '—' : number_format((float)$quality['value'], 1) . 's';
        $threshold = $quality['threshold'] === null ? '—' : number_format((float)$quality['threshold'], 1) . 's';
        return '<section class="card" style="margin-bottom:16px"><div class="card-hd">'
            . '<div><h3 class="card-title">输出质量</h3><div class="card-sub">' . self::e(self::qualityMetricLabel((string)($quality['metric'] ?? ''))) . '</div></div>'
            . '<span class="pill ' . $cls . '"><span class="dot"></span>' . self::e($factor) . '</span></div>'
            . '<div class="card-bd">' . self::sparkline($factors, '#0ea5e9')
            . '<div class="res-meta">当前 ' . self::e($value) . ' · 阈值 ' . self::e($threshold)
            . ' · 1.0× 滞后 / 2.0× 严重 / 3.0× 中断；连续 3 次升级、连续 2 次恢复</div></div></section>';
    }

    private static function qualityMetricLabel(string $metric): string
    {
        return match ($metric) {
            'segment-lag' => '切片滞后',
            'manifest-lag' => '清单滞后',
            'growth-lag' => '文件增长滞后',
            'progress-lag' => '推流进度滞后',
            'artifact-lag' => '预览产物滞后',
            'process' => '进程状态',
            default => $metric !== '' ? $metric : '—',
        };
    }

    public static function statePill(string $state): string
    {
        if (strtoupper($state) === 'IDLE') {
            // 按需待机：既不是失败也不是手动停止，列表里单独显示“空闲”。
            return '<span class="pill idle"><span class="dot"></span>空闲</span>';
        }
        $key = self::stateKey($state);
        $labels = [
            'running' => '运行',
            'degraded' => '降级',
            'failed' => '失败',
            'stopped' => '停止',
        ];
        return '<span class="pill ' . $key . '"><span class="dot"></span>' . self::e($labels[$key]) . '</span>';
    }

    public static function stateKey(string $state): string
    {
        return match (strtoupper($state)) {
            'RUNNING', 'STARTING' => 'running',
            'DEGRADED', 'PAUSED' => 'degraded',
            'FAILED', 'QUARANTINED' => 'failed',
            default => 'stopped',
        };
    }

    /**
     * @param list<float|int> $values
     */
    public static function sparkline(array $values, string $color = '#2563eb'): string
    {
        $values = array_values(array_filter($values, static fn ($value): bool => is_numeric($value)));
        if ($values === []) {
            return '<div class="empty">暂无采样</div>';
        }
        $w = 640;
        $h = 120;
        $min = min($values);
        $max = max($values);
        if ($max <= $min) {
            $max = $min + 1;
        }
        $count = count($values);
        $points = [];
        foreach ($values as $index => $value) {
            $x = $count === 1 ? $w / 2 : $index * ($w / ($count - 1));
            $y = $h - (($value - $min) / ($max - $min)) * ($h - 12) - 6;
            $points[] = number_format($x, 1, '.', '') . ',' . number_format($y, 1, '.', '');
        }
        $poly = implode(' ', $points);
        $area = '0,' . $h . ' ' . $poly . ' ' . $w . ',' . $h;

        return '<div class="spark"><svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none">'
            . '<polygon points="' . self::e($area) . '" fill="' . self::e($color) . '" opacity="0.10"></polygon>'
            . '<polyline points="' . self::e($poly) . '" fill="none" stroke="' . self::e($color) . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></polyline>'
            . '</svg></div>';
    }

    public static function icon(string $name): string
    {
        $paths = [
            'play' => '<path d="M8 5.5v13l10-6.5-10-6.5Z"/>',
            'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
            'list' => '<path d="M4 6h16M4 12h16M4 18h10"/><circle cx="19" cy="18" r="1.5"/>',
            'sliders' => '<path d="M4 7h10M18 7h2M4 12h2M10 12h10M4 17h7M15 17h5"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="12" r="2"/><circle cx="13" cy="17" r="2"/>',
            'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
            'bell' => '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>',
            'layers' => '<path d="M12 3 3 8l9 5 9-5-9-5Z"/><path d="m3 13 9 5 9-5"/>',
            'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
        ];
        $path = $paths[$name] ?? $paths['grid'];
        $fill = $name === 'play' ? 'currentColor' : 'none';
        $extra = $name === 'play' ? '' : ' stroke="currentColor" stroke-width="1.8"';
        return '<svg viewBox="0 0 24 24" fill="' . $fill . '"' . $extra . '>' . $path . '</svg>';
    }

    /**
     * T4-89/T4-90：频道详情「服务基本视图」——按固定顺序：
     * 预览（1.0.4 新增，基本功能）→ 切片情况 → 缓存大小 → 更新情况 → 更新历史记录。
     * 数据来自真实服务汇总；缺失显示「—」/空态，不编造。
     */
    private static function serviceBasicView(array $data): string
    {
        $name = (string)($data['name'] ?? '');
        $summary = is_array($data['service_summary'] ?? null) ? $data['service_summary'] : null;
        $slices = is_array($summary['slices'] ?? null) ? $summary['slices'] : null;
        $cache = is_array($summary['cache'] ?? null) ? $summary['cache'] : null;
        $update = is_array($summary['update'] ?? null) ? $summary['update'] : null;
        $history = is_array($data['update_history'] ?? null) ? $data['update_history'] : [];
        $playlist = is_array($data['playlist'] ?? null) ? $data['playlist'] : [];
        $previews = is_array($data['previews'] ?? null) ? $data['previews'] : [];
        $previewAvailable = !empty($playlist['available']);
        $now = time();

        // 0) 预览（2026-12-31 用户要求：预览为基本功能，放简单模式详情首屏）
        $previewBody = self::previewPlayerHtml($name, $data)
            . '<div style="margin-top:12px">' . self::previewGalleryHtml($previews, $name, 6, $data) . '</div>';
        $previewCard = '<section class="card svc-card" id="svc-preview"><div class="card-hd"><div><h3 class="card-title">预览</h3>'
            . '<div class="card-sub">实时 HLS 预览与最近 6 张预览图 · ' . self::e(self::previewRetentionText($data)) . '</div></div>'
            . '<div class="config-actions" style="margin-top:0">'
            . '<button class="btn btn-sm" type="button" data-action="preview-cleanup" data-channel="' . self::e($name) . '">清理过期预览图</button>'
            . '<span class="pill ' . ($previewAvailable ? 'ok' : 'idle') . '"><span class="dot"></span>' . ($previewAvailable ? '可播放' : '无输出') . '</span></div></div>'
            . '<div class="card-bd">' . $previewBody . '</div></section>';

        // 1) 切片情况
        if ($slices === null || empty($slices['available'])) {
            $slicesBody = '<div class="empty" id="svc-slices-empty">尚未生成切片</div>';
        } else {
            $target = $slices['target_duration'] ?? null;
            $actual = $slices['actual_duration'] ?? null;
            $latestSeq = $slices['latest_seq'] ?? null;
            $latestAt = $slices['latest_at'] ?? null;
            $window = $slices['window_seconds'] ?? null;
            $playlistAt = $slices['playlist_updated_at'] ?? null;
            $slicesBody = '<div class="kv" id="svc-slices">'
                . '<div class="k">列表切片数</div><div class="v" id="svc-slices-entries">' . (int)($slices['entries'] ?? 0) . '</div>'
                . '<div class="k">目标 / 实际平均时长</div><div class="v" id="svc-slices-duration">'
                . ($target !== null ? self::e(self::formatSeconds((float)$target)) . ' 秒' : '—') . ' / '
                . ($actual !== null ? self::e(self::formatSeconds((float)$actual)) . ' 秒' : '—') . '</div>'
                . '<div class="k">最新切片</div><div class="v" id="svc-slices-latest">'
                . ($latestSeq !== null ? '#' . (int)$latestSeq : '—') . ' · ' . self::e(self::formatAge($latestAt !== null ? (int)$latestAt : null, $now)) . '</div>'
                . '<div class="k">列表窗口时长</div><div class="v" id="svc-slices-window">'
                . ($window !== null ? self::e(self::formatSeconds((float)$window)) . ' 秒' : '—') . '</div>'
                . '<div class="k">播放列表最近更新</div><div class="v" id="svc-slices-playlist">'
                . self::e(self::formatAge($playlistAt !== null ? (int)$playlistAt : null, $now)) . '</div>'
                . '</div>';
        }

        // 2) 缓存大小
        if ($cache === null) {
            $cacheBody = '<div class="empty">暂无缓存</div>';
        } else {
            $bytes = (int)($cache['bytes'] ?? 0);
            $quota = $cache['quota'] ?? null;
            $ratio = $cache['ratio'] ?? null;
            $cacheText = self::formatBytes($bytes);
            if ($quota !== null) {
                $cacheText .= ' / ' . self::formatBytes((int)$quota) . ($ratio !== null ? ' · ' . number_format((float)$ratio * 100, 1) . '%' : '');
            }
            $cacheBody = '<div class="kv" id="svc-cache">'
                . '<div class="k">当前占用</div><div class="v" id="svc-cache-bytes">' . self::e($cacheText) . '</div>';
            if (($cache['kind'] ?? 'disk') === 'memory') {
                $protMap = [
                    'ok' => ['正常', 'ok'], 'warn' => ['预警（≥80%）', 'warn'],
                    'high' => ['清理（≥90%）', 'warn'], 'emergency' => ['暂停（≥95%）', 'bad'],
                    'unknown' => ['未知', 'idle'],
                ];
                $prot = (string)($cache['protection'] ?? 'unknown');
                [$pLabel, $pCls] = $protMap[$prot] ?? [$prot, 'idle'];
                if (!empty($cache['paused'])) {
                    $pLabel = '已暂停（等待自动恢复）';
                    $pCls = 'bad';
                }
                $cacheBody .= '<div class="k">内存盘</div><div class="v" id="svc-cache-memory">'
                    . self::e((string)($cache['mount'] ?? '—'))
                    . ' · 总量 ' . self::e(self::formatBytes((int)($cache['total'] ?? 0)))
                    . ' · 可用 ' . self::e(self::formatBytes((int)($cache['free'] ?? 0)))
                    . ' · 本频道 ' . self::e(self::formatBytes($bytes)) . '</div>'
                    . '<div class="k">保护状态</div><div class="v" id="svc-cache-protection"><span class="pill ' . $pCls . '">' . self::e($pLabel) . '</span></div>';
            } else {
                $cacheBody .= '<div class="k">存储</div><div class="v">磁盘</div>';
            }
            $cacheBody .= '</div>';
        }

        // 3) 更新情况
        $uState = (string)($update['state'] ?? 'unknown');
        $age = $update['age_ms'] ?? null;
        $expected = $update['expected_interval_ms'] ?? null;
        $ageText = '—';
        if (in_array($uState, ['stopped', 'paused', 'idle'], true)) {
            $ageText = self::updateStateLabel($uState);
        } elseif ($age !== null) {
            $ageText = self::formatDurationMs((int)$age) . '前';
        }
        $updateBody = '<div class="kv" id="svc-update">'
            . '<div class="k">更新状态</div><div class="v" id="svc-update-state">' . self::updateStatePill($uState) . '</div>'
            . '<div class="k">最近更新</div><div class="v" id="svc-update-age">' . self::e($ageText) . '</div>'
            . '<div class="k">预计更新间隔</div><div class="v" id="svc-update-interval">'
            . ($expected !== null ? self::e(self::formatSeconds((int)$expected / 1000)) . ' 秒' : '—') . '</div>'
            . '</div>';

        // 4) 更新历史记录
        $historyBody = '<div id="svc-history" data-channel="' . self::e($name) . '" data-limit="10" data-kind="">'
            . '<div class="config-actions" style="margin-bottom:8px">'
            . '<select id="svc-history-kind" aria-label="按类型筛选"><option value="">全部类型</option>';
        foreach (['segment' => '切片更新', 'playlist' => '播放列表更新', 'anomaly' => '异常', 'restart' => '重启', 'cleanup' => '清理', 'pause' => '暂停', 'resume' => '恢复', 'source.switch' => '源切换', 'sample' => '采样'] as $hKey => $hLabel) {
            $historyBody .= '<option value="' . $hKey . '">' . $hLabel . '</option>';
        }
        $historyBody .= '</select>'
            . '<button class="btn btn-sm" type="button" data-action="svc-history-more">展开近 50 条</button>'
            . '<button class="btn btn-sm" type="button" data-action="svc-history-next" style="display:none">下一页</button>'
            . '<button class="btn btn-sm" type="button" data-action="svc-history-refresh">刷新</button>'
            . '<span class="hint" id="svc-history-hint"></span></div>'
            . '<div id="svc-history-list">' . self::historyRows($history, $name) . '</div></div>';

        return '<div id="svc-basic" data-channel="' . self::e($name) . '" data-time="' . $now . '">'
            . $previewCard
            . '<section class="card svc-card"><div class="card-hd"><div><h3 class="card-title">切片情况</h3><div class="card-sub">列表切片数、时长、最新切片与播放列表</div></div></div><div class="card-bd">' . $slicesBody . '</div></section>'
            . '<section class="card svc-card"><div class="card-hd"><div><h3 class="card-title">缓存大小</h3><div class="card-sub">当前输出占用与配额</div></div></div><div class="card-bd">' . $cacheBody . '</div></section>'
            . '<section class="card svc-card"><div class="card-hd"><div><h3 class="card-title">更新情况</h3><div class="card-sub">最近更新与预计间隔</div></div></div><div class="card-bd">' . $updateBody . '</div></section>'
            . '<section class="card svc-card"><div class="card-hd"><div><h3 class="card-title">更新历史记录</h3><div class="card-sub">最近 10 条，可展开、筛选；保留 24 小时 / 最多 500 条</div></div></div><div class="card-bd">' . $historyBody . '</div></section>'
            . '</div>';
    }

    /**
     * @param list<array<string,mixed>> $items
     */
    private static function historyRows(array $items, string $channel = ''): string
    {
        if ($items === []) {
            return '<div class="empty">暂无更新记录</div>';
        }
        $rows = '';
        $now = time();
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = (string)($item['kind'] ?? 'sample');
            $status = (string)($item['status'] ?? 'unknown');
            $at = (int)($item['at'] ?? 0);
            $bad = in_array($kind, ['anomaly'], true) || in_array($status, ['bad', 'stalled'], true);
            $note = (string)($item['note'] ?? '');
            $noteCell = self::e($note !== '' ? $note : '—');
            if ($kind === 'anomaly' && $channel !== '') {
                // 异常行关联事件列表（退出原因面板属 T4-78 待实现，此处先链到事件页）。
                $noteCell .= ' <a class="btn btn-sm" href="/channels/' . rawurlencode($channel) . '?tab=events">查看事件</a>';
            }
            $rows .= '<tr' . ($bad ? ' class="row-bad"' : '') . '>'
                . '<td class="mono">' . self::e($at > 0 ? date('m-d H:i:s', $at) : '—') . '</td>'
                . '<td>' . self::e(self::historyKindLabel($kind)) . '</td>'
                . '<td>' . (($item['latest_seq'] ?? null) !== null ? '#' . (int)$item['latest_seq'] : '—') . '</td>'
                . '<td>' . (($item['actual_segment_duration'] ?? null) !== null ? self::e(self::formatSeconds((float)$item['actual_segment_duration'])) . ' 秒' : '—') . '</td>'
                . '<td>' . self::e(self::formatAge($at > 0 ? $at : null, $now)) . '</td>'
                . '<td>' . (($item['cache_bytes'] ?? null) !== null ? self::e(self::formatBytes((int)$item['cache_bytes'])) : '—') . '</td>'
                . '<td>' . self::updateStatePill($status) . '</td>'
                . '<td>' . $noteCell . '</td>'
                . '</tr>';
        }
        return '<div class="table-wrap"><table><thead><tr><th>时间</th><th>类型</th><th>最新切片</th><th>切片时长</th><th>距今</th><th>缓存</th><th>状态</th><th>备注</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    public static function updateStateLabel(string $state): string
    {
        return match ($state) {
            'normal' => '正常',
            'slow' => '偏慢',
            'bad' => '异常',
            'stalled' => '停更',
            'stopped' => '已停止',
            'paused' => '已暂停',
            'idle' => '按需待机',
            'unknown' => '未知',
            default => $state,
        };
    }

    public static function updateStatePill(string $state): string
    {
        $pill = match ($state) {
            'normal' => 'ok',
            'slow' => 'warn',
            'bad', 'stalled' => 'bad',
            default => 'idle',
        };
        return '<span class="pill ' . $pill . '">' . self::e(self::updateStateLabel($state)) . '</span>';
    }

    public static function historyKindLabel(string $kind): string
    {
        return match ($kind) {
            'sample' => '采样',
            'segment' => '切片更新',
            'playlist' => '播放列表更新',
            'anomaly' => '异常',
            'restart' => '重启',
            'cleanup' => '清理',
            'pause' => '暂停',
            'resume' => '恢复',
            'source.switch' => '源切换',
            default => $kind,
        };
    }

    private static function eventKindLabel(string $kind): string
    {
        $labels = [
            'config.saved' => '配置已保存', 'config.applied' => '配置已生效', 'config.deleted' => '频道已删除',
            'config.invalid' => '配置校验失败', 'plan.failed' => '计划生成失败', 'channel.missing' => '频道配置缺失',
            'stream.stalled' => '输出停滞', 'stream.recovered' => '输出恢复', 'quality.failed' => '质量检查未通过',
            'task.started' => '已启动', 'task.stopped' => '已停止', 'task.exited' => '进程退出', 'task.recovered' => '运行恢复',
            'task.spawn_failed' => '启动失败', 'restart.scheduled' => '计划重启', 'task.restart' => '健康重启',
            'storage.high' => '存储空间偏高', 'storage.warn' => '存储空间预警', 'storage.emergency' => '存储空间紧张',
            'storage.cleaned' => '已清理旧文件', 'storage.sweep' => '已兜底清理', 'storage.preview_sweep' => '已清理预览',
            'storage.pause' => '内存盘保护暂停', 'storage.resume' => '内存盘恢复', 'source.switch' => '源切换',
            'publish.saved' => '发布入口已保存', 'publish.applied' => '发布入口已生效', 'publish.deleted' => '发布入口已删除',
            'publish.apply_failed' => '发布入口生效失败', 'task.quarantined' => '多次失败隔离', 'task.backoff' => '失败退避',
            'task.retry' => '人工重试',
        ];
        return $labels[$kind] ?? '系统事件';
    }

    private static function formatSeconds(float $seconds): string
    {
        $text = rtrim(rtrim(number_format($seconds, 2, '.', ''), '0'), '.');
        return $text === '' ? '0' : $text;
    }

    private static function formatBytes(int $bytes): string
    {
        return \Streaming\Infrastructure\StorageGuard::formatBytes($bytes);
    }

    private static function formatDurationMs(int $ms): string
    {
        if ($ms < 1000) {
            return max(0, (int)round($ms / 100)) / 10 . ' 秒';
        }
        return self::formatDurationSeconds((int)round($ms / 1000));
    }

    private static function formatDurationSeconds(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' 秒';
        }
        if ($seconds < 3600) {
            return (int)round($seconds / 60) . ' 分钟';
        }
        if ($seconds < 86400) {
            return (int)round($seconds / 3600) . ' 小时';
        }
        return (int)round($seconds / 86400) . ' 天';
    }

    private static function formatAge(?int $at, ?int $now = null): string
    {
        if ($at === null || $at <= 0) {
            return '—';
        }
        $now ??= time();
        $diff = max(0, $now - $at);
        if ($diff < 1) {
            return '刚刚';
        }
        return self::formatDurationSeconds($diff) . '前';
    }

    private static function cacheCellText(?array $cache): string
    {
        if ($cache === null) {
            return '—';
        }
        $bytes = (int)($cache['bytes'] ?? 0);
        $quota = $cache['quota'] ?? null;
        $text = self::formatBytes($bytes);
        if ($quota !== null) {
            $text .= ' / ' . self::formatBytes((int)$quota);
        }
        return $text;
    }
}
