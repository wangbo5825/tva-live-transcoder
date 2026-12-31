<?php

declare(strict_types=1);

namespace Streaming\Control;

final class ControlUnavailable extends \RuntimeException
{
}

final class ControlClient
{
    public function __construct(private readonly string $listen) {}

    /**
     * @param float $connectTimeout 连接超时（秒）；默认 5s，轻量动作可显式缩短
     * @param int $readTimeout 读取超时（秒）；默认 30s
     * @return array<string,mixed>
     */
    public function request(
        string $action,
        array $payload = [],
        string $actor = 'cli',
        ?string $requestId = null,
        float $connectTimeout = 5.0,
        int $readTimeout = 30,
    ): array
    {
        $request = [
            'request_id' => $requestId ?? ('req_' . bin2hex(random_bytes(8))),
            'actor' => $actor,
            'action' => $action,
            'payload' => $payload,
        ];

        // 连接 5s；读取 30s：publish.apply / publish.save 会做 validate + 重启 frankenphp
        // 并等站点恢复，单次可能 5~10s，不能按普通查询的 3s 超时处理。
        $socket = @stream_socket_client($this->listen, $errno, $errstr, $connectTimeout);
        if (!is_resource($socket)) {
            throw new ControlUnavailable($errstr !== '' ? $errstr : '无法连接 transcoderd');
        }
        stream_set_timeout($socket, $readTimeout);
        $line = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (@fwrite($socket, $line) === false) {
            fclose($socket);
            throw new ControlUnavailable('写入控制 socket 失败');
        }
        $response = fgets($socket);
        fclose($socket);
        if ($response === false || trim($response) === '') {
            throw new ControlUnavailable('控制 socket 无响应');
        }
        $decoded = json_decode(trim($response), true);
        if (!is_array($decoded)) {
            throw new ControlUnavailable('控制 socket 响应无效');
        }
        return $decoded;
    }
}
