<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 访问控制规则求值（IPv4）。
 *
 * 语义：deny 优先；public 允许其余全部；intranet 允许私网段（或 allow 列表）；
 * custom 只允许 allow 列表。空列表表示不限制。
 *
 * 纯函数，便于测试；实际规则下发依赖 frampp 的 caddy-access 插件。
 */
final class AccessRule
{
    /**
     * @param list<string> $allow
     * @param list<string> $deny
     */
    public static function allows(string $ip, string $policy, array $allow = [], array $deny = []): bool
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        foreach ($deny as $cidr) {
            if ($cidr !== '' && self::inCidr($ip, (string)$cidr)) {
                return false;
            }
        }
        return match (strtolower(trim($policy))) {
            'public' => true,
            'intranet' => self::isPrivate($ip) || self::inAny($ip, $allow),
            'custom' => self::inAny($ip, $allow),
            default => false,
        };
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        $cidr = trim($cidr);
        if ($cidr === '') {
            return false;
        }
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$net, $bitsText] = explode('/', $cidr, 2);
        $net = trim($net);
        if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        if (preg_match('/^\d+$/', $bitsText) !== 1) {
            return false;
        }
        $bits = (int)$bitsText;
        if ($bits < 0 || $bits > 32) {
            return false;
        }
        $mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
        return (ip2long($ip) & $mask) === (ip2long($net) & $mask);
    }

    public static function isPrivate(string $ip): bool
    {
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        // 10/8、172.16/12、192.168/16、127/8
        return (($long & 0xFF000000) === 0x0A000000)
            || (($long & 0xFFF00000) === 0xAC100000)
            || (($long & 0xFFFF0000) === 0xC0A80000)
            || (($long & 0xFF000000) === 0x7F000000);
    }

    /**
     * 把逗号/空白分隔的字符串或数组归一为 CIDR 列表。
     *
     * @return list<string>
     */
    public static function normalizeList(mixed $value): array
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $items = preg_split('/[\s,]+/', (string)$value) ?: [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string)$item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $cidrs
     */
    private static function inAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::inCidr($ip, (string)$cidr)) {
                return true;
            }
        }
        return false;
    }
}
