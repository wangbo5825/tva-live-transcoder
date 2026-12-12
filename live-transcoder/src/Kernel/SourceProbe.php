<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 源可用性探测（T3-06）。
 *
 * 按协议做最小但真实的握手，不使用 ffprobe（避免拉流与转码开销）：
 * - RTSP：TCP 建连 + OPTIONS 200 + DESCRIBE 200 + SDP 含 m=video/audio
 * - RTMP：TCP 建连 + C0/C1 握手 + S0 首字节 0x03
 * - HLS：HTTP 2xx + 正文含 #EXTM3U（且出现 #EXTINF/#EXT-X-TARGETDURATION）
 * - HTTP-TS/FLV：HTTP 2xx + 实际读到 >= 1024 字节
 * - file：存在且 size>0；FIFO 按可读放行
 * - udp/srt/rtp：无法无损探测，skipped=true 且 ok=true
 *
 * 全部使用非阻塞 socket + 严格 deadline；单次探测不超过预算。
 */
final class SourceProbe
{
    public const DEFAULT_BUDGET_MS = 2000;
    private const HTTP_BYTES = 1024;

    /**
     * @return array{ok:bool,skipped:bool,protocol:string,ms:int,reason:string}
     */
    public function probe(string $url, ?string $protocol = null, ?int $budgetMs = null): array
    {
        $started = microtime(true);
        $budget = max(50, $budgetMs ?? self::DEFAULT_BUDGET_MS);
        $protocol = $this->normalizeProtocol($url, $protocol);
        $result = match ($protocol) {
            'rtsp' => $this->probeRtsp($url, $budget),
            'rtmp' => $this->probeRtmp($url, $budget),
            'hls' => $this->probeHttp($url, $budget, true),
            'http', 'https', 'http-ts', 'http-flv' => $this->probeHttp($url, $budget, false),
            'file' => $this->probeFile($url),
            'udp', 'srt', 'rtp', 'multicast' => ['ok' => true, 'skipped' => true, 'reason' => '该协议无法无损探测，按可用处理'],
            default => ['ok' => false, 'skipped' => false, 'reason' => '不支持的协议: ' . $protocol],
        };
        return [
            'ok' => (bool)$result['ok'],
            'skipped' => (bool)($result['skipped'] ?? false),
            'protocol' => $protocol,
            'ms' => (int)round((microtime(true) - $started) * 1000),
            'reason' => (string)($result['reason'] ?? ''),
        ];
    }

    public function normalizeProtocol(string $url, ?string $hint = null): string
    {
        $hint = strtolower(trim((string)$hint));
        if ($hint !== '' && $hint !== 'auto') {
            $hint = match ($hint) {
                'rtsp' => 'rtsp',
                'rtmp', 'rtmps' => 'rtmp',
                'hls', 'm3u8' => 'hls',
                'http', 'https' => 'http',
                'udp' => 'udp',
                'srt' => 'srt',
                'rtp' => 'rtp',
                'file', 'local' => 'file',
                default => $hint,
            };
            if ($hint === 'http' && preg_match('/\.m3u8(\?|$)/i', $url) === 1) {
                return 'hls';
            }
            return $hint;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        return match (true) {
            $scheme === 'rtsp', $scheme === 'rtsps' => 'rtsp',
            $scheme === 'rtmp', $scheme === 'rtmps' => 'rtmp',
            $scheme === 'udp' => 'udp',
            $scheme === 'srt' => 'srt',
            $scheme === 'rtp' => 'rtp',
            $scheme === 'file', $scheme === '' => 'file',
            str_contains($url, '.m3u8') => 'hls',
            default => 'http',
        };
    }

    /**
     * @return array{ok:bool,skipped?:bool,reason:string}
     */
    private function probeRtsp(string $url, int $budgetMs): array
    {
        $parts = parse_url($url);
        $host = (string)($parts['host'] ?? '');
        $port = (int)($parts['port'] ?? 554);
        if ($host === '') {
            return ['ok' => false, 'reason' => 'RTSP 地址缺少主机'];
        }
        $socket = $this->connect($host, $port, $budgetMs);
        if ($socket === null) {
            return ['ok' => false, 'reason' => 'TCP 连接失败'];
        }
        try {
            $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $base = 'rtsp://' . $host . ':' . $port . $path;
            $options = $this->rtspRequest($socket, "OPTIONS {$base} RTSP/1.0\r\nCSeq: 1\r\nUser-Agent: streaming2026\r\n\r\n", $budgetMs);
            if ($options === null || preg_match('#^RTSP/\d\.\d\s+200#', $options) !== 1) {
                return ['ok' => false, 'reason' => 'OPTIONS 未返回 200'];
            }
            $describe = $this->rtspRequest(
                $socket,
                "DESCRIBE {$base} RTSP/1.0\r\nCSeq: 2\r\nAccept: application/sdp\r\nUser-Agent: streaming2026\r\n\r\n",
                $budgetMs
            );
            if ($describe === null || preg_match('#^RTSP/\d\.\d\s+200#', $describe) !== 1) {
                return ['ok' => false, 'reason' => 'DESCRIBE 未返回 200'];
            }
            if (preg_match('/^m=(video|audio)/mi', $describe) !== 1) {
                return ['ok' => false, 'reason' => 'SDP 中没有音视频轨道'];
            }
            return ['ok' => true, 'reason' => ''];
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     */
    private function rtspRequest($socket, string $payload, int $budgetMs): ?string
    {
        if (@fwrite($socket, $payload) === false) {
            return null;
        }
        $deadline = microtime(true) + $budgetMs / 1000;
        $buffer = '';
        while (microtime(true) < $deadline) {
            $chunk = @fread($socket, 8192);
            if ($chunk === false) {
                return null;
            }
            if ($chunk !== '') {
                $buffer .= $chunk;
                // 头部收完且 SDP 正文（若有）也到齐即可返回。
                if (str_contains($buffer, "\r\n\r\n")) {
                    if (preg_match('/Content-Length:\s*(\d+)/i', $buffer, $m) !== 1) {
                        return $buffer;
                    }
                    $headerEnd = strpos($buffer, "\r\n\r\n") + 4;
                    if (strlen($buffer) - $headerEnd >= (int)$m[1]) {
                        return $buffer;
                    }
                }
            } else {
                $meta = stream_get_meta_data($socket);
                if (!empty($meta['timed_out']) || !empty($meta['eof'])) {
                    return $buffer !== '' ? $buffer : null;
                }
                usleep(20000);
            }
        }
        return $buffer !== '' ? $buffer : null;
    }

    /**
     * @return array{ok:bool,skipped?:bool,reason:string}
     */
    private function probeRtmp(string $url, int $budgetMs): array
    {
        $parts = parse_url($url);
        $host = (string)($parts['host'] ?? '');
        $port = (int)($parts['port'] ?? 1935);
        if ($host === '') {
            return ['ok' => false, 'reason' => 'RTMP 地址缺少主机'];
        }
        $socket = $this->connect($host, $port, $budgetMs);
        if ($socket === null) {
            return ['ok' => false, 'reason' => 'TCP 连接失败'];
        }
        try {
            // C0 = 版本 3，C1 = 1536 字节随机数。
            $c0c1 = "\x03" . random_bytes(1536);
            if (@fwrite($socket, $c0c1) === false) {
                return ['ok' => false, 'reason' => '握手写入失败'];
            }
            $deadline = microtime(true) + $budgetMs / 1000;
            $buffer = '';
            while (strlen($buffer) < 1537 && microtime(true) < $deadline) {
                $chunk = @fread($socket, 4096);
                if ($chunk === false) {
                    break;
                }
                if ($chunk !== '') {
                    $buffer .= $chunk;
                } else {
                    usleep(20000);
                }
            }
            if ($buffer === '') {
                return ['ok' => false, 'reason' => '未收到 S0'];
            }
            if (ord($buffer[0]) !== 3) {
                return ['ok' => false, 'reason' => 'S0 版本不是 3'];
            }
            return ['ok' => true, 'reason' => ''];
        } finally {
            fclose($socket);
        }
    }

    /**
     * @return array{ok:bool,skipped?:bool,reason:string}
     */
    private function probeHttp(string $url, int $budgetMs, bool $expectPlaylist): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
        $host = (string)($parts['host'] ?? '');
        if ($host === '') {
            return ['ok' => false, 'reason' => 'HTTP 地址缺少主机'];
        }
        $https = $scheme === 'https';
        $port = (int)($parts['port'] ?? ($https ? 443 : 80));
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $socket = $this->connect($host, $port, $budgetMs, $https);
        if ($socket === null) {
            return ['ok' => false, 'reason' => 'TCP 连接失败'];
        }
        try {
            $request = "GET {$path} HTTP/1.1\r\nHost: {$host}\r\nUser-Agent: streaming2026\r\n"
                . "Accept: */*\r\nConnection: close\r\nRange: bytes=0-" . (self::HTTP_BYTES * 4) . "\r\n\r\n";
            if (@fwrite($socket, $request) === false) {
                return ['ok' => false, 'reason' => '请求写入失败'];
            }
            $deadline = microtime(true) + $budgetMs / 1000;
            $buffer = '';
            while (microtime(true) < $deadline) {
                $chunk = @fread($socket, 8192);
                if ($chunk === false) {
                    break;
                }
                if ($chunk !== '') {
                    $buffer .= $chunk;
                    if (strlen($buffer) >= self::HTTP_BYTES + 64) {
                        break;
                    }
                } else {
                    $meta = stream_get_meta_data($socket);
                    if (!empty($meta['eof']) || !empty($meta['timed_out'])) {
                        break;
                    }
                    usleep(20000);
                }
            }
            if ($buffer === '') {
                return ['ok' => false, 'reason' => '无 HTTP 响应'];
            }
            if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', $buffer, $m) !== 1) {
                return ['ok' => false, 'reason' => 'HTTP 响应格式无效'];
            }
            $code = (int)$m[1];
            if ($code < 200 || $code >= 400) {
                return ['ok' => false, 'reason' => 'HTTP ' . $code];
            }
            $body = '';
            $split = strpos($buffer, "\r\n\r\n");
            if ($split !== false) {
                $body = substr($buffer, $split + 4);
            }
            if ($expectPlaylist) {
                if (!str_contains($body, '#EXTM3U')) {
                    return ['ok' => false, 'reason' => '不是 HLS 播放列表（缺 #EXTM3U）'];
                }
                if (!str_contains($body, '#EXTINF') && !str_contains($body, '#EXT-X-TARGETDURATION')
                    && !str_contains($body, '#EXT-X-STREAM-INF')) {
                    return ['ok' => false, 'reason' => '播放列表缺少切片或目标时长'];
                }
                return ['ok' => true, 'reason' => ''];
            }
            if (strlen($body) < self::HTTP_BYTES) {
                return ['ok' => false, 'reason' => '实际读到不足 ' . self::HTTP_BYTES . ' 字节'];
            }
            return ['ok' => true, 'reason' => ''];
        } finally {
            fclose($socket);
        }
    }

    /**
     * @return array{ok:bool,skipped?:bool,reason:string}
     */
    private function probeFile(string $url): array
    {
        $path = $url;
        if (str_starts_with($url, 'file://')) {
            $path = (string)substr($url, 7);
        }
        if ($path === '') {
            return ['ok' => false, 'reason' => '本地路径为空'];
        }
        if (is_dir($path)) {
            return ['ok' => false, 'reason' => '路径是目录'];
        }
        if (!file_exists($path)) {
            return ['ok' => false, 'reason' => '文件不存在'];
        }
        // FIFO/字符设备按可读放行（无法判断大小）。
        if (!is_file($path)) {
            return is_readable($path)
                ? ['ok' => true, 'reason' => '']
                : ['ok' => false, 'reason' => '文件不可读'];
        }
        return filesize($path) > 0
            ? ['ok' => true, 'reason' => '']
            : ['ok' => false, 'reason' => '文件为空'];
    }

    /**
     * @return resource|null
     */
    private function connect(string $host, int $port, int $budgetMs, bool $tls = false)
    {
        $target = ($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create($tls ? ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]] : []);
        $socket = @stream_socket_client(
            $target,
            $errno,
            $errstr,
            max(0.05, $budgetMs / 1000),
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            return null;
        }
        stream_set_blocking($socket, false);
        stream_set_timeout($socket, 0, max(50000, $budgetMs * 1000));
        return $socket;
    }
}
