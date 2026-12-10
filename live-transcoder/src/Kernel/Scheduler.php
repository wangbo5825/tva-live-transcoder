<?php

declare(strict_types=1);

namespace Streaming\Kernel;

final class Scheduler
{
    /** @var array<string,array{interval:int,last:int,job:callable}> */
    private array $jobs = [];

    public function every(string $name, int $intervalSeconds, callable $job, bool $runImmediately = false): void
    {
        $this->jobs[$name] = [
            'interval' => max(1, $intervalSeconds),
            'last' => $runImmediately ? 0 : time(),
            'job' => $job,
        ];
    }

    /**
     * @return list<array{name:string,ok:bool,error?:string}>
     */
    public function tick(): array
    {
        $now = time();
        $results = [];
        foreach ($this->jobs as $name => $job) {
            if ($now - $job['last'] < $job['interval']) {
                continue;
            }
            $this->jobs[$name]['last'] = $now;
            try {
                ($job['job'])();
                $results[] = ['name' => $name, 'ok' => true];
            } catch (\Throwable $e) {
                $results[] = ['name' => $name, 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        return $results;
    }
}
