<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;

final class ConfigLoader
{
    public function loadFile(string $path): ChannelConfig
    {
        $name = basename($path, '.tvlist');
        if (!ChannelName::isValid($name)) {
            throw new \RuntimeException(
                '频道文件名不合法（仅允许字母、数字、点、下划线、短横线，以字母或数字开头，最长 128 字符）: ' . basename($path)
            );
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("无法读取配置: {$path}");
        }
        return $this->loadString($raw, $name, $path);
    }

    public function loadString(string $raw, string $name, string $path = ''): ChannelConfig
    {
        $data = [];
        $bareInputs = [];
        $lines = preg_split('/\r\n|\n|\r/', $raw) ?: [];

        foreach ($lines as $lineNo => $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '//')) {
                continue;
            }

            if (str_starts_with($trimmed, '#')) {
                $body = trim(substr($trimmed, 1));
                if ($body === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $body, 2) ?: [];
                $key = trim($parts[0]);
                $value = isset($parts[1]) ? trim($parts[1]) : null;

                if ($key === 'type') {
                    $data['type'] = (string)$value;
                    continue;
                }

                $this->setPath($data, $key, $value === null ? true : $this->parseValue($value, $key));
                continue;
            }

            $bareInputs[] = ['url' => $trimmed];
        }

        if ($bareInputs !== []) {
            $existing = is_array($data['inputs'] ?? null) ? $data['inputs'] : [];
            $data['inputs'] = array_merge($existing, $bareInputs);
        }

        $type = isset($data['type']) && is_string($data['type']) ? $data['type'] : '';
        // 2026-12-25（QA）：频道级发布策略只接受 auto/none；非法值不能被静默当成 auto。
        if (is_array($data['publish'] ?? null) && array_key_exists('policy', $data['publish'])) {
            $policy = $data['publish']['policy'];
            if (!is_string($policy) || !in_array(trim($policy), ['auto', 'none'], true)) {
                throw new \RuntimeException('publish.policy 只能是 auto 或 none');
            }
        }
        // T4-85：描述仅展示与备注，不参与配置摘要判定（只改描述不触发重启）。
        $digestData = $data;
        unset($digestData['description']);
        $digest = hash('sha256', json_encode(
            $this->normalize($digestData),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) ?: '');

        return new ChannelConfig($name, $type, $path, $raw, $data, $digest);
    }

    private function parseValue(string $value, string $key = ''): mixed
    {
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($value, 1, -1);
            }
        }

        // 该字段的合法值是 "off"/"on"/"0" 字符串，不能按布尔值或整数解析。
        // T4-77：log.fullOutput 的 inherit/true/false 与 log.ffmpegLevel 的 inherit/具体级别也按字符串保留。
        if (in_array($key, ['lifecycle.restartInterval', 'lifecycle.onDemand', 'preview.retention', 'hls.initTime', 'storage.maxAge', 'log.ffmpegLevel', 'log.fullOutput'], true)) {
            return $value;
        }
        // T4-85：描述为自由文本（即使内容是数字/布尔字样也原样保留）。
        if ($key === 'description') {
            return $value;
        }

        $lower = strtolower($value);
        if (in_array($lower, ['true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($lower, ['false', 'no', 'off'], true)) {
            return false;
        }
        if ($lower === 'null') {
            return null;
        }

        if (preg_match('/^-?\d+$/', $value) === 1) {
            return (int)$value;
        }
        if (is_numeric($value)) {
            return (float)$value;
        }

        $first = $value[0];
        if ($first === '[' || $first === '{') {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $value;
    }

    private function setPath(array &$target, string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $ref = &$target;
        foreach ($parts as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }

    private function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->normalize($item), $value);
        }
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->normalize($item);
        }
        return $value;
    }
}
