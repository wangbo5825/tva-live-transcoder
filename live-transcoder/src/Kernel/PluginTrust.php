<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 插件包信任根：内置厂商公钥（公开信息，可随核心分发），用于校验 manifest 签名。
 *
 * 私钥只在维护侧保存，不进入仓库与发布包。
 */
final class PluginTrust
{
    /** 厂商插件签名公钥（RSA-2048）。 */
    public const PUBLIC_KEY_PEM = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAmVYtj+9QE18i6f4uQBGn
aLXAcOMj2xHh1dWGPQFs39dKKK7DKoNIJykhPwcXbt7PcO0yLxxkgbhGyah5On1O
C2NkKyi4cXoFRo4BugthoYZVnBYJouBkYmLCiSbGj6+UnmziAOzxMbGWtmeNUUAq
Vs59MXiQt7r67h7+AbeN4XAJia3hvDpvIFwcvPc6rVR1qjOJrAOLj8Or1cRx/God
IMuypyKsdyA5ZZBHISyEIRhOIXeSnx9H95vbjPSiI9wCFCw418J2pxl8j9vgr92q
aWbmFaeuKB1B3MM94E3Nuz9ZSJMLHwHawZDloVuKn3Jb8v7WRvHGNurCQhvKAVZ4
0QIDAQAB
-----END PUBLIC KEY-----
PEM;

    public function __construct(private readonly ?string $publicKeyPem = null)
    {
    }

    public function publicKey(): string
    {
        return $this->publicKeyPem ?? self::PUBLIC_KEY_PEM;
    }

    /** 校验 manifest 原始字节与 base64 签名。 */
    public function verify(string $payload, string $signatureBase64): bool
    {
        $signature = base64_decode(trim($signatureBase64), true);
        if ($signature === false || $signature === '') {
            return false;
        }
        $key = openssl_pkey_get_public($this->publicKey());
        if ($key === false) {
            return false;
        }
        return openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
