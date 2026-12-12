<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * T6-02 播放活动来源：跟踪站点访问日志里 `/live/<channel_id>/…` 的请求。
 *
 * 为什么读访问日志：发布入口由站点直接以静态文件提供（file_server），PHP 看不到这些请求；
 * 站点片段已经在 `log { output file <prefix>/var/log/caddy-access.log }` 里记录每次请求，
 * 读它既能覆盖真实播放器，又不需要改动站点结构或把媒体请求绕进 PHP。
 *
 * 只读新增行：启动时从文件末尾开始（忽略历史），文件被截断/轮转时从头再来；
 * 没有换行结尾的半行留到下次再读，避免把写了一半的 JSON 当成请求。
 */
final class ActivityWatcher
{
    /** 同一频道最短写库间隔（秒），避免一个切片请求就更新一次状态库。 */
    private const TOUCH_INTERVAL = 1;

    /** @var array<string,int> 每个频道上次写活动时间 */
    private array $lastTouch = [];

    private int $offset = -1;

    private int $skipped = 0;

    public function __construct(private readonly string $path) {}

    public function path(): string
    {
        return $this->path;
    }

    /**
     * 读取新增日志行并记录活动。
     *
     * @param list<string>|null $onlyNames 只对待这些频道记活动（null = 全部，测试/兼容用）
     * @return array{lines:int,touched:array<string,int>,skipped:int}
     */
    public function poll(StateStore $store, ?int $now = null, ?array $onlyNames = null): array
    {
        $now ??= time();
        $result = ['lines' => 0, 'touched' => [], 'skipped' => 0];
        if ($this->path === '') {
            return $result;
        }
        if (!is_file($this->path)) {
            // 文件还不存在（站点刚起步）：等它出现后从头读。若启动时已存在，下面按末尾跳过历史。
            if ($this->offset < 0) {
                $this->offset = 0;
            }
            return $result;
        }
        // 常驻进程里 filesize() 会命中 stat 缓存（Windows 尤其明显），不刷新会把追加当成截断而重读整份日志。
        clearstatcache(true, $this->path);
        $size = @filesize($this->path);
        if ($size === false) {
            return $result;
        }
        if ($this->offset < 0) {
            // 启动时已有历史日志：只处理基线之后的请求，避免把旧请求当成本次活动。
            $this->offset = $size;
            return $result;
        }
        if ($size < $this->offset) {
            // 文件被截断或轮转。
            $this->offset = 0;
        }
        $fp = @fopen($this->path, 'rb');
        if ($fp === false) {
            return $result;
        }
        fseek($fp, $this->offset);
        $offset = $this->offset;
        $ids = null;
        while (($line = fgets($fp)) !== false) {
            if (!str_ends_with($line, "\n")) {
                // 半行：不前进偏移，下次再读。
                break;
            }
            $offset += strlen($line);
            $result['lines']++;
            $uri = self::uriFromLine($line);
            if ($uri === null) {
                $this->skipped++;
                $result['skipped']++;
                continue;
            }
            if (preg_match('~^/live/([A-Za-z0-9_-]{1,64})(?:[/?#]|$)~', $uri, $m) !== 1) {
                continue;
            }
            $ids ??= self::channelIds($store);
            $name = $ids[$m[1]] ?? null;
            if ($name === null) {
                continue;
            }
            if ($onlyNames !== null && !in_array($name, $onlyNames, true)) {
                continue;
            }
            $last = $this->lastTouch[$name] ?? 0;
            if ($now - $last < self::TOUCH_INTERVAL) {
                $result['touched'][$name] = $now;
                continue;
            }
            $store->touchActivity($name, $now);
            $this->lastTouch[$name] = $now;
            $result['touched'][$name] = $now;
        }
        $this->offset = $offset;
        fclose($fp);
        return $result;
    }

    /** 从访问日志行取请求路径（站点默认 JSON 行；非 JSON 行返回 null）。 */
    public static function uriFromLine(string $line): ?string
    {
        $data = json_decode(trim($line), true);
        if (!is_array($data)) {
            return null;
        }
        $request = $data['request'] ?? null;
        if (!is_array($request)) {
            return null;
        }
        $uri = $request['uri'] ?? null;
        return is_string($uri) && $uri !== '' ? $uri : null;
    }

    /** @return array<string,string> channel_id → 频道名 */
    private static function channelIds(StateStore $store): array
    {
        $map = [];
        foreach ($store->listChannels() as $row) {
            $id = (string)($row['channel_id'] ?? '');
            if ($id !== '') {
                $map[$id] = (string)($row['name'] ?? '');
            }
        }
        return $map;
    }
}
