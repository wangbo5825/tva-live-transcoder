<?php

declare(strict_types=1);

$assetPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if ($assetPath !== '/' && is_file(__DIR__ . $assetPath)) {
    // 交给 PHP 内置服务器直接输出静态文件（含 /assets、/legacy/assets）。
    return false;
}

require dirname(__DIR__) . '/src/bootstrap.php';

use Streaming\Control\ControlClient;
use Streaming\Http\HttpKernel;
use Streaming\Kernel\App;

$config = App::load();
$store = App::store($config);
$context = App::context($config);
$reconcile = App::reconcile($config, $context, $store, true);
$client = new ControlClient((string)$config['control']['listen']);

(new HttpKernel($config, $store, $reconcile, $client, $context, null, App::extensions($config)))->serve();
