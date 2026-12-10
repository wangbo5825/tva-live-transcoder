<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 发布入口真实探针（T4-43）。
 *
 * 判定只看真实访问结果 + 本地产物新鲜度，不按频道运行状态推断：
 * - HLS：playlist 可 GET 且含切片；切片 mtime 新鲜（阈值默认 3×segment，缺省 30s）。
 * - DASH：manifest 可 GET 且非空。
 * - 文件：目标存在且持续增长。
 */
final class PublishProbe
{
    /** @var \Closure(string):array{status:int,body:string,latency_ms:float}|null */
    private readonly ?\Closure $http;
    /** @var \Closure(int):void */
    private readonly \Closure $sleeper;

    public function __construct(
        private readonly string $defaultBase = 'http://127.0.0.1:18100',
        ?\Closure $http = null,
        ?\Closure $sleeper = null,
        private readonly int $timeoutMs = 2000,
    ) {
        $this->http = $http;
        $this->sleeper = $sleeper ?? static function (int $micros): void {
            if ($micros > 0) {
                usleep($micros);
            }
        };
    }

    /**
     * @param array<string,mixed> $entry
     * @return array{state:string,reason:string,probed_at:int,http_status:?int,latency_ms:?int}
     */
    public function probe(array $entry): array
    {
        $probedAt = time();
        $kind = strtoupper((string)($entry['kind'] ?? 'HLS'));
        $mode = (string)($entry['mode'] ?? '');
        $url = $this->entryUrl($entry);
        $target = (string)($entry['target'] ?? '');

        if ($mode === 'none' || $url === '') {
            return $this->result('unpublished', '未配置发布入口', $probedAt, null, null);
        }

        if ($kind === 'FILE') {
            return $this->probeFile($target, $probedAt);
        }

        [$status, $body, $latency] = $this->fetch($url);
        if ($status <= 0) {
            return $this->result('invalid', '入口不可访问（连接失败或超时）', $probedAt, null, null);
        }
        if ($status !== 200) {
            return $this->result('invalid', '入口不可访问（HTTP ' . $status . '）', $probedAt, $status, $latency);
        }

        if ($kind === 'DASH') {
            if (trim($body) === '') {
                return $this->result('invalid', 'manifest 为空', $probedAt, $status, $latency);
            }
            return $this->result('valid', 'manifest 可访问且非空', $probedAt, $status, $latency);
        }

        return $this->probeHls($body, $target, (string)($entry['segment'] ?? ''), $probedAt, $status, $latency);
    }

    /**
     * @return array{state:string,reason:string,probed_at:int,http_status:?int,latency_ms:?int}
     */
    private function probeHls(string $body, string $target, string $segment, int $probedAt, int $status, float $latency): array
    {
        $segments = 0;
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $segments++;
            }
        }
        if ($segments === 0) {
            return $this->result('invalid', 'playlist 可访问但没有切片', $probedAt, $status, $latency);
        }

        $threshold = 30;
        if (preg_match('/^\d+$/', $segment) === 1 && (int)$segment > 0) {
            $threshold = (int)$segment * 3;
        }
        $mtime = $this->newestMtime($target);
        if ($mtime === null) {
            // 无法读取本地目录时，退化为“playlist 可访问且有切片”，并在原因里说明。
            return $this->result('valid', 'playlist 可访问（本地目录不可读，未判新鲜度）', $probedAt, $status, $latency);
        }
        $age = $probedAt - $mtime;
        if ($age > $threshold) {
            return $this->result('invalid', '切片已过期（' . $age . 's > ' . $threshold . 's）', $probedAt, $status, $latency);
        }
        return $this->result('valid', 'playlist 可访问，切片新鲜（' . $age . 's）', $probedAt, $status, $latency);
    }

    /**
     * @return array{state:string,reason:string,probed_at:int,http_status:?int,latency_ms:?int}
     */
    private function probeFile(string $target, int $probedAt): array
    {
        if ($target === '' || !is_file($target)) {
            return $this->result('invalid', '目标文件不存在', $probedAt, null, null);
        }
        $size = (int)@filesize($target);
        ($this->sleeper)(200000);
        clearstatcache(true, $target);
        $after = (int)@filesize($target);
        if ($size <= 0) {
            return $this->result('invalid', '目标文件为空', $probedAt, null, null);
        }
        if ($after <= $size) {
            return $this->result('invalid', '目标文件未增长', $probedAt, null, null);
        }
        return $this->result('valid', '目标文件持续增长', $probedAt, null, null);
    }

    /**
     * @param array<string,mixed> $entry
     */
    private function entryUrl(array $entry): string
    {
        $url = (string)($entry['url'] ?? '');
        if ($url === '') {
            return '';
        }
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }
        $host = '127.0.0.1';
        $port = (int)($entry['port'] ?? 0);
        if (($entry['mode'] ?? '') === 'dedicated-port' && $port > 0) {
            $base = 'http://' . $host . ':' . $port;
        } else {
            $base = $this->defaultBase;
        }
        return rtrim($base, '/') . '/' . ltrim($url, '/');
    }

    /**
     * 本地产物最新 mtime（playlist 与切片）。
     */
    private function newestMtime(string $dir): ?int
    {
        if ($dir === '' || !is_dir($dir)) {
            return null;
        }
        $newest = 0;
        foreach (glob(rtrim($dir, '/\\') . '/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mtime = (int)@filemtime($file);
            if ($mtime > $newest) {
                $newest = $mtime;
            }
        }
        return $newest > 0 ? $newest : null;
    }

    /**
     * @return array{0:int,1:string,2:float}
     */
    private function fetch(string $url): array
    {
        if ($this->http !== null) {
            $result = ($this->http)($url);
            return [(int)($result['status'] ?? 0), (string)($result['body'] ?? ''), (float)($result['latency_ms'] ?? 0)];
        }
        $timeout = max(1, (int)ceil($this->timeoutMs / 1000));
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'header' => "User-Agent: tva-probe\r\n",
        ]]);
        $started = microtime(true);
        $body = @file_get_contents($url, false, $ctx);
        $latency = round((microtime(true) - $started) * 1000, 1);
        if ($body === false) {
            return [0, '', $latency];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return [$status, $body, $latency];
    }

    /**
     * @return array{state:string,reason:string,probed_at:int,http_status:?int,latency_ms:?int}
     */
    private function result(string $state, string $reason, int $probedAt, ?int $httpStatus, float|int|null $latency): array
    {
        return [
            'state' => $state,
            'reason' => $reason,
            'probed_at' => $probedAt,
            'http_status' => $httpStatus,
            'latency_ms' => $latency === null ? null : (int)round((float)$latency),
        ];
    }
}
