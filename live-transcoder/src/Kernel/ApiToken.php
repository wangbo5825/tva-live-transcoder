<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * API 访问令牌解析（T4-50b）。
 *
 * 优先级：显式环境变量 TVA_API_TOKEN > 安装期写入的随机令牌文件 > 开发模式兜底。
 * 生产环境（未设 TVA_ENV=dev）没有令牌时返回空串，由 HTTP 层拒绝 API 鉴权，
 * 避免以可预测的默认口令对外提供 API。
 */
final class ApiToken
{
    public const DEV_TOKEN = 'dev-token';
    private const MIN_LENGTH = 8;

    /**
     * @return array{token:string,source:string}
     */
    public static function resolve(
        string $root,
        ?string $env = null,
        ?string $envToken = null,
        ?string $tokenFile = null,
    ): array {
        $env = strtolower(trim($env ?? (string)(getenv('TVA_ENV') ?: '')));
        $token = trim($envToken ?? (string)(getenv('TVA_API_TOKEN') ?: ''));
        if ($token !== '') {
            return self::validated($token, 'env');
        }

        $file = $tokenFile ?? (rtrim($root, '/\\') . '/var/state/api-token.txt');
        if (is_file($file)) {
            $fromFile = trim((string)@file_get_contents($file));
            if ($fromFile !== '') {
                return self::validated($fromFile, 'file');
            }
        }

        if (self::isDev($env)) {
            return ['token' => self::DEV_TOKEN, 'source' => 'dev'];
        }

        return ['token' => '', 'source' => 'missing'];
    }

    public static function isDev(string $env): bool
    {
        return in_array(strtolower(trim($env)), ['dev', 'development', 'local', 'test'], true);
    }

    /** 生成随机令牌（48 个十六进制字符），用于安装期与后台轮换。 */
    public static function generate(int $bytes = 24): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /**
     * 轮换令牌文件：原子写入并保持 0600，返回新令牌。
     *
     * @throws \RuntimeException 写入失败时抛出（旧文件保持不变）
     */
    public static function rotate(string $tokenFile): string
    {
        $dir = dirname($tokenFile);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建令牌目录');
        }
        $token = self::generate();
        $tmp = $tokenFile . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $token . "\n") === false) {
            throw new \RuntimeException('无法写入新令牌');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $tokenFile)) {
            @unlink($tmp);
            throw new \RuntimeException('无法替换令牌文件');
        }
        @chmod($tokenFile, 0600);
        return $token;
    }

    /**
     * 弱令牌按“未配置”处理：配置加载不能抛异常，否则一个坏 token 文件会把整个站点打成 500；
     * 由 HTTP 层拒绝 API 鉴权并提示重新生成。
     *
     * @return array{token:string,source:string}
     */
    private static function validated(string $token, string $source): array
    {
        if (strlen($token) < self::MIN_LENGTH) {
            return ['token' => '', 'source' => 'invalid'];
        }
        return ['token' => $token, 'source' => $source];
    }
}
