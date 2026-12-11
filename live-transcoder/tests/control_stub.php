<?php

declare(strict_types=1);

/**
 * 控制面 stub（仅测试使用）：真实 ControlServer 进程，供 HTTP 用例走 config.save 等写操作。
 *
 * 环境变量：TVA_TEST_ROOT（临时根目录）、TVA_TEST_CONTROL_PORT（监听端口）。
 * 与 http_router.php 使用同一套临时配置路径，状态库/配置都落在临时目录。
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Streaming\Contract\RuntimeContext;
use Streaming\Control\ControlServer;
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
$port = (int)getenv('TVA_TEST_CONTROL_PORT');
if ($testRoot === '' || $port <= 0) {
    fwrite(STDERR, "control stub: missing TVA_TEST_ROOT/TVA_TEST_CONTROL_PORT\n");
    exit(1);
}

$project = dirname(__DIR__);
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
$config['site'] = ['port' => 0];
$config['api']['token'] = 'test-token';
$config['api']['token_source'] = 'file';
$config['control']['listen'] = 'tcp://127.0.0.1:' . $port;

$store = StateStore::open($config['paths']['state']);
$context = new RuntimeContext(
    root: $testRoot,
    paths: $config['paths'],
    ffmpeg: (string)$config['ffmpeg'],
    ffprobe: (string)$config['ffprobe'],
    capabilities: null,
);
$supervisor = new Supervisor($store, new ProcessBackend($config['paths']['logs'], $config['paths']['media']));
$reconcile = new ReconcileEngine(
    store: $store,
    loader: new ConfigLoader(),
    planner: new Planner(PluginRegistry::fromFile($config['paths']['config'] . '/plugins.php'), new ConfigValidator()),
    preflight: new PreflightRunner(),
    supervisor: $supervisor,
    context: $context,
    tvlistDir: $config['paths']['tvlist'],
    skipPreflight: true,
);
$server = new ControlServer(
    $config['control']['listen'],
    $store,
    $reconcile,
    $supervisor,
    $context,
    $config,
);
try {
    $server->open();
} catch (\Throwable $e) {
    fwrite(STDERR, 'control stub open failed: ' . $e->getMessage() . "\n");
    exit(1);
}
$deadline = microtime(true) + 180;
while (microtime(true) < $deadline) {
    $server->accept();
    usleep(10000);
}
$server->close();
