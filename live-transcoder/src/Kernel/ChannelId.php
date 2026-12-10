<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 频道 ID：4–12 位小写字母/数字，用于发布 URL 与目录名。
 *
 * 规则：
 * - 保留名禁止使用（与 /admin、/api、/login、/live 等路由冲突）。
 * - 由频道名派生：取字母数字前缀，不足 4 位补摘要；冲突时追加摘要后缀。
 */
final class ChannelId
{
    public const RESERVED = ['admin', 'api', 'assets', 'legacy', 'live', 'login', 'logout', 'signin', 'account'];
    public const MIN_LENGTH = 4;
    public const MAX_LENGTH = 12;

    public static function isValid(string $id): bool
    {
        return preg_match('/^[a-z0-9]{4,12}$/', $id) === 1 && !self::isReserved($id);
    }

    public static function isReserved(string $id): bool
    {
        return in_array(strtolower($id), self::RESERVED, true);
    }

    /**
     * 由名称派生唯一 ID。$taken 返回 true 表示候选已被占用。
     *
     * @param callable(string):bool $taken
     */
    public static function derive(string $name, callable $taken): string
    {
        $slug = preg_replace('/[^a-z0-9]/', '', strtolower($name)) ?? '';
        if ($slug === '') {
            $slug = 'ch';
        }
        $slug = substr($slug, 0, self::MAX_LENGTH);
        if (strlen($slug) < self::MIN_LENGTH) {
            $slug .= substr(sha1($name), 0, self::MIN_LENGTH - strlen($slug));
        }
        $slug = substr($slug, 0, self::MAX_LENGTH);

        for ($i = 0; $i < 1000; $i++) {
            $suffix = $i === 0 ? '' : substr(sha1($name . ':' . $i), 0, 2);
            $candidate = substr($slug, 0, self::MAX_LENGTH - strlen($suffix)) . $suffix;
            if (strlen($candidate) < self::MIN_LENGTH) {
                $candidate = $slug;
            }
            if (!self::isReserved($candidate) && !$taken($candidate)) {
                return $candidate;
            }
        }
        throw new \RuntimeException('无法为频道派生唯一 ID: ' . $name);
    }
}
