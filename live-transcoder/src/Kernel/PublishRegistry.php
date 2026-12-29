<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 服务访问入口配置（config/publish.json）。
 *
 * 只负责存取条目；实际把规则下发给 frampp 由 caddy-access 插件完成，
 * 本子系统只生成/校验条目并提供访问判定。
 */
final class PublishRegistry
{
    public function __construct(private readonly string $file) {}

    public function path(): string
    {
        return $this->file;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $raw = (string)@file_get_contents($this->file);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        $entries = $data['entries'] ?? [];
        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    /**
     * @param list<array<string,mixed>> $entries
     */
    public function save(array $entries): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // 保留 settings / mapping_state 等其它顶层键（真实站点验收：保存入口曾把映射设置清掉）。
        $data = [];
        if (is_file($this->file)) {
            $raw = json_decode((string)@file_get_contents($this->file), true);
            if (is_array($raw)) {
                $data = $raw;
            }
        }
        $data['entries'] = array_values($entries);
        $data['updated_at'] = time();
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if ($json === false) {
            throw new \RuntimeException('服务访问配置无法序列化');
        }
        $tmp = $this->file . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('写入服务访问暂存文件失败');
        }
        $ok = @rename($tmp, $this->file);
        if (!$ok) {
            @unlink($this->file);
            $ok = @rename($tmp, $this->file);
        }
        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException('替换服务访问配置失败');
        }
    }

    /**
     * T4-87：读取服务访问映射设置（publish.json 的 settings 段；未保存过返回空数组）。
     *
     * @return array<string,mixed>
     */
    public function settings(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($this->file), true);
        if (!is_array($data)) {
            return [];
        }
        return is_array($data['settings'] ?? null) ? $data['settings'] : [];
    }

    /** W90：映射应用状态（applied/pending/at/stream_port 等），驱动“已保存未应用/已发布”提示。 */
    public function mappingState(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($this->file), true);
        if (!is_array($data)) {
            return [];
        }
        return is_array($data['mapping_state'] ?? null) ? $data['mapping_state'] : [];
    }

    /**
     * @param array<string,mixed> $state
     */
    public function saveMappingState(array $state): void
    {
        $data = [];
        if (is_file($this->file)) {
            $raw = json_decode((string)@file_get_contents($this->file), true);
            if (is_array($raw)) {
                $data = $raw;
            }
        }
        if (!is_array($data['entries'] ?? null)) {
            $data['entries'] = $this->all();
        }
        $data['mapping_state'] = $state;
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('服务访问映射状态无法序列化');
        }
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $this->file . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('写入服务访问映射状态失败');
        }
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException('替换服务访问映射状态失败');
        }
    }

    public function hasSettings(): bool
    {
        if (!is_file($this->file)) {
            return false;
        }
        $data = json_decode((string)@file_get_contents($this->file), true);
        return is_array($data) && is_array($data['settings'] ?? null);
    }

    /**
     * 是否存在需要重新应用的发布状态（入口/设置/映射状态任一非空）。
     * 用于删除/切换策略时判断“历史派生映射”是否可能存在，避免从未发布过的频道触发站点应用。
     */
    public function hasPublishState(): bool
    {
        if (!is_file($this->file)) {
            return false;
        }
        $data = json_decode((string)@file_get_contents($this->file), true);
        if (!is_array($data)) {
            return false;
        }
        return (is_array($data['entries'] ?? null) && $data['entries'] !== [])
            || (is_array($data['settings'] ?? null) && $data['settings'] !== [])
            || (is_array($data['mapping_state'] ?? null) && $data['mapping_state'] !== []);
    }

    /**
     * 保存映射设置（保留现有 entries 不变）。
     *
     * @param array<string,mixed> $settings
     */
    public function saveSettings(array $settings): void
    {
        $data = ['entries' => $this->all()];
        if (is_file($this->file)) {
            $raw = json_decode((string)@file_get_contents($this->file), true);
            if (is_array($raw)) {
                $data = $raw;
                if (!is_array($data['entries'] ?? null)) {
                    $data['entries'] = [];
                }
            }
        }
        $data['settings'] = $settings;
        $data['settings_updated_at'] = time();
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('服务访问设置无法序列化');
        }
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $this->file . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('写入服务访问设置失败');
        }
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException('替换服务访问设置失败');
        }
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $entry) {
            if ((string)($entry['id'] ?? '') === $id) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $entry
     */
    public function upsert(array $entry): void
    {
        $entries = $this->all();
        $id = (string)($entry['id'] ?? '');
        $replaced = false;
        foreach ($entries as $index => $existing) {
            if ((string)($existing['id'] ?? '') === $id) {
                $entries[$index] = $entry;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $entries[] = $entry;
        }
        $this->save($entries);
    }

    public function delete(string $id): bool
    {
        $entries = $this->all();
        $filtered = array_values(array_filter($entries, static fn (array $e): bool => (string)($e['id'] ?? '') !== $id));
        if (count($filtered) === count($entries)) {
            return false;
        }
        $this->save($filtered);
        return true;
    }

    /**
     * 2026-12-25：发布代次。每次 defer 应用/调度 finalizer 递增；finalizer 在写回状态前
     * 校验代次未被更新，避免较早启动的 finalizer 覆盖后续请求的 pending 状态。
     */
    public function generation(): int
    {
        if (!is_file($this->file)) {
            return 0;
        }
        $data = json_decode((string)@file_get_contents($this->file), true);
        return is_array($data) ? (int)($data['publish_generation'] ?? 0) : 0;
    }

    public function bumpGeneration(): int
    {
        $next = 0;
        $this->mutate(static function (array $data) use (&$next): array {
            $next = (int)($data['publish_generation'] ?? 0) + 1;
            $data['publish_generation'] = $next;
            return $data;
        });
        return $next;
    }

    /**
     * 2026-12-25：手动删除自动入口后抑制自动映射重建，直到该频道下次保存/切换策略。
     *
     * @return array<string,bool> channel => true
     */
    public function suppressedChannels(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($this->file), true);
        $out = [];
        if (is_array($data) && is_array($data['auto_suppressed'] ?? null)) {
            foreach ($data['auto_suppressed'] as $channel => $at) {
                if (is_string($channel) && $channel !== '') {
                    $out[$channel] = true;
                }
            }
        }
        return $out;
    }

    public function suppressAuto(string $channel): void
    {
        $this->mutate(static function (array $data) use ($channel): array {
            if (!is_array($data['auto_suppressed'] ?? null)) {
                $data['auto_suppressed'] = [];
            }
            $data['auto_suppressed'][$channel] = time();
            return $data;
        });
    }

    public function clearAutoSuppression(string $channel): void
    {
        $this->mutate(static function (array $data) use ($channel): array {
            if (is_array($data['auto_suppressed'] ?? null) && array_key_exists($channel, $data['auto_suppressed'])) {
                unset($data['auto_suppressed'][$channel]);
                if ($data['auto_suppressed'] === []) {
                    unset($data['auto_suppressed']);
                }
            }
            return $data;
        });
    }

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $mutator
     */
    private function mutate(callable $mutator): void
    {
        $data = [];
        if (is_file($this->file)) {
            $raw = json_decode((string)@file_get_contents($this->file), true);
            if (is_array($raw)) {
                $data = $raw;
            }
        }
        $data = $mutator($data);
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('服务访问配置无法序列化');
        }
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $this->file . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('写入服务访问暂存文件失败');
        }
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException('替换服务访问配置失败');
        }
    }
}
