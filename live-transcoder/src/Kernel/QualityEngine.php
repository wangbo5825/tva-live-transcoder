<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;
use Streaming\Infrastructure\StateStore;

final class QualityEngine
{
    /** @var array<string,int> */
    private array $lastCheck = [];

    public function __construct(
        private readonly StateStore $store,
        private readonly QualityProbe $probe,
        private readonly ConfigLoader $loader,
        private readonly string $tvlistDir,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function checkChannel(string $name): array
    {
        if (!ChannelName::isValid($name)) {
            throw new \RuntimeException("频道名不合法: {$name}");
        }
        $path = rtrim($this->tvlistDir, '/\\') . DIRECTORY_SEPARATOR . $name . '.tvlist';
        if (!is_file($path)) {
            throw new \RuntimeException("频道配置不存在: {$name}");
        }
        $config = $this->loader->loadFile($path);
        $target = $this->outputPath($config);
        if ($target === null) {
            throw new \RuntimeException("频道没有可检查的 HLS/DASH/文件输出: {$name}");
        }
        if (!$this->targetReady($target)) {
            throw new \RuntimeException("输出尚未产生切片，稍后再检查: {$target}");
        }
        return $this->checkPath($config->name, $target);
    }

    /**
     * 输出就绪判定：HLS/DASH 目录必须已有 playlist 且至少引用一个切片，否则视为尚未就绪。
     */
    private function targetReady(string $target): bool
    {
        if (!is_dir($target)) {
            return is_file($target) && (int)@filesize($target) > 0;
        }
        $base = rtrim($target, '/\\');
        foreach (['playlist.m3u8', 'master.m3u8', 'index.m3u8'] as $name) {
            $playlist = $base . DIRECTORY_SEPARATOR . $name;
            if (is_file($playlist)) {
                $raw = (string)@file_get_contents($playlist);
                return preg_match('/\.ts(?:\?|$)/m', $raw) === 1;
            }
        }
        $mpd = $base . DIRECTORY_SEPARATOR . 'manifest.mpd';
        if (is_file($mpd)) {
            return (int)@filesize($mpd) > 0;
        }
        return false;
    }

    /**
     * @return array<string,mixed>
     */
    public function checkPath(string $channel, string $target): array
    {
        $result = $this->probe->check($target);
        $this->store->addQualitySample($channel, $target, (bool)$result['ok'], $result['checks'], (string)$result['detail']);
        if (!$result['ok']) {
            $this->store->addEvent(null, $channel, 'quality.failed', null, null, 'quality.failed', (string)$result['detail']);
        }
        return $result;
    }

    /**
     * @return array{checked:int,failed:int,skipped:int}
     */
    public function checkAll(): array
    {
        $checked = 0;
        $failed = 0;
        $skipped = 0;
        $now = time();

        foreach (ChannelName::tvlistFiles($this->tvlistDir) as $file) {
            try {
                $config = $this->loader->loadFile($file);
            } catch (\Throwable $e) {
                $skipped++;
                continue;
            }
            if (!(bool)$config->get('quality.enabled', false)) {
                $skipped++;
                continue;
            }
            $state = $this->store->getChannel($config->name);
            if ($state === null || ($state['desired_state'] ?? 'off') !== 'on') {
                $skipped++;
                continue;
            }
            // T6-02：按需频道空闲时输出目录是上一次的旧切片，不能拿它做质量判定（会误报 quality.failed）。
            if ((string)($state['observed_state'] ?? '') === 'IDLE') {
                $skipped++;
                continue;
            }
            $interval = $this->durationToSeconds((string)$config->get('quality.interval', '300s'), 300);
            $last = $this->lastCheck[$config->name] ?? 0;
            if ($now - $last < $interval) {
                continue;
            }
            $target = $this->outputPath($config);
            if ($target === null) {
                $skipped++;
                continue;
            }
            // 输出还没产生切片时不做检查，避免冷启动期误报 quality.failed。
            if (!$this->targetReady($target)) {
                $skipped++;
                continue;
            }
            $this->lastCheck[$config->name] = $now;
            $result = $this->checkPath($config->name, $target);
            $checked++;
            if (!$result['ok']) {
                $failed++;
            }
        }

        return ['checked' => $checked, 'failed' => $failed, 'skipped' => $skipped];
    }

    private function outputPath(ChannelConfig $config): ?string
    {
        $outputs = $config->get('outputs', []);
        if (!is_array($outputs)) {
            return null;
        }
        foreach ($outputs as $output) {
            if (!is_array($output)) {
                continue;
            }
            $type = (string)($output['type'] ?? '');
            if (!in_array($type, ['hls', 'dash', 'file'], true)) {
                continue;
            }
            $path = trim((string)($output['path'] ?? ''));
            if ($path !== '') {
                return $path;
            }
            $target = trim((string)($output['url'] ?? ''));
            if ($target !== '') {
                return $target;
            }
        }
        return null;
    }

    private function durationToSeconds(string $value, int $default): int
    {
        if (preg_match('/^(\d+)([smhd])$/', $value, $m) !== 1) {
            return $default;
        }
        $n = (int)$m[1];
        return match ($m[2]) {
            's' => $n,
            'm' => $n * 60,
            'h' => $n * 3600,
            'd' => $n * 86400,
            default => $default,
        };
    }
}
