<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\PreflightCheck;
use Streaming\Contract\RuntimeContext;
use Streaming\Contract\TaskPlan;

final class PreflightException extends \RuntimeException
{
    public function __construct(public readonly array $results, string $message = '预检失败')
    {
        parent::__construct($message);
    }
}

final class PreflightRunner
{
    /** @var array<string,array{at:int,result:array<string,mixed>}> 同一进程内按 URL 缓存探测结果（默认 60s）。 */
    private static array $inputProbeCache = [];

    /**
     * T6-04 源预检：对主输入做一次 ffprobe（编码/分辨率/码率），带超时与缓存。
     * 探测失败不抛异常，只返回 ok=false；是否阻断由调用方（preflight.strictInput）决定。
     *
     * @return array{ok:bool,protocol:string,video:string,audio:string,width:int,height:int,bitrate:int,error:string,ms:int,cached:bool}
     */
    public function probeInput(string $ffprobe, string $url, int $timeoutSeconds = 4, int $ttlSeconds = 60): array
    {
        $timeoutSeconds = max(1, min(30, $timeoutSeconds));
        $key = $ffprobe . '|' . $url;
        $now = time();
        if (isset(self::$inputProbeCache[$key]) && $now - self::$inputProbeCache[$key]['at'] < $ttlSeconds) {
            $cached = self::$inputProbeCache[$key]['result'];
            $cached['cached'] = true;
            return $cached;
        }
        $started = microtime(true);
        $result = [
            'ok' => false,
            'protocol' => (string)parse_url($url, PHP_URL_SCHEME),
            'video' => '',
            'audio' => '',
            'width' => 0,
            'height' => 0,
            'bitrate' => 0,
            'error' => '',
            'ms' => 0,
            'cached' => false,
        ];
        $descriptors = [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $argv = [
            $ffprobe, '-v', 'error', '-print_format', 'json',
            '-show_entries', 'stream=codec_type,codec_name,width,height,bit_rate:format=bit_rate,duration',
            $url,
        ];
        $proc = @proc_open($argv, $descriptors, $pipes);
        if (!is_resource($proc)) {
            $result['error'] = '无法执行探测工具';
            $result['ms'] = (int)round((microtime(true) - $started) * 1000);
            self::$inputProbeCache[$key] = ['at' => $now, 'result' => $result];
            return $result;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                @proc_terminate($proc, 9);
                break;
            }
            $stdout .= (string)@stream_get_contents($pipes[1]);
            $stderr .= (string)@stream_get_contents($pipes[2]);
            usleep(50000);
        }
        $stdout .= (string)@stream_get_contents($pipes[1]);
        $stderr .= (string)@stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $result['ms'] = (int)round((microtime(true) - $started) * 1000);
        if ($timedOut) {
            $result['error'] = '探测超时（' . $timeoutSeconds . 's）';
        } elseif (trim($stdout) === '') {
            $result['error'] = trim($stderr) !== '' ? mb_substr(trim($stderr), 0, 200) : '探测无输出';
        } else {
            $data = json_decode(trim($stdout), true);
            if (!is_array($data)) {
                $result['error'] = '探测输出无法解析';
            } else {
                foreach ((array)($data['streams'] ?? []) as $stream) {
                    $type = (string)($stream['codec_type'] ?? '');
                    if ($type === 'video' && $result['video'] === '') {
                        $result['video'] = (string)($stream['codec_name'] ?? '');
                        $result['width'] = (int)($stream['width'] ?? 0);
                        $result['height'] = (int)($stream['height'] ?? 0);
                        $result['bitrate'] = (int)($stream['bit_rate'] ?? 0);
                    } elseif ($type === 'audio' && $result['audio'] === '') {
                        $result['audio'] = (string)($stream['codec_name'] ?? '');
                    }
                }
                if ($result['bitrate'] === 0) {
                    $result['bitrate'] = (int)($data['format']['bit_rate'] ?? 0);
                }
                $result['ok'] = $result['video'] !== '' || $result['audio'] !== '';
                if (!$result['ok']) {
                    $result['error'] = '没有可识别的音视频流';
                }
            }
        }
        self::$inputProbeCache[$key] = ['at' => $now, 'result' => $result];
        return $result;
    }

    /**
     * @return list<array{check:string,target:string,fatal:bool,ok:bool,message:string}>
     */
    public function run(TaskPlan $plan, RuntimeContext $context, bool $skip = false): array
    {
        $results = [];
        foreach ($plan->preflight as $check) {
            $results[] = $this->check($check, $context, $skip);
        }

        foreach ($results as $result) {
            if ($result['fatal'] && !$result['ok']) {
                throw new PreflightException($results, '预检失败: ' . $result['check'] . ' ' . $result['target']);
            }
        }

        return $results;
    }

    /**
     * @return array{check:string,target:string,fatal:bool,ok:bool,message:string}
     */
    private function check(PreflightCheck $check, RuntimeContext $context, bool $skip): array
    {
        if ($skip) {
            return [
                'check' => $check->check,
                'target' => $check->target,
                'fatal' => $check->fatal,
                'ok' => true,
                'message' => 'skipped',
            ];
        }

        $ok = match ($check->check) {
            'binary' => $this->binaryExists($check->target),
            'dir-writable' => $this->dirWritable($check->target),
            'output-target' => trim($check->target) !== '',
            'template' => trim($check->target) !== '',
            'filter' => $this->hasFilter($context, $check->target),
            'demuxer' => $this->hasDemuxer($context, $check->target),
            'protocol' => $this->hasProtocol($context, $check->target),
            'file' => $this->readableFile($check->target),
            default => true,
        };

        return [
            'check' => $check->check,
            'target' => $check->target,
            'fatal' => $check->fatal,
            'ok' => $ok,
            'message' => $ok ? 'ok' : ($check->message !== '' ? $check->message : 'failed'),
        ];
    }

    private function hasFilter(RuntimeContext $context, string $name): bool
    {
        $caps = $context->capabilities;
        return $caps !== null && $caps->available && $caps->hasFilter($name);
    }

    private function hasDemuxer(RuntimeContext $context, string $name): bool
    {
        $caps = $context->capabilities;
        return $caps !== null && $caps->available && $caps->hasDemuxer($name);
    }

    private function hasProtocol(RuntimeContext $context, string $name): bool
    {
        $caps = $context->capabilities;
        return $caps !== null && $caps->available && $caps->hasProtocol($name);
    }

    private function readableFile(string $path): bool
    {
        return $path !== '' && is_file($path) && is_readable($path);
    }

    private function binaryExists(string $binary): bool    {
        if ($binary === '') {
            return false;
        }
        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            return is_file($binary) && (is_executable($binary) || DIRECTORY_SEPARATOR === '\\');
        }
        $path = getenv('PATH') ?: '';
        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $binary;
            if (is_file($candidate) && (is_executable($candidate) || DIRECTORY_SEPARATOR === '\\')) {
                return true;
            }
        }
        return false;
    }

    private function dirWritable(string $dir): bool
    {
        $current = $dir;
        while ($current !== '' && $current !== '.' && $current !== DIRECTORY_SEPARATOR) {
            if (is_dir($current)) {
                return is_writable($current);
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }
        return false;
    }
}
