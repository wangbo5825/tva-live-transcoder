<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 主机资源采样：CPU / 内存 / 网络 / 磁盘 / GPU。
 *
 * - Linux：CPU、内存、网络读 /proc；磁盘用 PHP 内置函数；GPU 尝试 nvidia-smi。
 * - 其他平台（如 Windows 开发机）：对应项标记 unavailable，不伪造数值。
 * - 所有解析函数都是纯函数，便于用固定输入测试。
 */
final class HostSampler
{
    /** @var array{total:int,idle:int}|null */
    private ?array $lastFastCpu = null;
    /** @var array<string,array{rx:int,tx:int}>|null */
    private ?array $lastFastNet = null;
    private ?float $lastFastAt = null;
    /** @var array<string,mixed>|null */
    private ?array $gpuCache = null;
    private float $gpuCacheAt = 0.0;
    private readonly string $sysNetRoot;
    private readonly int $gpuTtlSeconds;
    private readonly float $gpuTimeoutSeconds;

    public function __construct(
        private readonly string $procRoot = '/proc',
        private readonly string $nvidiaSmi = 'nvidia-smi',
        private readonly int $sampleWindowUs = 120000,
        ?string $sysNetRoot = null,
        int $gpuTtlSeconds = 5,
        float $gpuTimeoutSeconds = 2.0,
    ) {
        $this->sysNetRoot = $sysNetRoot ?? (dirname($procRoot) . '/sys/class/net');
        $this->gpuTtlSeconds = max(1, $gpuTtlSeconds);
        $this->gpuTimeoutSeconds = max(0.1, $gpuTimeoutSeconds);
    }

    /**
     * @return array<string,mixed>
     */
    public function sample(): array
    {
        return [
            'time' => time(),
            'cpu' => $this->cpu(),
            'memory' => $this->memory(),
            'network' => $this->network(),
            'disk' => $this->disk(),
            'gpu' => $this->gpu(),
        ];
    }

    /**
     * 2026-12-28：非阻塞采样（daemon 周期调用）——用上次 /proc 计数差分计算 CPU 与网络速率，
     * 不 sleep；GPU 结果缓存 5 秒，避免每次采样都执行 nvidia-smi。
     * 首次调用得到 CPU/网络为 null（等待下一次采样），不会伪造 0。
     *
     * @return array<string,mixed>
     */
    public function sampleFast(?float $now = null): array
    {
        $now ??= microtime(true);
        $sample = [
            'time' => (int)$now,
            'cpu' => $this->cpuDelta($now),
            'memory' => $this->memory(),
            'network' => $this->networkDelta($now),
            'disk' => $this->disk(),
            'gpu' => $this->gpuCached($now),
        ];
        $this->lastFastAt = $now;
        return $sample;
    }

    /**
     * @return array{available:bool,percent:?float,cores:?int,reason:string}
     */
    private function cpuDelta(float $now): array
    {
        $stat = $this->read($this->procRoot . '/stat');
        if ($stat === null) {
            return ['available' => false, 'percent' => null, 'cores' => null, 'reason' => '仅 Linux /proc 支持'];
        }
        $parsed = self::parseCpuStat($stat);
        $cores = self::countCpuCores($stat);
        $percent = null;
        $reason = '';
        if ($this->lastFastCpu === null || $this->lastFastAt === null) {
            $reason = '等待下一次采样';
        } else {
            $totalDelta = $parsed['total'] - $this->lastFastCpu['total'];
            $idleDelta = $parsed['idle'] - $this->lastFastCpu['idle'];
            if ($totalDelta > 0 && $now > $this->lastFastAt) {
                $percent = round(max(0.0, min(100.0, (1 - $idleDelta / $totalDelta) * 100)), 1);
            } else {
                $reason = '采样间隔内无 CPU 计数变化';
            }
        }
        $this->lastFastCpu = $parsed;
        return ['available' => true, 'percent' => $percent, 'cores' => $cores, 'reason' => $reason];
    }

    /**
     * @return array{available:bool,rx_bytes_per_sec:?float,tx_bytes_per_sec:?float,link_pct:?float,link_available:bool,interfaces:list<string>,reason:string}
     */
    private function networkDelta(float $now): array
    {
        $raw = $this->read($this->procRoot . '/net/dev');
        if ($raw === null) {
            return ['available' => false, 'rx_bytes_per_sec' => null, 'tx_bytes_per_sec' => null, 'link_pct' => null, 'link_available' => false, 'interfaces' => [], 'reason' => '仅 Linux /proc 支持'];
        }
        $all = self::parseNetDevInterfaces($raw);
        $interfaces = [];
        foreach ($all as $iface => $counters) {
            if (strtolower((string)$iface) === 'lo' || !$this->interfaceUp((string)$iface)) {
                continue;
            }
            $interfaces[(string)$iface] = $counters;
        }
        $rxBps = null;
        $txBps = null;
        $linkPct = null;
        $linkAvailable = false;
        $reason = '';
        if ($this->lastFastNet === null || $this->lastFastAt === null || $now <= $this->lastFastAt) {
            $reason = '等待下一次采样';
        } else {
            $seconds = $now - $this->lastFastAt;
            $rxDelta = 0;
            $txDelta = 0;
            foreach ($interfaces as $iface => $counters) {
                $prev = $this->lastFastNet[$iface] ?? null;
                if ($prev !== null) {
                    $rxDelta += max(0, $counters['rx'] - $prev['rx']);
                    $txDelta += max(0, $counters['tx'] - $prev['tx']);
                }
            }
            $rxBps = round($rxDelta / $seconds, 1);
            $txBps = round($txDelta / $seconds, 1);
            $linkBps = 0.0;
            $allSpeedsKnown = $interfaces !== [];
            foreach (array_keys($interfaces) as $iface) {
                $speed = trim((string)$this->read($this->sysNetRoot . '/' . $iface . '/speed'));
                if (is_numeric($speed) && (float)$speed > 0) {
                    $linkBps += (float)$speed * 1000000; // Mbps -> bps
                } else {
                    $allSpeedsKnown = false;
                    break;
                }
            }
            if ($allSpeedsKnown && $linkBps > 0) {
                $linkAvailable = true;
                $linkPct = round(min(100.0, max(0.0, max($rxBps, $txBps) * 8 / $linkBps * 100)), 2);
            } else {
                $reason = '链路速率不可用（仅显示速率）';
            }
        }
        $this->lastFastNet = $interfaces;
        return [
            'available' => true,
            'rx_bytes_per_sec' => $rxBps,
            'tx_bytes_per_sec' => $txBps,
            'link_pct' => $linkPct,
            'link_available' => $linkAvailable,
            'interfaces' => array_values(array_map('strval', array_keys($interfaces))),
            'reason' => $reason,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    /** 接口是否 UP（operstate 可读时只接受 up/unknown；缺失时按 UP 处理以兼容容器/测试夹具）。 */
    private function interfaceUp(string $iface): bool
    {
        $state = strtolower(trim((string)$this->read($this->sysNetRoot . '/' . $iface . '/operstate')));
        if ($state === '') {
            return true;
        }
        return in_array($state, ['up', 'unknown'], true);
    }

    private function gpuCached(float $now): array
    {
        if ($this->gpuCache !== null && ($now - $this->gpuCacheAt) < $this->gpuTtlSeconds) {
            return $this->gpuCache;
        }
        $gpu = $this->gpu();
        $this->gpuCache = $gpu;
        $this->gpuCacheAt = $now;
        return $gpu;
    }

    /**
     * /proc/net/dev 逐接口解析（接口名 => rx/tx 字节累计）；不含过滤。
     *
     * @return array<string,array{rx:int,tx:int}>
     */
    public static function parseNetDevInterfaces(string $netdev): array
    {
        $out = [];
        foreach (preg_split('/\R/', $netdev) ?: [] as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            $iface = trim(substr($line, 0, strpos($line, ':')));
            if ($iface === '' || str_starts_with($iface, 'Inter-') || str_starts_with($iface, 'face')) {
                continue;
            }
            $parts = preg_split('/\s+/', trim(substr($line, strpos($line, ':') + 1))) ?: [];
            if (count($parts) >= 9) {
                $out[$iface] = ['rx' => (int)$parts[0], 'tx' => (int)$parts[8]];
            }
        }
        return $out;
    }

    /**
     * @return array{available:bool,percent:?float,cores:?int,reason:string}
     */
    public function cpu(): array
    {
        $stat = $this->read($this->procRoot . '/stat');
        if ($stat === null) {
            return ['available' => false, 'percent' => null, 'cores' => null, 'reason' => '仅 Linux /proc 支持'];
        }
        $first = self::parseCpuStat($stat);
        usleep($this->sampleWindowUs);
        $second = self::parseCpuStat((string)$this->read($this->procRoot . '/stat'));
        $totalDelta = $second['total'] - $first['total'];
        $idleDelta = $second['idle'] - $first['idle'];
        // 统计行数减 1 作为逻辑核数（排除汇总行）。
        $cores = self::countCpuCores($stat);
        if ($totalDelta <= 0) {
            return ['available' => true, 'percent' => 0.0, 'cores' => $cores, 'reason' => ''];
        }
        $percent = round((1 - $idleDelta / $totalDelta) * 100, 1);
        return ['available' => true, 'percent' => max(0.0, min(100.0, $percent)), 'cores' => $cores, 'reason' => ''];
    }

    /**
     * @return array{available:bool,total_bytes:?int,available_bytes:?int,used_percent:?float,reason:string}
     */
    public function memory(): array
    {
        $info = $this->read($this->procRoot . '/meminfo');
        if ($info === null) {
            return ['available' => false, 'total_bytes' => null, 'available_bytes' => null, 'used_percent' => null, 'reason' => '仅 Linux /proc 支持'];
        }
        $mem = self::parseMeminfo($info);
        if ($mem['total'] <= 0) {
            return ['available' => false, 'total_bytes' => null, 'available_bytes' => null, 'used_percent' => null, 'reason' => 'meminfo 解析失败'];
        }
        return [
            'available' => true,
            'total_bytes' => $mem['total'],
            'available_bytes' => $mem['available'],
            'used_percent' => round((1 - $mem['available'] / $mem['total']) * 100, 1),
            'reason' => '',
        ];
    }

    /**
     * @return array{available:bool,rx_bytes_per_sec:?float,tx_bytes_per_sec:?float,reason:string}
     */
    public function network(): array
    {
        $first = $this->read($this->procRoot . '/net/dev');
        if ($first === null) {
            return ['available' => false, 'rx_bytes_per_sec' => null, 'tx_bytes_per_sec' => null, 'reason' => '仅 Linux /proc 支持'];
        }
        $a = self::parseNetDev($first);
        usleep($this->sampleWindowUs);
        $b = self::parseNetDev((string)$this->read($this->procRoot . '/net/dev'));
        $seconds = max(0.001, $this->sampleWindowUs / 1000000);
        return [
            'available' => true,
            'rx_bytes_per_sec' => round(max(0, $b['rx'] - $a['rx']) / $seconds, 1),
            'tx_bytes_per_sec' => round(max(0, $b['tx'] - $a['tx']) / $seconds, 1),
            'reason' => '',
        ];
    }

    /**
     * @return array{available:bool,path:string,free_bytes:?int,total_bytes:?int,used_percent:?float}
     */
    public function disk(): array
    {
        $path = DIRECTORY_SEPARATOR === '\\' ? (string)getenv('SystemDrive') . '\\' : '/';
        if ($path === '') {
            $path = '.';
        }
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || $total <= 0) {
            return ['available' => false, 'path' => $path, 'free_bytes' => null, 'total_bytes' => null, 'used_percent' => null];
        }
        return [
            'available' => true,
            'path' => $path,
            'free_bytes' => (int)$free,
            'total_bytes' => (int)$total,
            'used_percent' => round((1 - $free / $total) * 100, 1),
        ];
    }

    /**
     * @return array{available:bool,util_percent:?float,memory_used_mb:?float,memory_total_mb:?float,reason:string}
     */
    public function gpu(): array
    {
        $bin = trim($this->nvidiaSmi);
        if ($bin === '' || !$this->commandExists($bin)) {
            return ['available' => false, 'util_percent' => null, 'memory_used_mb' => null, 'memory_total_mb' => null, 'reason' => '未检测到 nvidia-smi'];
        }
        $proc = $this->runProcess([
            $bin, '--query-gpu=utilization.gpu,memory.used,memory.total', '--format=csv,noheader,nounits',
        ], $this->gpuTimeoutSeconds);
        if ($proc['timed_out']) {
            return ['available' => false, 'util_percent' => null, 'memory_used_mb' => null, 'memory_total_mb' => null, 'reason' => 'nvidia-smi 超时'];
        }
        $line = trim($proc['out']);
        if ($line === '') {
            return ['available' => false, 'util_percent' => null, 'memory_used_mb' => null, 'memory_total_mb' => null, 'reason' => 'nvidia-smi 无输出'];
        }
        $parts = array_map('trim', explode(',', (string)strtok($line, "\n")));
        if (count($parts) < 3) {
            return ['available' => false, 'util_percent' => null, 'memory_used_mb' => null, 'memory_total_mb' => null, 'reason' => 'nvidia-smi 输出格式异常'];
        }
        return [
            'available' => true,
            'util_percent' => (float)$parts[0],
            'memory_used_mb' => (float)$parts[1],
            'memory_total_mb' => (float)$parts[2],
            'reason' => '',
        ];
    }

    /**
     * /proc/stat 首行：cpu user nice system idle iowait irq softirq steal ...
     *
     * @return array{total:int,idle:int}
     */
    public static function parseCpuStat(string $stat): array
    {
        foreach (preg_split('/\R/', $stat) ?: [] as $line) {
            if (str_starts_with(trim($line), 'cpu ')) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];
                $values = array_map('intval', array_slice($parts, 1));
                $total = array_sum($values);
                $idle = ($values[3] ?? 0) + ($values[4] ?? 0);
                return ['total' => $total, 'idle' => $idle];
            }
        }
        return ['total' => 0, 'idle' => 0];
    }

    /**
     * @return array{total:int,available:int}
     */
    public static function parseMeminfo(string $meminfo): array
    {
        $total = 0;
        $available = 0;
        foreach (preg_split('/\R/', $meminfo) ?: [] as $line) {
            if (preg_match('/^MemTotal:\s+(\d+)\s+kB/i', $line, $m) === 1) {
                $total = (int)$m[1] * 1024;
            } elseif (preg_match('/^MemAvailable:\s+(\d+)\s+kB/i', $line, $m) === 1) {
                $available = (int)$m[1] * 1024;
            }
        }
        if ($available === 0 && $total > 0) {
            $available = $total; // 旧内核无 MemAvailable 时退化为总量，避免出现负值。
        }
        return ['total' => $total, 'available' => $available];
    }

    /**
     * /proc/net/dev：每行 iface: rx_bytes ... tx_bytes（从第 1 列起）。
     *
     * @return array{rx:int,tx:int}
     */
    public static function parseNetDev(string $netdev): array
    {
        $rx = 0;
        $tx = 0;
        foreach (preg_split('/\R/', $netdev) ?: [] as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            $parts = preg_split('/\s+/', trim(substr($line, strpos($line, ':') + 1))) ?: [];
            if (count($parts) >= 9) {
                $rx += (int)$parts[0];
                $tx += (int)$parts[8];
            }
        }
        return ['rx' => $rx, 'tx' => $tx];
    }

    private function read(string $path): ?string
    {
        if (!is_readable($path)) {
            return null;
        }
        $content = @file_get_contents($path);
        return $content === false ? null : $content;
    }

    private function commandExists(string $command): bool
    {
        if ($command === '') {
            return false;
        }
        if (str_contains($command, '/') || str_contains($command, '\\')) {
            return @is_executable($command);
        }
        $path = getenv('PATH');
        if (!is_string($path) || $path === '') {
            $path = '/usr/local/bin:/usr/bin:/bin';
        }
        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $dir = rtrim($dir, '/\\');
            if ($dir !== '' && @is_executable($dir . DIRECTORY_SEPARATOR . $command)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 逻辑核数：统计 /proc/stat 中 cpuN 行（不含汇总行），避免按文件行数误算。
     */
    public static function countCpuCores(string $stat): int
    {
        $cores = 0;
        foreach (preg_split('/\R/', $stat) ?: [] as $line) {
            if (preg_match('/^cpu\d+\s/', trim($line)) === 1) {
                $cores++;
            }
        }
        return $cores;
    }

    /**
     * 运行子进程并带超时（避免 GPU/命令探测挂起阻塞 daemon 主循环）。
     *
     * @param list<string> $command
     * @return array{exit:int,out:string,err:string,timed_out:bool}
     */
    private function runProcess(array $command, float $timeoutSeconds): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['exit' => -1, 'out' => '', 'err' => '无法启动命令', 'timed_out' => false];
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        if (isset($pipes[1]) && is_resource($pipes[1])) {
            stream_set_blocking($pipes[1], false);
        }
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            stream_set_blocking($pipes[2], false);
        }
        $out = '';
        $err = '';
        $deadline = microtime(true) + max(0.1, $timeoutSeconds);
        $timedOut = false;
        while (true) {
            if (isset($pipes[1]) && is_resource($pipes[1])) {
                $out .= (string)stream_get_contents($pipes[1]);
            }
            if (isset($pipes[2]) && is_resource($pipes[2])) {
                $err .= (string)stream_get_contents($pipes[2]);
            }
            $status = proc_get_status($process);
            if (!($status['running'] ?? false)) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process, 9);
                usleep(20000);
                break;
            }
            usleep(20000);
        }
        if (isset($pipes[1]) && is_resource($pipes[1])) {
            $out .= (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            $err .= (string)stream_get_contents($pipes[2]);
            fclose($pipes[2]);
        }
        $exit = proc_close($process);
        return ['exit' => $exit, 'out' => $out, 'err' => $err, 'timed_out' => $timedOut];
    }
}
