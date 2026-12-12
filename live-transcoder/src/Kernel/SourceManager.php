<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ChannelConfig;
use Streaming\Infrastructure\StateStore;

/**
 * 源池管理（T3-02/T3-07）。
 *
 * - 从频道配置同步源池（url/priority/ordinal），配置里没有的源移除；
 * - 选择当前可用源：priority 高优先，同级按 ordinal，跳过禁用/抑制/退避期内的源；
 * - 探测结果落库：成功清零失败计数并解除抑制，失败累计并进入指数退避（2s→60s）；
 * - 连续失败达到阈值才判死（防抖），判死后写 suppress_until（切走抑制窗口）；
 * - 全部源不可用 → 返回 null，由调用方进入隔离（QUARANTINED）。
 */
final class SourceManager
{
    /** 连续失败多少次判死（防抖）。 */
    public const FAILURE_THRESHOLD = 2;
    /** 判死后多久内不再切回该源。 */
    public const SWITCH_AWAY_SUPPRESS_SECONDS = 60;
    private const BACKOFF_STEPS = [2, 5, 15, 30, 60];

    public function __construct(
        private readonly StateStore $store,
        private readonly SourceProbe $probe = new SourceProbe(),
    ) {}

    /**
     * 把频道配置里的输入同步进源池。
     *
     * @return list<array<string,mixed>> 同步后的源池（按优先级排序）
     */
    public function sync(string $channel, ChannelConfig $config): array
    {
        $sources = [];
        foreach ((array)$config->get('inputs', []) as $index => $input) {
            if (!is_array($input)) {
                continue;
            }
            $url = trim((string)($input['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $sources[] = [
                'url' => $url,
                'priority' => (int)($input['priority'] ?? 0),
                'ordinal' => (int)($input['ordinal'] ?? $index),
                'disabled' => !empty($input['disabled']),
            ];
        }
        $this->store->syncSources($channel, $sources);
        return $this->store->listSources($channel);
    }

    /**
     * 当前应使用的源（可能为 null：全部禁用/抑制/退避中）。
     *
     * @return array<string,mixed>|null
     */
    public function active(string $channel, ?int $now = null): ?array
    {
        return $this->store->activeSource($channel, $now);
    }

    /**
     * 探测单个源并落库。
     *
     * @return array{ok:bool,skipped:bool,protocol:string,ms:int,reason:string}
     */
    public function probeSource(array $source, ?int $budgetMs = null, ?int $now = null): array
    {
        $now ??= time();
        $result = $this->probe->probe(
            (string)($source['url'] ?? ''),
            (string)($source['last_protocol'] ?? '') !== '' ? (string)$source['last_protocol'] : null,
            $budgetMs
        );
        $id = (int)($source['id'] ?? 0);
        if ($id <= 0) {
            return $result;
        }
        $fields = [
            'last_probe_at' => $now,
            'probe_ms' => $result['ms'],
            'last_protocol' => $result['protocol'],
            'last_reason' => $result['reason'],
            'skipped' => $result['skipped'] ? 1 : 0,
        ];
        if ($result['ok']) {
            $fields['fail_count'] = 0;
            $fields['last_state'] = $result['skipped'] ? 'SKIPPED' : 'HEALTHY';
            $fields['suppress_until'] = null;
            $fields['next_retry_at'] = null;
        } else {
            $fail = (int)($source['fail_count'] ?? 0) + 1;
            $fields['fail_count'] = $fail;
            $fields['last_state'] = $fail >= self::FAILURE_THRESHOLD ? 'DEAD' : 'DEGRADED';
            $step = self::BACKOFF_STEPS[min(count(self::BACKOFF_STEPS) - 1, max(0, $fail - 1))];
            $fields['next_retry_at'] = $now + $step;
            if ($fail >= self::FAILURE_THRESHOLD) {
                $fields['suppress_until'] = $now + self::SWITCH_AWAY_SUPPRESS_SECONDS;
            }
        }
        $this->store->updateSource($id, $fields);
        return $result;
    }

    /**
     * 探测所有非当前源（切源前的候选体检），受总预算约束。
     *
     * @return array{probed:int,healthy:list<int>,budget_ms:int,elapsed_ms:int}
     */
    public function probeCandidates(string $channel, ?int $budgetMs = null, ?int $now = null): array
    {
        $now ??= time();
        $budget = max(100, $budgetMs ?? SourceProbe::DEFAULT_BUDGET_MS);
        $deadline = microtime(true) + $budget / 1000;
        $healthy = [];
        $probed = 0;
        $active = $this->active($channel, $now);
        $activeId = (int)($active['id'] ?? 0);
        foreach ($this->store->listSources($channel) as $source) {
            if ((int)($source['disabled'] ?? 0) === 1 || (int)$source['id'] === $activeId) {
                continue;
            }
            // 抑制期/退避期内的源不参与候选探测（否则会把刚判死的源又探活，造成来回抖动）。
            if ((int)($source['suppress_until'] ?? 0) > $now || (int)($source['next_retry_at'] ?? 0) > $now) {
                continue;
            }
            $remainingMs = (int)round(($deadline - microtime(true)) * 1000);
            if ($remainingMs < 50) {
                break;
            }
            $result = $this->probeSource($source, min($remainingMs, $budget), $now);
            $probed++;
            if ($result['ok'] && !$result['skipped']) {
                $healthy[] = (int)$source['id'];
            }
        }
        return [
            'probed' => $probed,
            'healthy' => $healthy,
            'budget_ms' => $budget,
            'elapsed_ms' => (int)round((microtime(true) - ($deadline - $budget / 1000)) * 1000),
        ];
    }

    /**
     * 判定当前源失败并挑下一个可用源（切换决策，不执行进程操作）。
     *
     * @return array{switch:bool,from:array<string,mixed>|null,to:array<string,mixed>|null,probe:array<string,mixed>|null,reason:string}
     */
    public function decideSwitch(string $channel, ?int $budgetMs = null, ?int $now = null): array
    {
        $now ??= time();
        $from = $this->active($channel, $now);
        if ($from !== null) {
            // 当前源立即计入一次失败：连续失败达阈值后由探测流程写入抑制窗口。
            $this->store->updateSource((int)$from['id'], [
                'switched_away_at' => $now,
                'suppress_until' => $now + self::SWITCH_AWAY_SUPPRESS_SECONDS,
                'last_state' => 'DEAD',
                'fail_count' => (int)($from['fail_count'] ?? 0) + 1,
            ]);
        }
        $probe = $this->probeCandidates($channel, $budgetMs, $now);
        $to = $this->active($channel, $now);
        return [
            'switch' => $to !== null && (int)($to['id'] ?? 0) !== (int)($from['id'] ?? 0),
            'from' => $from,
            'to' => $to,
            'probe' => $probe,
            'reason' => $from === null ? 'no_active_source' : 'source_dead',
        ];
    }

    /** 全部源解除抑制/退避（隔离窗口到期或人工恢复时调用）。 */
    public function resetSuppressions(string $channel, ?int $now = null): int
    {
        $now ??= time();
        $count = 0;
        foreach ($this->store->listSources($channel) as $source) {
            $this->store->updateSource((int)$source['id'], [
                'suppress_until' => null,
                'next_retry_at' => null,
                'fail_count' => 0,
                'last_state' => 'UNKNOWN',
            ]);
            $count++;
        }
        return $count;
    }

    public function probeEngine(): SourceProbe
    {
        return $this->probe;
    }
}
