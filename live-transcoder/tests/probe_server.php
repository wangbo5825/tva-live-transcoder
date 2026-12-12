<?php

declare(strict_types=1);

/**
 * 协议探测测试桩（仅测试使用）：在同一端口上按首个请求内容模拟 RTSP / RTMP / HTTP。
 *
 * 环境变量：TVA_TEST_PROBE_PORT。
 * - 首行以 "OPTIONS " 开头 → RTSP：200，DESCRIBE 返回含 m=video 的 SDP
 * - 首字节 0x03（RTMP C0）→ 回 S0=0x03 + 1536 字节
 * - 首行以 "GET " 开头 → HTTP：*.m3u8 回 HLS 播放列表，其余回 4096 字节二进制
 */

$port = (int)getenv('TVA_TEST_PROBE_PORT');
if ($port <= 0) {
    fwrite(STDERR, "probe stub: missing TVA_TEST_PROBE_PORT\n");
    exit(1);
}
$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if (!is_resource($server)) {
    fwrite(STDERR, "probe stub: listen failed: {$errstr}\n");
    exit(1);
}
$deadline = microtime(true) + 180;
while (microtime(true) < $deadline) {
    $client = @stream_socket_accept($server, 1);
    if (!is_resource($client)) {
        continue;
    }
    stream_set_timeout($client, 2);
    $first = (string)fread($client, 64);
    if ($first === '') {
        fclose($client);
        continue;
    }
    if (str_starts_with($first, 'OPTIONS ')) {
        fwrite($client, "RTSP/1.0 200 OK\r\nCSeq: 1\r\nPublic: OPTIONS, DESCRIBE, SETUP, PLAY\r\n\r\n");
        // 等下一段请求（DESCRIBE）；OPTIONS 的头部可能已经在首块里，不能据此提前退出。
        $second = '';
        $deadline2 = microtime(true) + 2;
        while (!str_contains($second, 'DESCRIBE ') && microtime(true) < $deadline2) {
            $chunk = (string)fread($client, 4096);
            if ($chunk === '') {
                usleep(20000);
                continue;
            }
            $second .= $chunk;
        }
        if (str_contains($second, 'DESCRIBE ')) {
            $sdp = "v=0\r\no=- 0 0 IN IP4 127.0.0.1\r\ns=test\r\nm=video 0 RTP/AVP 96\r\nm=audio 0 RTP/AVP 97\r\n";
            fwrite($client, "RTSP/1.0 200 OK\r\nCSeq: 2\r\nContent-Type: application/sdp\r\nContent-Length: " . strlen($sdp) . "\r\n\r\n" . $sdp);
        }
    } elseif (ord($first[0]) === 3) {
        // RTMP：S0 + S1 + S2
        fwrite($client, "\x03" . str_repeat("\x00", 1536) . str_repeat("\x00", 1536));
    } elseif (str_starts_with($first, 'GET ')) {
        $path = strtok(substr($first, 4), ' ') ?: '/';
        if (str_contains($path, '.m3u8')) {
            $body = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:2\n#EXTINF:2.0,\nseg1.ts\n";
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/vnd.apple.mpegurl\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
        } else {
            $body = str_repeat("\x47", 4096);
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: video/mp2t\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
        }
    } else {
        fwrite($client, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\n\r\n");
    }
    fclose($client);
}
fclose($server);
