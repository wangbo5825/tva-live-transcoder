<?php

declare(strict_types=1);

/**
 * HTTP 层集成测试用的路由入口（仅测试使用）。
 *
 * 由 tests/run.php 用 `php -S 127.0.0.1:<port> tests/http_router.php` 启动，
 * 通过环境变量 TVA_TEST_ROOT 指向临时根目录，所有状态库/tvlist/凭据都落在临时目录，
 * 不读写真实部署数据。
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Streaming\Contract\RuntimeContext;
use Streaming\Control\ControlClient;
use Streaming\Http\HttpKernel;
use Streaming\Infrastructure\ProcessBackend;
use Streaming\Infrastructure\StateStore;
use Streaming\Kernel\ConfigLoader;
use Streaming\Kernel\ConfigValidator;
use Streaming\Kernel\Planner;
use Streaming\Kernel\PluginRegistry;
use Streaming\Kernel\PreflightRunner;
use Streaming\Kernel\ReconcileEngine;
use Streaming\Kernel\Supervisor;

$testRoot = (string)getenv('TVA_TEST_ROOT');
if ($testRoot === '') {
    http_response_code(500);
    echo 'TVA_TEST_ROOT missing';
    return;
}

$project = dirname(__DIR__);
// config/app.php 里也有一个 $root（项目根）；require 在当前作用域执行会覆盖同名变量，
// 所以测试根目录用 $testRoot 单独保存。
$config = require $project . '/config/app.php';
$config['paths'] = [
    'root' => $testRoot,
    'config' => $testRoot . '/config',
    'tvlist' => $testRoot . '/config/tvlist',
    'encoding_params' => $testRoot . '/config/encoding-params',
    'state' => $testRoot . '/var/state/transcoder.sqlite',
    'logs' => $testRoot . '/var/log',
    'media' => $testRoot . '/var/media',
    'socket' => $testRoot . '/var/run/transcoder.sock',
];
$config['site'] = ['port' => (int)getenv('TVA_TEST_PORT')];
$config['api']['token'] = 'test-token';
$config['auth'] = ['file' => $testRoot . '/var/state/admin-user.json'];
$config['ffmpeg'] = PHP_BINARY;
$config['ffprobe'] = PHP_BINARY;
$config['control']['listen'] = 'tcp://127.0.0.1:1';
// 有控制面 stub 时走真实写路径（config.save 等）；否则保持 503 语义。
$controlPort = (int)getenv('TVA_TEST_CONTROL_PORT');
if ($controlPort > 0) {
    $config['control']['listen'] = 'tcp://127.0.0.1:' . $controlPort;
}

$store = StateStore::open($config['paths']['state']);
$context = new RuntimeContext(
    root: $testRoot,
    paths: $config['paths'],
    ffmpeg: PHP_BINARY,
    ffprobe: PHP_BINARY,
    capabilities: null,
);
$reconcile = new ReconcileEngine(
    store: $store,
    loader: new ConfigLoader(),
    planner: new Planner(PluginRegistry::fromFile($config['paths']['config'] . '/plugins.php'), new ConfigValidator()),
    preflight: new PreflightRunner(),
    supervisor: new Supervisor($store, new ProcessBackend($config['paths']['logs'], $config['paths']['media'])),
    context: $context,
    tvlistDir: $config['paths']['tvlist'],
    skipPreflight: true,
);

// 测试环境默认不加载插件；插件门禁由 HTTP 用例单独注入。
(new HttpKernel($config, $store, $reconcile, new ControlClient($config['control']['listen']), $context))->serve();
