<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$defaultControl = DIRECTORY_SEPARATOR === '\\'
    ? 'tcp://127.0.0.1:18199'
    : 'unix://' . $root . '/var/run/transcoder.sock';
// 生产环境不提供可预测默认令牌：未配置时为空，HTTP 层直接拒绝 API 鉴权；
// 开发/测试环境需显式 TVA_ENV=dev，或使用安装期写入的 var/state/api-token.txt。
$apiToken = \Streaming\Kernel\ApiToken::resolve($root);

return [
    'paths' => [
        'root' => $root,
        'config' => $root . '/config',
        'tvlist' => $root . '/config/tvlist',
        'encoding_params' => $root . '/config/encoding-params',
        'hooks' => getenv('TVA_HOOKS_DIR') ?: $root . '/config/hooks',
        'tools_work' => $root . '/var/tmp',
        'state' => $root . '/var/state/transcoder.sqlite',
        'logs' => $root . '/var/log',
        'media' => $root . '/var/media',
        'socket' => $root . '/var/run/transcoder.sock',
    ],
    'ffmpeg' => getenv('TVA_FFMPEG') ?: '/usr/bin/ffmpeg',
    'ffprobe' => getenv('TVA_FFPROBE') ?: '/usr/bin/ffprobe',
    // 子系统自身的 PHP 解释器：批处理脚本（bin/tva-sprite）用，避免依赖 systemd/PATH。
    'php' => getenv('TVA_PHP') ?: (PHP_BINARY !== '' ? PHP_BINARY : (is_executable('/opt/frampp/bin/php') ? '/opt/frampp/bin/php' : 'php')),
    // 配置期工具（T4-38/T4-48）：tcpdump 抓包、tshark 解析、ip 网卡信息；缺失只禁用对应功能。
    'tools' => [
        'tcpdump' => getenv('TVA_TCPDUMP') ?: '/usr/bin/tcpdump',
        'tshark' => getenv('TVA_TSHARK') ?: '',
        'ip' => getenv('TVA_IP') ?: '/usr/bin/ip',
    ],
    'control' => [
        'listen' => getenv('TVA_CONTROL') ?: $defaultControl,
    ],
    'api' => [
        // Bearer Token 仅用于 API 鉴权，与管理台登录口令完全分离（不共用明文）。
        // 来源见 ApiToken::resolve()：TVA_API_TOKEN → var/state/api-token.txt → 仅开发模式 dev-token。
        'token' => $apiToken['token'],
        'token_source' => $apiToken['source'],
        'session' => 'tva_admin',
        // 管理台登录用户名/密码存 var/state/admin-user.json，由 CLI user:init / user:passwd 管理。
        'max_config_bytes' => 1048576,
    ],
    'runtime' => [
        'tick_ms' => 1000,
        'lease_ttl' => 5,
        'max_spawn_per_cycle' => 3,
        'log_keep_days' => 7,
        'log_max_bytes_per_channel' => 524288000,
        // ffmpeg 转码日志级别（error/warning/info/verbose/debug/trace，trace 最高）：默认 info，
        // 保留输入流分析与每秒统计，用于判断节目源状态；越细日志增长越快，仍受保留天数/每频道上限约束。
        'log_ffmpeg_level' => 'info',
        // T4-77：默认保存完整输出（原始 stdout/stderr 全量写入实例日志，不传 -hide_banner/-nostats）。
        'log_ffmpeg_full' => true,
        // W66：过期切片兜底清理间隔（秒）：定期扫描 HLS/DASH 输出目录，删除未被播放列表引用且超过保留窗口的旧切片；
        // 0 或 off 关闭；默认 300 秒（5 分钟）。
        'segment_sweep_seconds' => 300,
    ],
    // 按需转码（T6-02）的播放活动来源：站点访问日志里 /live/<channel_id>/… 的请求。
    // 留空表示 <paths.logs>/caddy-access.log；可用 TVA_ACCESS_LOG 显式指定。
    'activity' => [
        'access_log' => getenv('TVA_ACCESS_LOG') ?: '',
    ],
    // 2026-12-28：总览页主机资源曲线（CPU/内存/网络/GPU）——daemon 周期采样到 host_metrics_samples。
    // 旧部署的 config/app.php 没有本节时，代码回退默认 2 秒/24h；host_sample_seconds 为兼容别名。
    'host_sample_seconds' => max(1, (int)(getenv('TVA_HOST_SAMPLE_SECONDS') ?: 2)),
    'host' => [
        'sample_seconds' => max(1, (int)(getenv('TVA_HOST_SAMPLE_SECONDS') ?: 2)),
        'retention_seconds' => 86400,
        'max_samples' => 50000,
        'gpu_ttl_seconds' => 5,
    ],
    // T4-80~T4-82：内存盘优先输出——tmpfs 探测、服务子目录与更严格清理。
    'storage' => [
        'tmpfs' => [
            // 各 tmpfs 挂载点下的服务专属根目录；频道目录 = <mount>/<serviceRoot>/<channelId>。
            'serviceRoot' => getenv('TVA_TMPFS_SERVICE_ROOT') ?: 'streaming2026/live-transcoder',
            // 可选首选挂载点；空则自动（/dev/shm 优先，其次按可用空间降序）。
            'preferMount' => getenv('TVA_TMPFS_PREFER_MOUNT') ?: '',
        ],
        // 含内存输出的频道：兜底清理间隔（5–60 秒，不可关闭）与存储热检查间隔（1–5 秒）。
        'memorySweepSeconds' => 15,
        'memoryHotInterval' => 1,
    ],
    // 发布片段与访问规则（T2-22/T4-45）：控制面生成站点受管区块 + 规则文件，
    // validate 通过后重启 frankenphp 生效，失败自动回滚。
    'publish' => [
        'frampp_home' => getenv('TVA_FRAMPP_HOME') ?: dirname($root) . '/tva_run/frampp',
        'site_fragment' => getenv('TVA_CADDY_SITE') ?: dirname($root) . '/tva_run/frampp/etc/caddy.d/tva-transcoder.caddy',
        'caddyfile' => getenv('TVA_CADDYFILE') ?: dirname($root) . '/tva_run/frampp/etc/Caddyfile',
        'caddy_bin' => getenv('TVA_CADDY_BIN') ?: dirname($root) . '/tva_run/frampp/modules/frankenphp/frankenphp',
        'frampp_bin' => getenv('TVA_FRAMPP_BIN') ?: dirname($root) . '/tva_run/frampp/bin/frampp',
        'rules_dir' => getenv('TVA_PUBLISH_RULES_DIR') ?: $root . '/var/state/caddy',
        'port' => (int)(getenv('TVA_SITE_PORT') ?: 18100),
    ],
];
