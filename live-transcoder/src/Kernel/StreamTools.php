<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 频道生成工具（T4-38）：UDP 抓包、TS/流解析与草稿生成。
 *
 * 只在配置阶段由守护进程执行一次，带超时与输出上限；Web 层只提交命令取结果。
 * tcpdump 必需；tshark 可选，缺失时明确降级为「只列会话/手填 URL」。
 */
final class StreamTools
{
    private const MAX_CAPTURE_SECONDS = 300;
    private const MAX_OUTPUT_BYTES = 1048576;

    public function __construct(
        private readonly string $ffprobe,
        private readonly string $tcpdump,
        private readonly string $tshark,
        private readonly string $workDir,
        /**
         * 测试注入点：fn(list<string> $argv, int $timeout): array{code:int,stdout:string,stderr:string,timed_out:bool}
         *
         * @var \Closure|null
         */
        private readonly ?\Closure $exec = null,
        private readonly string $ffmpeg = '',
        private readonly string $ip = '',
    ) {}

    /**
     * @return array{tcpdump:bool,tshark:bool,ffprobe:bool,ffmpeg:bool,ip:bool,work_dir:string}
     */
    public function status(): array
    {
        return [
            'tcpdump' => $this->executable($this->tcpdump),
            'tshark' => $this->executable($this->tshark),
            'ffprobe' => $this->executable($this->ffprobe),
            'ffmpeg' => $this->executable($this->ffmpeg),
            'ip' => $this->executable($this->ip),
            'work_dir' => $this->workDir,
        ];
    }

    /**
     * 系统工具路径与检测（T4-48）：存在/可执行/版本。
     *
     * @return list<array{key:string,label:string,path:string,required:bool,available:bool,version:string,note:string}>
     */
    public function describe(): array
    {
        $defs = [
            ['key' => 'ffmpeg', 'label' => '转码引擎', 'path' => $this->ffmpeg, 'required' => true, 'flag' => '-version'],
            ['key' => 'ffprobe', 'label' => '探测工具', 'path' => $this->ffprobe, 'required' => true, 'flag' => '-version'],
            ['key' => 'tcpdump', 'label' => '抓包工具', 'path' => $this->tcpdump, 'required' => false, 'flag' => '--version'],
            ['key' => 'tshark', 'label' => '解析工具', 'path' => $this->tshark, 'required' => false, 'flag' => '-v'],
            ['key' => 'ip', 'label' => '网络工具', 'path' => $this->ip, 'required' => false, 'flag' => '-V'],
        ];
        $items = [];
        foreach ($defs as $def) {
            $path = trim($def['path']);
            $available = $this->executable($path);
            $version = '';
            $note = '';
            if ($path === '') {
                $note = '未配置路径';
            } elseif (!$available) {
                $note = '路径不存在或不可执行';
            } else {
                try {
                    $result = $this->run([$path, $def['flag']], 3);
                    $version = $this->firstLine($result['stdout'], $result['stderr']);
                } catch (\Throwable $e) {
                    $note = '无法执行版本检测';
                }
                if ($version === '' && $note === '') {
                    $note = '版本未知';
                }
            }
            $items[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'path' => $path,
                'required' => $def['required'],
                'available' => $available,
                'version' => $version,
                'note' => $note,
            ];
        }
        return $items;
    }

    /** 版本输出取首个非空行并截断，避免把多行帮助塞进页面。 */
    private function firstLine(string $stdout, string $stderr = ''): string
    {
        $text = trim($stdout) !== '' ? $stdout : $stderr;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                return mb_substr($line, 0, 120);
            }
        }
        return '';
    }

    /**
     * 抓 UDP 包并列出会话；tshark 可用时额外解析首个会话的节目/流。
     *
     * @return array<string,mixed>
     */
    public function captureUdp(string $iface, int $seconds): array
    {
        $iface = trim($iface);
        if (preg_match('/^[A-Za-z0-9_.:@-]{1,32}$/', $iface) !== 1) {
            throw new \RuntimeException('网卡名无效（只允许字母、数字、点、下划线、冒号、@、短横线）');
        }
        if (!$this->executable($this->tcpdump)) {
            throw new \RuntimeException('抓包工具不可用（tools.tcpdump 未配置或不可执行）');
        }
        $seconds = max(5, min(self::MAX_CAPTURE_SECONDS, $seconds));
        $dir = $this->workDir . '/capture-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建抓包临时目录');
        }
        $pcap = $dir . '/capture.pcap';

        $result = $this->runCapture([$this->tcpdump, '-i', $iface, '-nn', '-s0', '-w', $pcap, 'udp'], $seconds);
        $size = is_file($pcap) ? (int)filesize($pcap) : 0;
        if ($size <= 0) {
            $detail = trim($result['stderr']);
            throw new \RuntimeException('抓包未产生数据' . ($detail !== '' ? '：' . mb_substr($detail, 0, 300) : ''));
        }

        $sessions = [];
        $note = '';
        $tshark = $this->executable($this->tshark);
        if ($tshark) {
            $parsed = $this->run([$this->tshark, '-r', $pcap, '-Y', 'udp', '-T', 'fields',
                '-e', 'ip.src', '-e', 'udp.srcport', '-e', 'ip.dst', '-e', 'udp.dstport'], 20);
            foreach (preg_split('/\R/', $parsed['stdout']) ?: [] as $line) {
                $parts = explode("\t", trim($line));
                if (count($parts) < 4 || $parts[2] === '' || $parts[3] === '') {
                    continue;
                }
                $key = $parts[0] . ':' . $parts[1] . '>' . $parts[2] . ':' . $parts[3];
                if (!isset($sessions[$key])) {
                    $sessions[$key] = [
                        'src' => $parts[0],
                        'src_port' => (int)$parts[1],
                        'dst' => $parts[2],
                        'dst_port' => (int)$parts[3],
                        'packets' => 0,
                        'url' => $this->udpUrl($parts[2], (int)$parts[3]),
                    ];
                }
                $sessions[$key]['packets']++;
            }
            usort($sessions, static fn (array $a, array $b): int => $b['packets'] <=> $a['packets']);
        } else {
            $note = 'tshark 未安装：已抓到包，但无法列出会话或解析节目；请手工填写 URL 或安装 tshark';
        }

        $probe = null;
        if ($sessions !== [] && $tshark) {
            $probe = $this->probeCapturedSession($pcap, $sessions[0]['dst_port'], $dir);
        }

        $suggested = $this->suggestName($probe, $sessions[0] ?? null);
        $url = (string)($sessions[0]['url'] ?? '');
        $draft = $url !== '' ? $this->draft($url, $probe, $suggested) : '';

        return [
            'iface' => $iface,
            'seconds' => $seconds,
            'pcap' => $pcap,
            'bytes' => $size,
            'tshark' => $tshark,
            'sessions' => array_values($sessions),
            'probe' => $probe,
            'suggested_name' => $suggested,
            'url' => $url,
            'draft' => $draft,
            'note' => $note,
        ];
    }

    /**
     * ffprobe 解析节目/流/PID；target 可为文件或 udp/rtp/http/rtsp/rtmp/srt URL。
     *
     * @return array<string,mixed>
     */
    public function probeStream(string $target): array
    {
        $target = trim($target);
        if ($target === '') {
            throw new \RuntimeException('解析目标不能为空');
        }
        $isFile = preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $target) === 1;
        if (!$isFile) {
            $scheme = strtolower((string)(parse_url($target, PHP_URL_SCHEME) ?? ''));
            if (!in_array($scheme, ['udp', 'rtp', 'http', 'https', 'rtsp', 'rtmp', 'rtmps', 'srt', 'file'], true)) {
                throw new \RuntimeException('不支持的解析协议（可用 file/udp/rtp/http/https/rtsp/rtmp/srt）');
            }
        } elseif (!is_file($target)) {
            throw new \RuntimeException('文件不存在');
        }
        if (!$this->executable($this->ffprobe)) {
            throw new \RuntimeException('解析工具不可用（ffprobe 未配置或不可执行）');
        }

        $result = $this->run([$this->ffprobe, '-v', 'error', '-print_format', 'json', '-show_programs',
            '-show_streams', '-show_format', '-i', $target], 20);
        if ($result['timed_out']) {
            throw new \RuntimeException('解析超时（20s）');
        }
        $data = json_decode($result['stdout'], true);
        if (!is_array($data)) {
            $detail = trim($result['stderr']);
            throw new \RuntimeException('无法解析该输入' . ($detail !== '' ? '：' . mb_substr($detail, 0, 300) : ''));
        }

        $programs = [];
        foreach (($data['programs'] ?? []) as $program) {
            if (!is_array($program)) {
                continue;
            }
            $tags = is_array($program['tags'] ?? null) ? $program['tags'] : [];
            $programs[] = [
                'program_id' => (int)($program['program_id'] ?? 0),
                'pmt_pid' => $this->pidOf($program['pmt_pid'] ?? null),
                'service_name' => (string)($tags['service_name'] ?? ''),
                'service_provider' => (string)($tags['service_provider'] ?? ''),
            ];
        }

        $streams = [];
        foreach (($data['streams'] ?? []) as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            $type = (string)($stream['codec_type'] ?? '');
            $streams[] = [
                'index' => (int)($stream['index'] ?? 0),
                'pid' => $this->pidOf($stream['id'] ?? null),
                'type' => in_array($type, ['video', 'audio', 'data'], true) ? $type : 'data',
                'codec' => (string)($stream['codec_name'] ?? ''),
                'language' => (string)($tags['language'] ?? ''),
                'bit_rate' => (int)($stream['bit_rate'] ?? 0),
            ];
        }

        $suggested = $this->suggestName(['programs' => $programs], null, $target);
        return [
            'target' => $target,
            'format' => (string)($data['format']['format_name'] ?? ''),
            'programs' => $programs,
            'streams' => $streams,
            'suggested_name' => $suggested,
            'draft' => $this->draft($target, ['programs' => $programs, 'streams' => $streams], $suggested),
        ];
    }

    /**
     * 生成停用草稿；PID 选择同时写入 pid 与 index（index 来自本次解析结果）。
     *
     * @param array<string,mixed>|null $probe
     */
    public function draft(string $url, ?array $probe, string $suggestedName): string
    {
        $lines = [
            '#type transcode',
            '#enabled false',
            '#inputs.0.url ' . $url,
        ];
        $streams = is_array($probe['streams'] ?? null) ? $probe['streams'] : [];
        $picked = 0;
        foreach ($streams as $stream) {
            if (!is_array($stream) || ($stream['type'] ?? '') === 'data' && ($stream['codec'] ?? '') === '') {
                continue;
            }
            if (!isset($stream['pid']) || !isset($stream['index'])) {
                continue;
            }
            $n = $picked++;
            $lines[] = "#inputs.0.streams.{$n}.pid " . (int)$stream['pid'];
            $lines[] = "#inputs.0.streams.{$n}.index " . (int)$stream['index'];
            $lines[] = "#inputs.0.streams.{$n}.type " . (string)$stream['type'];
            if (($stream['codec'] ?? '') !== '') {
                $lines[] = "#inputs.0.streams.{$n}.codec " . (string)$stream['codec'];
            }
            if (($stream['language'] ?? '') !== '') {
                $lines[] = "#inputs.0.streams.{$n}.language " . (string)$stream['language'];
            }
        }
        $lines[] = '#outputs.0.name hls';
        $lines[] = '#outputs.0.type hls';
        $lines[] = '#outputs.0.profile copy';
        $lines[] = '#outputs.0.path /tmp/live-' . $suggestedName;
        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string,mixed>|null $probe
     * @param array<string,mixed>|null $session
     */
    private function suggestName(?array $probe, ?array $session, string $target = ''): string
    {
        foreach (($probe['programs'] ?? []) as $program) {
            $name = trim((string)($program['service_name'] ?? ''));
            if ($name !== '') {
                return $this->sanitizeName($name);
            }
        }
        $host = '';
        $port = 0;
        if (is_array($session)) {
            $host = (string)($session['dst'] ?? '');
            $port = (int)($session['dst_port'] ?? 0);
        } elseif ($target !== '') {
            $parsed = parse_url($target);
            $host = is_array($parsed) ? (string)($parsed['host'] ?? '') : '';
            $port = is_array($parsed) ? (int)($parsed['port'] ?? 0) : 0;
        }
        return $this->sanitizeName('udp-' . ($host !== '' ? $host : 'stream') . ($port > 0 ? '-' . $port : ''));
    }

    private function sanitizeName(string $name): string
    {
        $name = strtolower(trim($name));
        $name = preg_replace('/[^a-z0-9._-]+/', '-', $name) ?? '';
        $name = trim($name, '-_.');
        if ($name === '') {
            $name = 'udp-' . date('His');
        }
        return substr($name, 0, 32);
    }

    /**
     * @param array<string,mixed>|null $probe
     * @return array<string,mixed>|null
     */
    private function probeCapturedSession(string $pcap, int $port, string $dir): ?array
    {
        if ($port <= 0) {
            return null;
        }
        $ts = $dir . '/session.ts';
        $result = $this->run([$this->tshark, '-r', $pcap, '-Y', 'udp.dstport==' . $port . ' || udp.srcport==' . $port,
            '-T', 'fields', '-e', 'data.data', '-c', '20000'], 30);
        $hex = preg_replace('/[^0-9a-fA-F]/', '', $result['stdout']) ?? '';
        if (strlen($hex) < 188 * 2) {
            return null;
        }
        $binary = @hex2bin(substr($hex, 0, 188 * 2 * 5000));
        if ($binary === false || $binary === '') {
            return null;
        }
        file_put_contents($ts, $binary);
        try {
            $probe = $this->probeStream($ts);
        } catch (\Throwable $e) {
            return null;
        } finally {
            @unlink($ts);
        }
        return is_array($probe) ? $probe : null;
    }

    private function udpUrl(string $host, int $port): string
    {
        if (preg_match('/^(?:22[4-9]|23\d)\./', $host) === 1) {
            return 'udp://@' . $host . ':' . $port;
        }
        return 'udp://' . $host . ':' . $port;
    }

    private function pidOf(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (ctype_digit($value)) {
                return (int)$value;
            }
            if (preg_match('/^0x([0-9a-fA-F]+)$/', $value, $m) === 1) {
                return (int)hexdec($m[1]);
            }
        }
        return null;
    }

    private function executable(string $path): bool
    {
        if ($this->exec !== null) {
            return $path !== '';
        }
        if ($path === '') {
            return false;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            return is_file($path);
        }
        return is_file($path) && is_executable($path);
    }

    /**
     * 抓包：到时间发送 SIGINT 让 tcpdump 刷新并退出。
     *
     * @param list<string> $argv
     * @return array{code:int,stdout:string,stderr:string,timed_out:bool}
     */
    private function runCapture(array $argv, int $seconds): array
    {
        if ($this->exec !== null) {
            return ($this->exec)($argv, $seconds + 5);
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes, null, ['PATH' => '/usr/bin:/bin:/sbin:/usr/sbin', 'LANG' => 'C']);
        if (!is_resource($process)) {
            throw new \RuntimeException('无法启动抓包工具');
        }
        $pid = (int)(proc_get_status($process)['pid'] ?? 0);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $seconds;
        $interrupted = false;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (!$interrupted && microtime(true) >= $deadline) {
                $interrupted = true;
                if ($pid > 0 && function_exists('posix_kill')) {
                    @posix_kill($pid, 2);
                } else {
                    @proc_terminate($process, 2);
                }
            }
            if ($interrupted && microtime(true) > $deadline + 5) {
                if ($pid > 0 && function_exists('posix_kill')) {
                    @posix_kill($pid, 9);
                }
                @proc_terminate($process, 9);
                break;
            }
            $stdout .= (string)@stream_get_contents($pipes[1]);
            $stderr .= (string)@stream_get_contents($pipes[2]);
            if (strlen($stdout) > self::MAX_OUTPUT_BYTES) {
                $stdout = substr($stdout, 0, self::MAX_OUTPUT_BYTES);
            }
            if (strlen($stderr) > self::MAX_OUTPUT_BYTES) {
                $stderr = substr($stderr, 0, self::MAX_OUTPUT_BYTES);
            }
            usleep(100000);
        }
        $stdout .= (string)@stream_get_contents($pipes[1]);
        $stderr .= (string)@stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false];
    }

    /**
     * @param list<string> $argv
     * @return array{code:int,stdout:string,stderr:string,timed_out:bool}
     */
    private function run(array $argv, int $timeoutSeconds): array
    {
        if ($this->exec !== null) {
            return ($this->exec)($argv, $timeoutSeconds);
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes, null, ['PATH' => '/usr/bin:/bin:/sbin:/usr/sbin', 'LANG' => 'C']);
        if (!is_resource($process)) {
            throw new \RuntimeException('无法启动工具：' . ($argv[0] ?? ''));
        }
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                @proc_terminate($process, 9);
                break;
            }
            $stdout .= (string)@stream_get_contents($pipes[1]);
            $stderr .= (string)@stream_get_contents($pipes[2]);
            if (strlen($stdout) > self::MAX_OUTPUT_BYTES) {
                @proc_terminate($process, 9);
                $stdout = substr($stdout, 0, self::MAX_OUTPUT_BYTES);
                break;
            }
            usleep(50000);
        }
        $stdout .= (string)@stream_get_contents($pipes[1]);
        $stderr .= (string)@stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
    }
}
