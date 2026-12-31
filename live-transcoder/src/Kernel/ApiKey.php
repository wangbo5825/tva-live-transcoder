<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 系统 API Key（BL-10，2026-12-30）。
 *
 * 密钥格式：`tva_<key_id>_<secret>`；key_id 用于查找，secret 只在创建/轮换响应中返回一次。
 * 数据库只保存整串密钥的 sha256 哈希与可展示前缀，明文不落库、不写日志/审计/页面。
 * 当前只定义一个只读范围 channels:read（仅允许读取频道列表 summary 投影）。
 */
final class ApiKey
{
    public const KEY_PREFIX = 'tva_';
    public const SCOPE_CHANNELS_READ = 'channels:read';
    /** @var list<string> */
    public const SCOPES = [self::SCOPE_CHANNELS_READ];
    public const DEFAULT_SCOPES = [self::SCOPE_CHANNELS_READ];
    public const MAX_KEYS = 50;
    public const MAX_NAME_LENGTH = 60;
    public const MAX_EXPIRY_DAYS = 3650;

    /**
     * 生成一个新密钥（明文只在返回值里出现一次）。
     *
     * @return array{id:string,key:string,prefix:string,hash:string}
     */
    public static function issue(?string $id = null): array
    {
        $id = $id ?? bin2hex(random_bytes(4));
        $secret = bin2hex(random_bytes(32));
        $key = self::KEY_PREFIX . $id . '_' . $secret;
        return [
            'id' => $id,
            'key' => $key,
            'prefix' => self::displayPrefix($id, $secret),
            'hash' => self::hash($key),
        ];
    }

    /**
     * 从完整密钥中解析 key_id；格式不合法返回 null（不查库、不区分原因，避免枚举）。
     */
    public static function parseId(string $key): ?string
    {
        if (preg_match('/^tva_([a-f0-9]{8})_[a-f0-9]{64}$/', $key, $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    private static function displayPrefix(string $id, string $secret): string
    {
        return self::KEY_PREFIX . $id . '_' . substr($secret, 0, 4);
    }

    /**
     * 把 scope 输入（字符串/列表）归一为去重列表；出现未知范围返回 null。
     *
     * @return list<string>|null
     */
    public static function normalizeScopes(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_SCOPES;
        }
        $raw = is_array($value) ? $value : preg_split('/[\s,]+/', (string)$value, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($raw)) {
            return null;
        }
        $scopes = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                return null;
            }
            $scope = trim($item);
            if ($scope === '') {
                continue;
            }
            if (!in_array($scope, self::SCOPES, true)) {
                return null;
            }
            if (!in_array($scope, $scopes, true)) {
                $scopes[] = $scope;
            }
        }
        if ($scopes === []) {
            return self::DEFAULT_SCOPES;
        }
        return $scopes;
    }

    /**
     * @return list<string>
     */
    public static function scopesOf(array $row): array
    {
        $raw = (string)($row['scopes'] ?? '');
        $scopes = [];
        foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            if (in_array($item, self::SCOPES, true) && !in_array($item, $scopes, true)) {
                $scopes[] = $item;
            }
        }
        return $scopes;
    }

    public static function hasScope(array $row, string $scope): bool
    {
        return in_array($scope, self::scopesOf($row), true);
    }

    /** 密钥状态：revoked / expired / active。 */
    public static function status(array $row, ?int $now = null): string
    {
        $now = $now ?? time();
        if ((int)($row['revoked_at'] ?? 0) > 0) {
            return 'revoked';
        }
        $expires = (int)($row['expires_at'] ?? 0);
        if ($expires > 0 && $expires <= $now) {
            return 'expired';
        }
        return 'active';
    }

    public static function isUsable(array $row, ?int $now = null): bool
    {
        return self::status($row, $now) === 'active';
    }

    /** ISO 8601 UTC（秒精度）；0 或 null 返回 null。 */
    public static function isoTime(mixed $timestamp): ?string
    {
        $ts = (int)$timestamp;
        return $ts > 0 ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }

    /**
     * 管理端可展示的 Key 视图（不含 secret_hash/明文）。
     *
     * @return array<string,mixed>
     */
    public static function publicRow(array $row, ?int $now = null): array
    {
        return [
            'id' => (string)($row['id'] ?? ''),
            'name' => (string)($row['name'] ?? ''),
            'prefix' => (string)($row['prefix'] ?? ''),
            'scopes' => self::scopesOf($row),
            'status' => self::status($row, $now),
            'created_at' => self::isoTime($row['created_at'] ?? 0),
            'expires_at' => self::isoTime($row['expires_at'] ?? 0),
            'last_used_at' => self::isoTime($row['last_used_at'] ?? 0),
            'revoked_at' => self::isoTime($row['revoked_at'] ?? 0),
            'created_by' => (string)($row['created_by'] ?? ''),
        ];
    }
}
