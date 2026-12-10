<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

final class ProfileRegistry
{
    public function __construct(private readonly string $baseDir) {}

    /**
     * @return array<string,mixed>
     */
    public function resolve(string $reference): array
    {
        [$name, $version] = $this->splitReference($reference);
        if ($name === '') {
            throw new \RuntimeException('编码参数名称不能为空');
        }

        $version ??= $this->latestVersion($name);
        if ($version === null) {
            throw new \RuntimeException("编码参数不存在: {$name}");
        }

        $file = $this->file($name, $version);
        if (!is_file($file)) {
            throw new \RuntimeException("编码参数版本不存在: {$name}@{$version}");
        }

        $raw = (string)file_get_contents($file);
        $profile = json_decode($raw, true);
        if (!is_array($profile)) {
            throw new \RuntimeException("编码参数 JSON 无效: {$name}@{$version}");
        }

        $profile['name'] = $name;
        $profile['version'] = $version;
        $profile['reference'] = "{$name}@{$version}";
        $profile['digest'] = hash('sha256', $raw);
        $profile['latest'] = $this->latestVersion($name);
        return $profile;
    }

    public function latestVersion(string $name): ?int
    {
        $versions = $this->versions($name);
        return $versions === [] ? null : max($versions);
    }

    /**
     * @return list<int>
     */
    public function versions(string $name): array
    {
        $dir = $this->baseDir . '/' . $name;
        if (!is_dir($dir)) {
            return [];
        }
        $versions = [];
        foreach (glob($dir . '/v*.json') ?: [] as $file) {
            if (preg_match('/\/v(\d+)\.json$/', $file, $m) === 1) {
                $versions[] = (int)$m[1];
            }
        }
        sort($versions);
        return $versions;
    }

    /**
     * @return list<array{name:string,latest:int,versions:list<int>}>
     */
    public function all(): array
    {
        $items = [];
        foreach (glob($this->baseDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $versions = $this->versions($name);
            if ($versions === []) {
                continue;
            }
            $items[] = ['name' => $name, 'latest' => max($versions), 'versions' => $versions];
        }
        usort($items, static fn ($a, $b) => strcmp($a['name'], $b['name']));
        return $items;
    }

    /**
     * @return array{0:string,1:?int}
     */
    private function splitReference(string $reference): array
    {
        $reference = trim($reference);
        if (preg_match('/^([a-zA-Z0-9._-]+)(?:@(\d+))?$/', $reference, $m) !== 1) {
            throw new \RuntimeException("编码参数引用无效: {$reference}");
        }
        $name = $m[1];
        $version = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
        return [$name, $version];
    }

    private function file(string $name, int $version): string
    {
        return $this->baseDir . '/' . $name . '/v' . $version . '.json';
    }
}
