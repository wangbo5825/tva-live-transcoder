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
    public function __construct(
        private readonly string $procRoot = '/proc',
        private readonly string $nvidiaSmi = 'nvidia-smi',
        private readonly int $sampleWindowUs = 120000,
    ) {}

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
        $cores = max(0, substr_count($stat, "\n") - 2);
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
        $out = @shell_exec(escapeshellarg($bin) . ' --query-gpu=utilization.gpu,memory.used,memory.total --format=csv,noheader,nounits ' . $this->nullRedirect());
        $line = trim((string)$out);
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
        $path = DIRECTORY_SEPARATOR === '\\' ? 'where' : 'command -v';
        $out = @shell_exec($path . ' ' . escapeshellarg($command) . ' ' . $this->nullRedirect());
        return trim((string)$out) !== '';
    }

    private function nullRedirect(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? '2>NUL' : '2>/dev/null';
    }
}
