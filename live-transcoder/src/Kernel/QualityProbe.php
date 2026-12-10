<?php

declare(strict_types=1);

namespace Streaming\Kernel;

final class QualityProbe
{
    private $runner;

    public function __construct(
        private readonly string $ffprobe,
        ?callable $runner = null,
        private readonly int $timeoutMs = 8000,
    ) {
        $this->runner = $runner;
    }

    /**
     * @return array{ok:bool,target:string,checks:list<array{name:string,ok:bool,detail:string}>,detail:string}
     */
    public function check(string $path): array
    {
        $target = $path;
        $playlist = null;
        if (is_dir($path)) {
            foreach (['playlist.m3u8', 'master.m3u8', 'manifest.mpd'] as $candidate) {
                $file = rtrim($path, '/\\') . '/' . $candidate;
                if (is_file($file)) {
                    $target = $file;
                    $playlist = $candidate !== 'manifest.mpd' ? $file : null;
                    break;
                }
            }
        } elseif (str_ends_with(strtolower($path), '.m3u8')) {
            $playlist = $path;
        }

        $playlistInfo = $playlist !== null ? $this->inspectPlaylist($playlist) : ['segments' => 0, 'endlist' => false];
        $probe = $this->runFfprobe($target);

        $checks = [];
        $streams = $probe['streams'];
        $hasVideo = false;
        $hasAudio = false;
        foreach ($streams as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') {
                $hasVideo = true;
            }
            if (($stream['codec_type'] ?? '') === 'audio') {
                $hasAudio = true;
            }
        }
        $checks[] = [
            'name' => 'streams',
            'ok' => $hasVideo || $hasAudio,
            'detail' => sprintf('video=%s audio=%s', $hasVideo ? 'yes' : 'no', $hasAudio ? 'yes' : 'no'),
        ];

        $backwards = 0;
        $prev = null;
        foreach ($probe['packets'] as $packet) {
            $pts = isset($packet['pts_time']) && is_numeric($packet['pts_time']) ? (float)$packet['pts_time'] : null;
            if ($pts === null) {
                continue;
            }
            if ($prev !== null && $pts < $prev - 0.5) {
                $backwards++;
            }
            $prev = $pts;
        }
        $checks[] = ['name' => 'timestamps', 'ok' => $backwards === 0, 'detail' => 'backwards=' . $backwards];

        $decodeErrors = 0;
        foreach (preg_split('/\R/', trim($probe['stderr'])) ?: [] as $line) {
            if (trim($line) !== '') {
                $decodeErrors++;
            }
        }
        $checks[] = ['name' => 'decode', 'ok' => $decodeErrors === 0, 'detail' => 'errors=' . $decodeErrors];

        $checks[] = [
            'name' => 'playlist',
            'ok' => $playlist === null || $playlistInfo['segments'] > 0,
            'detail' => sprintf('segments=%d endlist=%s', $playlistInfo['segments'], $playlistInfo['endlist'] ? 'yes' : 'no'),
        ];

        $ok = true;
        $details = [];
        foreach ($checks as $check) {
            if (!$check['ok']) {
                $ok = false;
            }
            $details[] = $check['name'] . ':' . ($check['ok'] ? 'ok' : 'fail');
        }

        return [
            'ok' => $ok,
            'target' => $target,
            'checks' => $checks,
            'detail' => implode(' ', $details),
        ];
    }

    /**
     * @return array{streams:list<array<string,mixed>>,packets:list<array<string,mixed>>,stderr:string}
     */
    private function runFfprobe(string $target): array
    {
        $argv = [
            $this->ffprobe,
            '-v', 'error',
            '-print_format', 'json',
            '-show_streams',
            '-show_packets',
            '-read_intervals', '%+5',
            $target,
        ];

        if (is_callable($this->runner)) {
            $result = ($this->runner)($argv);
        } else {
            $result = $this->runProcess($argv);
        }

        $decoded = json_decode((string)($result['stdout'] ?? ''), true);
        return [
            'streams' => is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [],
            'packets' => is_array($decoded['packets'] ?? null) ? $decoded['packets'] : [],
            'stderr' => (string)($result['stderr'] ?? ''),
        ];
    }

    /**
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runProcess(array $argv): array
    {
        $descriptors = [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['code' => 127, 'stdout' => '', 'stderr' => '无法执行 ffprobe'];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->timeoutMs / 1000;
        while (microtime(true) < $deadline) {
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            $status = proc_get_status($process);
            if (!($status['running'] ?? false)) {
                break;
            }
            usleep(50000);
        }
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        $status = proc_get_status($process);
        if ($status['running'] ?? false) {
            @proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @return array{segments:int,endlist:bool}
     */
    private function inspectPlaylist(string $file): array
    {
        if (!is_file($file)) {
            return ['segments' => 0, 'endlist' => false];
        }
        $content = (string)file_get_contents($file);
        $segments = preg_match_all('/^#EXTINF:/m', $content);
        return [
            'segments' => (int)$segments,
            'endlist' => str_contains($content, '#EXT-X-ENDLIST'),
        ];
    }
}
