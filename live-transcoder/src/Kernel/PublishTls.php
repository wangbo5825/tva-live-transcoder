<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 2026-12-28：服务访问默认本地自签证书（固定文件 var/state/tls/internal-{cert,key}.pem，管理员可手工替换）。
 *
 * 新口径已移除证书管理（publish.tls 配置/UI/预检）；当前生产仅调用 ensureInternalCertificate()
 * 为固定 18443 站点提供默认证书。以下 mode 推导/check()/normalize() 等证书管理方法保留为历史代码，
 * 不再被控制面或页面调用，后续可另行清理。
 */
final class PublishTlsException extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}

final class PublishTls
{
    public const DEFAULT_HTTPS_PORT = 18443;

    public function __construct()
    {
    }

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'mode' => 'internal',
            'mode_reason' => '未填写证书与域名，使用内部证书',
            'https_port' => self::DEFAULT_HTTPS_PORT,
            'http_port' => 0,
            'domain' => '',
            'email' => '',
            'cert' => '',
            'key' => '',
            'hsts' => false,
        ];
    }

    /**
     * 已保存设置读取：缺省补齐，并始终按当前输入重算 mode/mode_reason（不信任存储值）。
     *
     * @param mixed $stored
     * @return array<string,mixed>
     */
    public static function resolveStored($stored): array
    {
        $tls = self::defaults();
        if (is_array($stored)) {
            foreach (['https_port', 'http_port'] as $key) {
                if (array_key_exists($key, $stored) && is_numeric($stored[$key])) {
                    $tls[$key] = (int)$stored[$key];
                }
            }
            foreach (['domain', 'email', 'cert', 'key'] as $key) {
                if (array_key_exists($key, $stored) && is_string($stored[$key])) {
                    $tls[$key] = trim($stored[$key]);
                }
            }
            if (array_key_exists('hsts', $stored)) {
                $tls['hsts'] = filter_var($stored['hsts'], FILTER_VALIDATE_BOOLEAN);
            }
        }
        $derived = self::deriveMode($tls['cert'], $tls['key'], $tls['domain']);
        $tls['mode'] = $derived['mode'];
        $tls['mode_reason'] = $derived['reason'];
        return $tls;
    }

    /**
     * 2026-12-28：internal 模式生成本地自签 SAN 证书，保证 catch-all `https://:18443` 也能 TLS 握手。
     * Caddy `tls internal` 对无主机名 catch-all 站点不会签发 leaf 证书（no certificate available）。
     *
     * @param array<string,mixed> $appConfig
     * @return array{ok:bool,cert:string,key:string,generated:bool,reason:string,sans:list<string>}
     */
    public static function ensureInternalCertificate(array $appConfig): array
    {
        $dir = self::internalCertDir($appConfig);
        if ($dir === '') {
            return ['ok' => false, 'cert' => '', 'key' => '', 'generated' => false, 'reason' => '无法确定内部证书存储目录', 'sans' => []];
        }
        $certPath = $dir . '/internal-cert.pem';
        $keyPath = $dir . '/internal-key.pem';
        $sans = self::internalCertSans($appConfig);
        if (self::internalCertUsable($certPath, $keyPath, $sans)) {
            @chmod($dir, 0700);
            @chmod($certPath, 0644);
            @chmod($keyPath, 0600);
            return ['ok' => true, 'cert' => $certPath, 'key' => $keyPath, 'generated' => false, 'reason' => '', 'sans' => $sans];
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return ['ok' => false, 'cert' => '', 'key' => '', 'generated' => false, 'reason' => '无法创建内部证书目录: ' . $dir, 'sans' => $sans];
        }
        @chmod($dir, 0700);
        $sanLine = implode(',', $sans);
        $confPath = $dir . '/.openssl-' . bin2hex(random_bytes(4)) . '.cnf';
        $conf = "[req]\n"
            . "distinguished_name=dn\n"
            . "x509_extensions=v3\n"
            . "prompt=no\n"
            . "[dn]\n"
            . "CN=localhost\n"
            . "[v3]\n"
            . "subjectAltName={$sanLine}\n"
            . "basicConstraints=CA:FALSE\n"
            . "keyUsage=digitalSignature,keyEncipherment\n"
            . "extendedKeyUsage=serverAuth\n";
        if (@file_put_contents($confPath, $conf) === false) {
            return ['ok' => false, 'cert' => '', 'key' => '', 'generated' => false, 'reason' => '无法写入证书配置', 'sans' => $sans];
        }
        @chmod($confPath, 0600);
        $certTmp = $dir . '/.cert-' . bin2hex(random_bytes(4));
        $keyTmp = $dir . '/.key-' . bin2hex(random_bytes(4));
        $certPem = '';
        $keyPem = '';
        $generated = false;
        try {
            if (function_exists('openssl_pkey_new') && function_exists('openssl_csr_new') && function_exists('openssl_csr_sign')) {
                $key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
                $csr = $key !== false ? @openssl_csr_new(['commonName' => 'localhost'], $key, ['config' => $confPath, 'digest_alg' => 'sha256']) : false;
                $x509 = $csr !== false ? @openssl_csr_sign($csr, null, $key, 825, ['config' => $confPath, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3']) : false;
                if ($x509 !== false && $key !== false) {
                    $exported = @openssl_x509_export($x509, $certPem) && @openssl_pkey_export($key, $keyPem);
                    $generated = (bool)$exported && $certPem !== '' && $keyPem !== '';
                }
            }
            if (!$generated) {
                // 兜底：PHP 未启用 openssl 扩展时调用系统 openssl CLI（仍为 argv 直传，不经 shell）。
                $cmd = ['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', $keyTmp, '-out', $certTmp,
                    '-days', '825', '-config', $confPath, '-extensions', 'v3', '-subj', '/CN=localhost'];
                $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
                $proc = @proc_open($cmd, $descriptors, $pipes);
                if (is_resource($proc)) {
                    if (isset($pipes[0]) && is_resource($pipes[0])) {
                        fclose($pipes[0]);
                    }
                    $out = stream_get_contents($pipes[1]);
                    $err = stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    $exit = proc_close($proc);
                    $generated = $exit === 0 && is_file($certTmp) && is_file($keyTmp) && filesize($certTmp) > 0 && filesize($keyTmp) > 0;
                    if (!$generated) {
                        error_log('[publish.tls] internal cert openssl failed: exit=' . $exit . ' ' . trim((string)$err));
                    }
                }
            }
            if ($generated) {
                if ($certPem !== '' && $keyPem !== '') {
                    $generated = @file_put_contents($certTmp, $certPem) !== false && @file_put_contents($keyTmp, $keyPem) !== false;
                }
                if ($generated) {
                    @chmod($certTmp, 0644);
                    @chmod($keyTmp, 0600);
                    if (!@rename($certTmp, $certPath) || !@rename($keyTmp, $keyPath)) {
                        $generated = false;
                    }
                }
            }
        } finally {
            @unlink($confPath);
            @unlink($certTmp);
            @unlink($keyTmp);
        }
        if (!$generated) {
            return ['ok' => false, 'cert' => '', 'key' => '', 'generated' => false, 'reason' => '内部证书生成失败（请确认 openssl 或 PHP openssl 扩展可用）', 'sans' => $sans];
        }
        @chmod($certPath, 0644);
        @chmod($keyPath, 0600);
        return ['ok' => true, 'cert' => $certPath, 'key' => $keyPath, 'generated' => true, 'reason' => '', 'sans' => $sans];
    }

    /**
     * 内部证书目录：<root>/var/state/tls（权限 0700，私钥 0600，证书 0644）。
     *
     * @param array<string,mixed> $appConfig
     */
    public static function internalCertDir(array $appConfig): string
    {
        $root = rtrim((string)($appConfig['paths']['root'] ?? ''), '/\\');
        if ($root === '') {
            $state = (string)($appConfig['paths']['state'] ?? '');
            if ($state !== '') {
                $root = dirname($state);
            }
        }
        return $root === '' ? '' : $root . '/var/state/tls';
    }

    /**
     * 内部证书 SAN：localhost/回环/本机主机名与地址/可选环境或配置附加主机名。
     *
     * @param array<string,mixed> $appConfig
     * @return list<string> 形如 DNS:localhost / IP:127.0.0.1
     */
    public static function internalCertSans(array $appConfig): array
    {
        $sans = [];
        $add = static function (string $value) use (&$sans): void {
            $value = trim($value, " \t\n\r\0\x0B[]");
            if ($value === '') {
                return;
            }
            if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                $sans['IP:' . self::normalizeIp($value)] = true;
                return;
            }
            if (preg_match('/^(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(\.(?!-)[A-Za-z0-9-]{1,63}(?<!-))*$/', $value) === 1) {
                $sans['DNS:' . $value] = true;
            }
        };
        $add('localhost');
        $add('127.0.0.1');
        $add('::1');
        $hostname = gethostname();
        if (is_string($hostname) && $hostname !== '') {
            $add($hostname);
            $short = explode('.', $hostname)[0] ?? '';
            if ($short !== '') {
                $add($short);
            }
        }
        $etcHost = @file_get_contents('/etc/hostname');
        if (is_string($etcHost)) {
            $add(trim($etcHost));
        }
        // 本机接口地址：Linux /proc/net/fib_trie（含公网 IP）与 /proc/net/if_inet6。
        $fib = @file_get_contents('/proc/net/fib_trie');
        if (is_string($fib)) {
            $prev = '';
            foreach (preg_split('/\R/', $fib) ?: [] as $line) {
                if (preg_match('/\|\s*--\s+([0-9.]+)\s*$/', $line, $m) === 1) {
                    $prev = $m[1];
                }
                if (str_contains($line, '/32 host LOCAL') && $prev !== '') {
                    $add($prev);
                }
            }
        }
        $inet6 = @file_get_contents('/proc/net/if_inet6');
        if (is_string($inet6)) {
            foreach (preg_split('/\R/', $inet6) ?: [] as $line) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];
                $hex = $parts[0] ?? '';
                if (strlen($hex) !== 32 || !function_exists('inet_ntop')) {
                    continue;
                }
                $bin = @hex2bin($hex);
                $ip = $bin !== false ? @inet_ntop($bin) : false;
                if (is_string($ip) && !str_starts_with(strtolower($ip), 'fe80:')) {
                    $add($ip);
                }
            }
        }
        // 反向解析本机非回环地址（best-effort），便于覆盖公网域名。
        foreach (array_keys($sans) as $item) {
            if (!str_starts_with($item, 'IP:')) {
                continue;
            }
            $ip = substr($item, 3);
            if ($ip === '127.0.0.1' || $ip === '::1') {
                continue;
            }
            $ptr = @gethostbyaddr($ip);
            if (is_string($ptr) && $ptr !== '' && $ptr !== $ip && str_contains($ptr, '.')) {
                $add($ptr);
            }
        }
        // 可选附加 SAN：环境变量 TVA_INTERNAL_SAN 或 app 配置 publish.internal_san（逗号分隔或数组）。
        $extra = getenv('TVA_INTERNAL_SAN');
        $extraList = is_string($extra) ? explode(',', $extra) : [];
        $cfgExtra = $appConfig['publish']['internal_san'] ?? null;
        if (is_string($cfgExtra)) {
            $extraList = array_merge($extraList, explode(',', $cfgExtra));
        } elseif (is_array($cfgExtra)) {
            $extraList = array_merge($extraList, array_map('strval', $cfgExtra));
        }
        foreach ($extraList as $item) {
            $add((string)$item);
        }
        return array_values(array_keys($sans));
    }

    /**
     * 现有内部证书是否可用：文件存在、未临近过期、SAN 覆盖当前所需名称、私钥与证书匹配。
     *
     * @param list<string> $sans
     */
    private static function internalCertUsable(string $certPath, string $keyPath, array $sans): bool
    {
        if (!is_file($certPath) || !is_file($keyPath) || !is_readable($certPath) || !is_readable($keyPath)) {
            return false;
        }
        if (!function_exists('openssl_x509_parse') || !function_exists('openssl_x509_check_private_key')) {
            return false;
        }
        $certPem = (string)@file_get_contents($certPath);
        $keyPem = (string)@file_get_contents($keyPath);
        $parsed = @openssl_x509_parse($certPem);
        if (!is_array($parsed)) {
            return false;
        }
        if ((int)($parsed['validTo_time_t'] ?? 0) < time() + 7 * 86400) {
            return false;
        }
        if (@openssl_x509_check_private_key($certPem, $keyPem) !== true) {
            return false;
        }
        // 管理员可自行替换该证书：只要证书/私钥可读、未临近过期且匹配即沿用（不再强制 SAN 覆盖默认列表）。
        return true;
    }

    /** 规范化 IP 表示（IPv6 压缩形式），用于 SAN 比对避免 ::1 与 0:0:…:1 不一致。 */
    private static function normalizeIp(string $ip): string
    {
        if (function_exists('inet_pton') && function_exists('inet_ntop')) {
            $bin = @inet_pton($ip);
            if ($bin !== false) {
                $norm = @inet_ntop($bin);
                if (is_string($norm)) {
                    return $norm;
                }
            }
        }
        return $ip;
    }

    /** @return array{mode:string,reason:string} */
    public static function deriveMode(string $cert, string $key, string $domain): array
    {
        $hasCert = $cert !== '';
        $hasKey = $key !== '';
        if ($hasCert !== $hasKey) {
            return ['mode' => '', 'reason' => '证书文件与私钥文件必须同时填写'];
        }
        if ($hasCert) {
            return ['mode' => 'file', 'reason' => '已填写证书文件与私钥文件，优先使用已有证书'];
        }
        if ($domain !== '') {
            return ['mode' => 'acme', 'reason' => '已填写域名且未提供证书文件，使用公网证书（自动申请）'];
        }
        return ['mode' => 'internal', 'reason' => '未填写证书与域名，使用内部证书'];
    }

    public static function modeLabel(string $mode): string
    {
        return match ($mode) {
            'file' => '已有证书',
            'acme' => '公网证书（自动申请）',
            'internal' => '内部证书',
            default => '证书配置不完整',
        };
    }

    public static function protocolLabel(string $protocol, bool $httpsEnabled): string
    {
        if (!$httpsEnabled) {
            return 'HTTP';
        }
        return match ($protocol) {
            'redirect' => 'HTTPS 跳转',
            'https_only' => '仅 HTTPS',
            default => 'HTTP+HTTPS',
        };
    }

    /**
     * 候选 tls 输入（继承 base 后）做规范化与前置检查。
     *
     * options:
     *  - reserved_ports: list<int> 冲突端口
     *  - current_tls: array|null 当前已保存 tls（同端口视为本服务已占用）
     *  - https_port_explicit / http_port_explicit: bool（输入是否显式给出）
     *  - port_free: callable(int):bool|null
     *  - acme_supported: callable(array):bool|null
     *  - now: int 可选时间（测试用）
     *
     * @param array<string,mixed> $tls
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $options
     * @return array{ok:bool,mode:string,mode_reason:string,tls:array<string,mixed>,items:list<array<string,mixed>>}
     */
    public static function check(array $tls, array $appConfig, array $options = []): array
    {
        $items = [];
        $fail = static function (string $key, string $label, string $code, string $detail) use (&$items): void {
            $items[] = ['key' => $key, 'label' => $label, 'status' => 'fail', 'code' => $code, 'detail' => $detail];
        };
        $warn = static function (string $key, string $label, string $detail) use (&$items): void {
            $items[] = ['key' => $key, 'label' => $label, 'status' => 'warn', 'code' => '', 'detail' => $detail];
        };
        $ok = static function (string $key, string $label, string $detail = '正常') use (&$items): void {
            $items[] = ['key' => $key, 'label' => $label, 'status' => 'ok', 'code' => '', 'detail' => $detail];
        };
        $candidate = self::defaults();
        // 畸形 JSON 类型不得触发 PHP 数组转字符串告警/500：统一转成字段级 422 错误项。
        $rawHttpsIn = array_key_exists('https_port', $tls) ? $tls['https_port'] : self::DEFAULT_HTTPS_PORT;
        if (!is_scalar($rawHttpsIn) || !is_numeric($rawHttpsIn)) {
            $fail('https_port', 'HTTPS 端口', 'publish.tls.port_invalid', 'HTTPS 端口必须是数字');
            $rawHttpsIn = 0;
        }
        $rawHttpIn = array_key_exists('http_port', $tls) ? $tls['http_port'] : 0;
        if (!is_scalar($rawHttpIn) || !is_numeric($rawHttpIn)) {
            $fail('http_port', 'HTTP 端口', 'publish.tls.port_invalid', 'HTTP 端口必须是数字');
            $rawHttpIn = 0;
        }
        $candidate['https_port'] = $rawHttpsIn;
        $candidate['http_port'] = $rawHttpIn;
        $rawDomain = $tls['domain'] ?? '';
        if ($rawDomain !== null && !is_string($rawDomain)) {
            $fail('domain', '域名', 'publish.tls.domain_invalid', '域名必须是字符串');
            $rawDomain = '';
        }
        $candidate['domain'] = trim((string)$rawDomain);
        $rawEmail = $tls['email'] ?? '';
        if ($rawEmail !== null && !is_string($rawEmail)) {
            $fail('email', '联系邮箱', 'publish.tls.email_invalid', '联系邮箱必须是字符串');
            $rawEmail = '';
        }
        $candidate['email'] = trim((string)$rawEmail);
        $rawCert = $tls['cert'] ?? '';
        if ($rawCert !== null && !is_string($rawCert)) {
            $fail('cert', '证书文件', 'publish.tls.cert_invalid', '证书文件路径必须是字符串');
            $rawCert = '';
        }
        $candidate['cert'] = trim((string)$rawCert);
        $rawKey = $tls['key'] ?? '';
        if ($rawKey !== null && !is_string($rawKey)) {
            $fail('key', '私钥文件', 'publish.tls.key_invalid', '私钥文件路径必须是字符串');
            $rawKey = '';
        }
        $candidate['key'] = trim((string)$rawKey);
        $rawHsts = $tls['hsts'] ?? false;
        if (!is_scalar($rawHsts)) {
            $fail('hsts', 'HSTS', 'publish.tls.invalid', 'HSTS 必须是布尔值');
            $rawHsts = false;
        }
        $candidate['hsts'] = filter_var($rawHsts, FILTER_VALIDATE_BOOLEAN);
        $rawMode = $tls['mode'] ?? '';
        if ($rawMode !== null && !is_string($rawMode)) {
            $fail('mode', '证书模式', 'publish.tls.mode_invalid', '证书模式由配置自动推导，不能以非字符串形式指定');
            $rawMode = '';
        }
        $submittedMode = strtolower(trim((string)$rawMode));
        $derived = self::deriveMode($candidate['cert'], $candidate['key'], $candidate['domain']);
        $mode = $derived['mode'];
        $candidate['mode'] = $mode;
        $candidate['mode_reason'] = $derived['reason'];
        $now = (int)($options['now'] ?? time());
        $reserved = array_map('intval', (array)($options['reserved_ports'] ?? []));
        $currentTls = is_array($options['current_tls'] ?? null) ? $options['current_tls'] : null;
        $httpsExplicit = (bool)($options['https_port_explicit'] ?? array_key_exists('https_port', $tls));
        $httpExplicit = (bool)($options['http_port_explicit'] ?? array_key_exists('http_port', $tls));

        if ($mode === '') {
            $fail('cert', '证书配置', 'publish.tls.cert_pair_required', '证书文件与私钥文件必须同时填写；只填一项不会降级为内部证书');
        }
        if ($submittedMode !== '' && $mode !== '' && $submittedMode !== $mode) {
            $fail('mode', '证书模式', 'publish.tls.mode_invalid', '证书模式由配置自动推导（已有证书 > 公网证书 > 内部证书），不能在请求中强制指定');
        }
        if ($candidate['domain'] !== '' && !self::validDomain($candidate['domain'])) {
            $fail('domain', '域名', 'publish.tls.domain_invalid', '域名格式不正确，请填写有效主机名（如 live.example.com）');
        }

        // HTTPS 端口：acme 固定 443 / http 80；internal/file 可改（1024-65535）。
        $rawHttps = $candidate['https_port'];
        $rawHttp = $candidate['http_port'];
        if ($mode === 'acme') {
            $candidate['https_port'] = 443;
            $candidate['http_port'] = 80;
            if ($httpsExplicit && (int)$rawHttps !== 443) {
                $fail('https_port', 'HTTPS 端口', 'publish.tls.port_invalid', '公网证书模式固定使用 443 端口');
            }
            if ($httpExplicit && (int)$rawHttp !== 80) {
                $fail('http_port', 'HTTP 端口', 'publish.tls.port_invalid', '公网证书模式固定使用 80 端口');
            }
            if (in_array(443, $reserved, true)) {
                $fail('https_port', 'HTTPS 端口', 'publish.tls.port_invalid', '443 与管理端口/专用流端口冲突');
            }
            if (in_array(80, $reserved, true)) {
                $fail('http_port', 'HTTP 端口', 'publish.tls.port_invalid', '80 与管理端口/专用流端口冲突');
            }
        } else {
            $candidate['http_port'] = 0;
            $https = is_numeric($rawHttps) ? (int)$rawHttps : 0;
            if ($https < 1024 || $https > 65535) {
                $fail('https_port', 'HTTPS 端口', 'publish.tls.port_invalid', 'HTTPS 端口需在 1024-65535（默认 18443）');
            } elseif (in_array($https, $reserved, true)) {
                $fail('https_port', 'HTTPS 端口', 'publish.tls.port_invalid', 'HTTPS 端口 ' . $https . ' 与现有管理/专用流端口冲突');
            } else {
                $candidate['https_port'] = $https;
            }
        }
        if ($mode !== '') {
            $httpsPort = (int)$candidate['https_port'];
            // 同端口属于当前生效/解析出的发布设置即视为本服务自有（与推导 mode 无关：
            // 旧 publish.json 无 tls 时默认 internal/18443，或 internal→file 同端口切换均不应误报占用）。
            $ownHttps = $currentTls !== null && (int)($currentTls['https_port'] ?? 0) === $httpsPort;
            if (!$ownHttps) {
                $free = self::checkPort($httpsPort, $options);
                if (!$free['ok']) {
                    $fail('https_port', 'HTTPS 端口', 'publish.tls.port_invalid', $free['reason']);
                } else {
                    $ok('https_port', 'HTTPS 端口 ' . $httpsPort, '可监听');
                }
            } else {
                $ok('https_port', 'HTTPS 端口 ' . $httpsPort, '沿用当前已监听端口');
            }
        }

        if ($mode === 'internal') {
            $warn('trust', '证书信任', '内部证书由本机自动生成（覆盖本机主机名/IP 的本地自签证书）；浏览器/播放器首次访问会提示不受信任，需要导入/信任该内部证书');
        } elseif ($mode === 'file') {
            self::checkCertificate($candidate, $fail, $ok, $now, $options);
            if ($candidate['domain'] !== '' && self::validDomain($candidate['domain'])) {
                $ok('domain', '域名', $candidate['domain']);
            }
        } elseif ($mode === 'acme') {
            if ($candidate['domain'] === '') {
                $fail('domain', '域名', 'publish.tls.domain_invalid', '公网证书模式必须填写域名');
            } elseif (self::validDomain($candidate['domain'])) {
                $ok('domain', '域名', $candidate['domain']);
            }
            if ($candidate['email'] === '') {
                $fail('email', '联系邮箱', 'publish.tls.email_invalid', '公网证书模式必须填写联系邮箱');
            } elseif (filter_var($candidate['email'], FILTER_VALIDATE_EMAIL) === false) {
                $fail('email', '联系邮箱', 'publish.tls.email_invalid', '联系邮箱格式不正确');
            } else {
                $ok('email', '联系邮箱', $candidate['email']);
            }
            $acmeAvailable = self::acmeSupported($appConfig, $options);
            if (!$acmeAvailable['ok']) {
                $fail('acme_prereq', '自动证书部署前置', 'publish.tls.acme_prereq', $acmeAvailable['reason']);
            } else {
                $ok('acme_prereq', '自动证书部署前置', '已允许自动证书');
            }
            foreach ([80, 443] as $p) {
                $own = $currentTls !== null && (
                    ($currentTls['mode'] ?? '') === 'acme'
                    || ($p === 443 && (int)($currentTls['https_port'] ?? 0) === 443)
                );
                if ($own) {
                    $ok('port_' . $p, '端口 ' . $p, '沿用当前自动证书端口');
                    continue;
                }
                $free = self::checkPort($p, $options);
                if (!$free['ok']) {
                    $fail('port_' . $p, '端口 ' . $p, 'publish.tls.acme_prereq', $free['reason']);
                } else {
                    $ok('port_' . $p, '端口 ' . $p, '可监听');
                }
            }
        }

        $hasFail = false;
        foreach ($items as $item) {
            if (($item['status'] ?? '') === 'fail') {
                $hasFail = true;
                break;
            }
        }
        return [
            'ok' => !$hasFail,
            'mode' => $mode,
            'mode_reason' => $derived['reason'],
            'tls' => $candidate,
            'items' => $items,
        ];
    }

    /**
     * 校验并返回规范化 tls；失败抛 PublishTlsException（字段级错误码）。
     *
     * @param array<string,mixed> $tls
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public static function validate(array $tls, array $appConfig, array $options = []): array
    {
        $result = self::check($tls, $appConfig, $options);
        if (!$result['ok']) {
            foreach ($result['items'] as $item) {
                if (($item['status'] ?? '') === 'fail') {
                    $code = (string)($item['code'] ?? 'publish.tls.invalid');
                    throw new PublishTlsException($code !== '' ? $code : 'publish.tls.invalid', (string)($item['detail'] ?? '证书/协议配置校验失败'));
                }
            }
            throw new PublishTlsException('publish.tls.invalid', '证书/协议配置校验失败');
        }
        return $result['tls'];
    }

    private static function validDomain(string $domain): bool
    {
        if (strlen($domain) > 253) {
            return false;
        }
        return preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/i', $domain) === 1;
    }

    /**
     * @param array<string,mixed> $options
     * @return array{ok:bool,reason:string}
     */
    private static function checkPort(int $port, array $options): array
    {
        $probe = $options['port_free'] ?? null;
        if (is_callable($probe)) {
            return ($probe)($port) ? ['ok' => true, 'reason' => ''] : ['ok' => false, 'reason' => '端口 ' . $port . ' 不可绑定或被占用'];
        }
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_server('tcp://0.0.0.0:' . $port, $errno, $errstr, STREAM_SERVER_BIND);
        if ($socket === false) {
            return ['ok' => false, 'reason' => '端口 ' . $port . ' 不可绑定或被占用' . ($errstr !== '' ? '（' . $errstr . '）' : '')];
        }
        fclose($socket);
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * @param array<string,mixed> $appConfig
     * @param array<string,mixed> $options
     * @return array{ok:bool,reason:string}
     */
    private static function acmeSupported(array $appConfig, array $options): array
    {
        $probe = $options['acme_supported'] ?? null;
        if (is_callable($probe)) {
            return ($probe)($appConfig) ? ['ok' => true, 'reason' => ''] : ['ok' => false, 'reason' => '当前部署未允许自动证书（需部署侧开放 80/443 并启用自动 HTTPS）'];
        }
        $publish = PublishLayout::effectivePublish($appConfig);
        $caddyfile = (string)($publish['caddyfile'] ?? '');
        if ($caddyfile === '' || !is_file($caddyfile)) {
            return ['ok' => false, 'reason' => '未找到服务访问全局配置，无法确认自动证书能力'];
        }
        $content = (string)@file_get_contents($caddyfile);
        if (preg_match('/^\s*auto_https\s+off\b/m', $content) === 1) {
            return ['ok' => false, 'reason' => '当前部署全局关闭了自动 HTTPS；需部署侧允许自动证书并开放 80/443 后再启用'];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * @param array<string,mixed> $candidate
     * @param callable(string,string,string,string):void $fail
     * @param callable(string,string,string):void $ok
     * @param array<string,mixed> $options
     */
    private static function checkCertificate(array $candidate, callable $fail, callable $ok, int $now, array $options): void
    {
        $cert = (string)$candidate['cert'];
        $key = (string)$candidate['key'];
        foreach ([['cert', $cert, 'publish.tls.cert_missing', '证书文件不可读'], ['key', $key, 'publish.tls.key_invalid', '私钥文件不可读']] as [$kind, $path, $code, $message]) {
            if (!self::safePath($path)) {
                $fail($kind, $kind === 'cert' ? '证书文件' : '私钥文件', $code, $message . '（需为绝对路径且不含空白/引号/大括号）');
                return;
            }
            if (!is_file($path) || !is_readable($path)) {
                $fail($kind, $kind === 'cert' ? '证书文件' : '私钥文件', $code, $message . '：' . $path);
                return;
            }
        }
        $perms = @fileperms($key);
        if ($perms !== false && ($perms & 0o077) !== 0) {
            $fail('key', '私钥权限', 'publish.tls.key_permissions', '私钥文件权限过宽，请仅保留服务运行用户可读（例如 chmod 600）');
            return;
        }
        $certPem = (string)@file_get_contents($cert);
        $parsed = function_exists('openssl_x509_parse') ? @openssl_x509_parse($certPem) : false;
        if (!is_array($parsed)) {
            $fail('cert', '证书文件', 'publish.tls.cert_invalid', '证书文件无法解析为有效 PEM 证书');
            return;
        }
        $validTo = (int)($parsed['validTo_time_t'] ?? 0);
        if ($validTo > 0 && $validTo < $now) {
            $fail('cert', '证书有效期', 'publish.tls.cert_expired', '证书已过期，请更换有效证书');
            return;
        }
        $domain = (string)$candidate['domain'];
        if ($domain !== '' && self::validDomain($domain) && !self::certMatchesDomain($parsed, $domain)) {
            $fail('cert', '证书域名匹配', 'publish.tls.cert_domain_mismatch', '证书未覆盖域名 ' . $domain);
            return;
        }
        $keyPem = (string)@file_get_contents($key);
        $private = function_exists('openssl_pkey_get_private') ? @openssl_pkey_get_private($keyPem) : false;
        if ($private === false) {
            $fail('key', '私钥文件', 'publish.tls.key_invalid', '私钥文件无法解析为有效 PEM 私钥');
            return;
        }
        if (function_exists('openssl_x509_check_private_key')) {
            if (@openssl_x509_check_private_key($certPem, $keyPem) !== true) {
                $fail('key', '私钥匹配', 'publish.tls.key_invalid', '私钥文件与证书不匹配');
                return;
            }
        }
        $ok('cert', '已有证书', '证书可读、未过期' . ($domain !== '' ? '且覆盖域名' : ''));
    }

    private static function safePath(string $path): bool
    {
        return $path !== ''
            && preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) === 1
            && preg_match('/[\s"\'{}]/', $path) !== 1
            && !str_contains($path, '..');
    }

    /**
     * @param array<string,mixed> $parsed
     */
    private static function certMatchesDomain(array $parsed, string $domain): bool
    {
        $names = [];
        $cn = $parsed['subject']['CN'] ?? '';
        if (is_array($cn)) {
            $cn = implode(' ', array_map('strval', $cn));
        }
        if (is_string($cn) && $cn !== '') {
            $names[] = $cn;
        }
        $san = $parsed['extensions']['subjectAltName'] ?? '';
        if (is_string($san)) {
            foreach (explode(',', $san) as $part) {
                $part = trim($part);
                if (stripos($part, 'DNS:') === 0) {
                    $names[] = trim(substr($part, 4));
                }
            }
        }
        $domain = strtolower($domain);
        foreach ($names as $name) {
            $name = strtolower(trim($name));
            if ($name === '') {
                continue;
            }
            if ($name === $domain) {
                return true;
            }
            if (str_starts_with($name, '*.')) {
                $suffix = substr($name, 1);
                if (str_ends_with($domain, $suffix) && substr_count(substr($domain, 0, -strlen($suffix)), '.') === 0 && strlen($domain) > strlen($suffix)) {
                    return true;
                }
            }
        }
        return false;
    }
}
