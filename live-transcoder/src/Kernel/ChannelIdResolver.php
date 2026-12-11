<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

final class ChannelIdException extends \RuntimeException
{
    public function __construct(public readonly string $reasonCode, string $message)
    {
        parent::__construct($message);
    }
}

/**
 * 频道 ID 占用集合与派生（T4-31/32 B 档）。
 *
 * 占用集合 = 状态库全部 channel_id（含配置已删除的历史行，唯一索引覆盖它们）
 *          + 仅 tvlist 存在、尚未落库频道按名称规则派生的 ID（按名称排序，与列表一致）。
 * Web 层与控制面共用本类，避免前后端各写一套规则。
 */
final class ChannelIdResolver
{
    /**
     * @return array<string,true> id => true
     */
    public static function occupied(StateStore $store, string $tvlistDir, ?string $excludeName = null): array
    {
        $taken = [];
        $dbNames = [];
        foreach ($store->listChannels() as $row) {
            $name = (string)($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $dbNames[$name] = true;
            if ($excludeName !== null && $name === $excludeName) {
                continue;
            }
            $id = trim((string)($row['channel_id'] ?? ''));
            if ($id !== '') {
                $taken[$id] = true;
            }
        }

        $names = [];
        foreach (glob(rtrim($tvlistDir, '/\\') . '/*.tvlist') ?: [] as $file) {
            $name = basename($file, '.tvlist');
            if ($excludeName !== null && $name === $excludeName) {
                continue;
            }
            if (!isset($dbNames[$name])) {
                $names[] = $name;
            }
        }
        sort($names);
        foreach ($names as $name) {
            $id = ChannelId::derive($name, static fn (string $candidate): bool => isset($taken[$candidate]));
            $taken[$id] = true;
        }
        return $taken;
    }

    /** 按名称派生一个当前未被占用的 ID。 */
    public static function suggest(StateStore $store, string $tvlistDir, string $name, ?string $excludeName = null): string
    {
        $taken = self::occupied($store, $tvlistDir, $excludeName ?? $name);
        return ChannelId::derive($name, static fn (string $candidate): bool => isset($taken[$candidate]));
    }

    /**
     * 校验用户指定的 ID；通过返回规范化 ID，否则抛出字段级错误。
     *
     * @throws ChannelIdException 消息可直接展示给管理员
     */
    public static function validateRequested(string $id, StateStore $store, string $tvlistDir, string $channel): string
    {
        $id = strtolower(trim($id));
        if ($id === '') {
            throw new ChannelIdException('channel_id.invalid', '频道 ID 不能为空');
        }
        if (ChannelId::isReserved($id)) {
            throw new ChannelIdException('channel_id.reserved', '频道 ID 不能使用保留名: ' . $id);
        }
        if (preg_match('/^[a-z0-9]{4,12}$/', $id) !== 1) {
            throw new ChannelIdException('channel_id.invalid', '频道 ID 需为 4–12 位小写字母或数字');
        }
        $taken = self::occupied($store, $tvlistDir, $channel);
        if (isset($taken[$id])) {
            throw new ChannelIdException('channel_id.taken', '频道 ID 已被占用: ' . $id);
        }
        return $id;
    }
}
