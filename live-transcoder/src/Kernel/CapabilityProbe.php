<?php

declare(strict_types=1);

namespace Streaming\Kernel;

final class CapabilityProbe
{
    public function __construct(
        private readonly string $ffmpeg,
        private readonly ?string $cacheFile = null,
        private readonly int $cacheTtl = 3600,
    ) {}

    public function probe(bool $refresh = false): CapabilityIndex
    {
        if (!$refresh && $this->cacheFile !== null && is_file($this->cacheFile)) {
            $age = time() - (int)filemtime($this->cacheFile);
            if ($age >= 0 && $age < $this->cacheTtl) {
                $cached = json_decode((string)file_get_contents($this->cacheFile), true);
                if (is_array($cached)) {
                    return $this->fromArray($cached);
                }
            }
        }

        $index = $this->runProbe();
        if ($this->cacheFile !== null && $index->available) {
            $dir = dirname($this->cacheFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            @file_put_contents($this->cacheFile, json_encode($this->toArray($index), JSON_PRETTY_PRINT));
        }
        return $index;
    }

    private function runProbe(): CapabilityIndex
    {
        $versionResult = $this->run([$this->ffmpeg, '-version']);
        if ($versionResult['code'] !== 0) {
            return new CapabilityIndex(
                version: '',
                available: false,
                error: trim($versionResult['stderr']) !== '' ? trim($versionResult['stderr']) : 'ffmpeg 不可用',
            );
        }

        $versionLine = strtok($versionResult['stdout'], "\n") ?: '';
        $encoders = $this->parseEncoders($this->run([$this->ffmpeg, '-hide_banner', '-encoders'])['stdout']);
        $filters = $this->parseNames($this->run([$this->ffmpeg, '-hide_banner', '-filters'])['stdout'], 1);
        $protocols = $this->parseProtocols($this->run([$this->ffmpeg, '-hide_banner', '-protocols'])['stdout']);
        $muxers = $this->parseNames($this->run([$this->ffmpeg, '-hide_banner', '-muxers'])['stdout'], 1);
        $demuxers = $this->parseNames($this->run([$this->ffmpeg, '-hide_banner', '-demuxers'])['stdout'], 1);

        return new CapabilityIndex(
            encoders: $encoders,
            filters: $filters,
            protocols: $protocols,
            muxers: $muxers,
            demuxers: $demuxers,
            version: trim($versionLine),
            available: true,
        );
    }

    /**
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function run(array $argv): array
    {
        if (($argv[0] ?? '') === '') {
            return ['code' => 127, 'stdout' => '', 'stderr' => '未配置转码引擎路径'];
        }
        $descriptors = [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['code' => 127, 'stdout' => '', 'stderr' => '无法执行 ffmpeg'];
        }
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @return array<string,true>
     */
    private function parseEncoders(string $output): array
    {
        $names = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*[VAS][A-Z.]{5}\s+(\S+)/', $line, $m) === 1) {
                $names[$m[1]] = true;
            }
        }
        return $names;
    }

    /**
     * @return array<string,true>
     */
    private function parseProtocols(string $output): array
    {
        $names = [];
        $section = '';
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_ends_with($trimmed, ':')) {
                $section = strtolower(rtrim($trimmed, ':'));
                continue;
            }
            if ($section === 'input' || $section === 'output') {
                foreach (preg_split('/\s+/', $trimmed) ?: [] as $name) {
                    if ($name !== '') {
                        $names[$name] = true;
                    }
                }
            }
        }
        return $names;
    }

    /**
     * @return array<string,true>
     */
    private function parseNames(string $output, int $column): array
    {
        $names = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*[A-Z.]+\s+(\S+)/', $line, $m) === 1) {
                $names[$m[1]] = true;
            }
        }
        return $names;
    }

    private function toArray(CapabilityIndex $index): array
    {
        return [
            'encoders' => array_keys($index->encoders),
            'filters' => array_keys($index->filters),
            'protocols' => array_keys($index->protocols),
            'muxers' => array_keys($index->muxers),
            'demuxers' => array_keys($index->demuxers),
            'version' => $index->version,
            'available' => $index->available,
            'error' => $index->error,
        ];
    }

    private function fromArray(array $data): CapabilityIndex
    {
        $toMap = static function (array $list): array {
            $out = [];
            foreach ($list as $item) {
                if (is_string($item)) {
                    $out[$item] = true;
                }
            }
            return $out;
        };
        return new CapabilityIndex(
            encoders: $toMap($data['encoders'] ?? []),
            filters: $toMap($data['filters'] ?? []),
            protocols: $toMap($data['protocols'] ?? []),
            muxers: $toMap($data['muxers'] ?? []),
            demuxers: $toMap($data['demuxers'] ?? []),
            version: (string)($data['version'] ?? ''),
            available: (bool)($data['available'] ?? false),
            error: (string)($data['error'] ?? ''),
        );
    }
}
