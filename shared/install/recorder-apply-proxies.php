#!/usr/bin/env php
<?php

declare(strict_types=1);

use Tva\Recorder\Control\ControlClient;
use Tva\Recorder\Storage\SettingsStore;
use Tva\Recorder\Storage\StateStore;
use Tva\Recorder\Support\Config;

/**
 * 把 access.trusted_proxies 应用到已安装的 recorder。
 * 优先通过控制面 settings.set（daemon 运行中）；否则直接写 rec_settings（状态库存在时）。
 * 用法：TVA_RECORDER_PREFIX=/path TVA_RECORDER_TRUSTED_PROXIES=127.0.0.1 /path/php recorder-apply-proxies.php
 * 或：  .../php recorder-apply-proxies.php --prefix /path --trusted-proxies 127.0.0.1,::1
 */

$argvList = $_SERVER['argv'] ?? [];
$prefix = rtrim((string)(getenv('TVA_RECORDER_PREFIX') ?: ''), '/');
$raw = (string)(getenv('TVA_RECORDER_TRUSTED_PROXIES') ?: '');
for ($i = 1; $i < count($argvList); $i++) {
    if ($argvList[$i] === '--prefix' && isset($argvList[$i + 1])) {
        $prefix = rtrim((string)$argvList[++$i], '/');
    } elseif ($argvList[$i] === '--trusted-proxies' && isset($argvList[$i + 1])) {
        $raw = (string)$argvList[++$i];
    }
}
$proxies = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
if ($prefix === '' || $proxies === []) {
    fwrite(STDERR, "用法: recorder-apply-proxies.php --prefix <prefix> --trusted-proxies a,b\n");
    exit(2);
}
if (!is_file($prefix . '/src/bootstrap.php')) {
    fwrite(STDERR, "未找到已安装的 recorder bootstrap: $prefix/src/bootstrap.php\n");
    exit(2);
}

require $prefix . '/src/bootstrap.php';

$config = Config::load($prefix);
$value = ['access.trusted_proxies' => $proxies];
$socket = (string)($config['paths']['socket'] ?? '');
$controlError = '';
if ($socket !== '' && file_exists($socket)) {
    try {
        $result = (new ControlClient($socket))->call('settings.set', ['values' => $value, 'actor' => 'install']);
        if (($result['ok'] ?? false) === true) {
            echo 'trusted_proxies applied via control: ' . implode(',', $proxies) . "\n";
            exit(0);
        }
        $controlError = (string)($result['message'] ?? 'control failed');
    } catch (\Throwable $e) {
        $controlError = $e->getMessage();
    }
}

$state = (string)($config['paths']['state'] ?? '');
if (!is_file($state)) {
    echo 'state db not present; deploy.json default will apply on first start (' . implode(',', $proxies) . ")\n";
    exit(0);
}
try {
    $store = StateStore::open($state);
    (new SettingsStore($store, $config))->setMany($value, 'install');
    echo 'trusted_proxies applied via state db: ' . implode(',', $proxies) . "\n";
    exit(0);
} catch (\Throwable $e) {
    $detail = $e->getMessage();
    if ($controlError !== '') {
        $detail .= ' (control: ' . $controlError . ')';
    }
    fwrite(STDERR, 'apply trusted_proxies failed: ' . $detail . "\n");
    exit(1);
}
