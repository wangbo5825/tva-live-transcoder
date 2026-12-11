<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\RuntimeContext;
use Streaming\Infrastructure\StateStore;

/**
 * doctor 诊断信息（T4-48/T4-19）：CLI、系统页诊断与诊断包共用同一份数据与文本行。
 */
final class DoctorReport
{
    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function collect(
        array $config,
        ?RuntimeContext $context,
        StateStore $store,
        ?ExtensionRegistry $extensions = null,
    ): array {
        $root = rtrim((string)($config['paths']['root'] ?? ''), '/\\');
        $version = '';
        if ($root !== '' && is_file($root . '/VERSION')) {
            $version = trim((string)@file_get_contents($root . '/VERSION'));
        }
        return [
            'version' => $version,
            'edition' => Edition::value(),
            'ffmpeg' => (string)($config['ffmpeg'] ?? ''),
            'ffprobe' => (string)($config['ffprobe'] ?? ''),
            'socket' => (string)($config['control']['listen'] ?? ''),
            'capabilities' => $context?->capabilities?->summary() ?? ['available' => false],
            'state' => $store->healthCheck(),
            'tools' => App::streamTools($config)->describe(),
            'extensions' => $extensions?->loaded() ?? [],
            'extension_lines' => $extensions?->doctorLines() ?? [],
        ];
    }

    /**
     * @param array<string,mixed> $data
     * @return list<string>
     */
    public static function lines(array $data): array
    {
        $lines = [];
        if (($data['version'] ?? '') !== '') {
            $lines[] = 'version: ' . (string)$data['version'] . ' (' . (string)($data['edition'] ?? '') . ')';
        }
        $lines[] = 'ffmpeg: ' . (string)($data['ffmpeg'] ?? '');
        $lines[] = 'ffprobe: ' . (string)($data['ffprobe'] ?? '');
        $lines[] = 'socket: ' . (string)($data['socket'] ?? '');
        foreach ((array)($data['tools'] ?? []) as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $state = ($tool['available'] ?? false) ? 'ok' : 'unavailable';
            $detail = (string)($tool['version'] ?? '') !== '' ? (string)$tool['version'] : (string)($tool['note'] ?? '');
            $path = (string)($tool['path'] ?? '');
            $lines[] = 'tool.' . (string)($tool['key'] ?? '') . ': ' . ($path !== '' ? $path : '(未配置)')
                . ' [' . $state . ']' . ($detail !== '' ? ' ' . $detail : '');
        }
        foreach ((array)($data['extension_lines'] ?? []) as $line) {
            if (is_scalar($line)) {
                $lines[] = (string)$line;
            }
        }
        $lines[] = 'capabilities: ' . json_encode($data['capabilities'] ?? [], JSON_UNESCAPED_SLASHES);
        $lines[] = 'state: ' . json_encode($data['state'] ?? [], JSON_UNESCAPED_SLASHES);
        return $lines;
    }
}
