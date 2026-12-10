<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * 运行期钩子（T4-39）。
 *
 * 频道 `hooks[]` 在启动/停止流程中由守护进程执行；Web 进程不执行任何脚本。
 * 安全约束：脚本必须位于 hooks 目录内（禁止 `..` 与符号链接逃逸）、argv 直传不经 shell、
 * 参数逐项校验、执行前要求 owner 为 root 或守护进程用户且组/其他不可写、默认 10s 超时。
 */
final class HookRunner
{
    public const PHASES = ['pre_start', 'post_start', 'pre_stop', 'post_stop'];
    private const MAX_OUTPUT = 65536;
    private const MAX_ARGS = 32;
    private const MAX_ARG_LENGTH = 512;

    public function __construct(
        private readonly ?StateStore $store,
        private readonly string $hooksDir,
    ) {}

    public function hooksDir(): string
    {
        return rtrim($this->hooksDir, '/\\');
    }

    /**
     * 归一化并校验 hooks（plan/dry-run 与运行期共用）。错误写入 $errors，调用方决定是否 fatal。
     *
     * @param mixed $raw
     * @return list<array{phase:string,script:string,args:list<string>,timeout:int,fatal:bool}>
     */
    public function normalize(mixed $raw, array &$errors): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            $errors[] = 'hooks 必须是数组';
            return [];
        }

        $hooks = [];
        $count = 0;
        foreach ($raw as $index => $item) {
            if (++$count > 32) {
                $errors[] = 'hooks 最多 32 条';
                break;
            }
            if (!is_array($item)) {
                $errors[] = "hooks.{$index} 必须是对象";
                continue;
            }
            $phase = strtolower(trim((string)($item['phase'] ?? 'pre_start')));
            if (!in_array($phase, self::PHASES, true)) {
                $errors[] = "hooks.{$index}.phase 只能是 pre_start/post_start/pre_stop/post_stop";
                continue;
            }
            $script = trim((string)($item['script'] ?? ''));
            if ($script === '') {
                $errors[] = "hooks.{$index}.script 不能为空";
                continue;
            }
            $resolved = $this->resolveScript($script);
            if ($resolved === null) {
                $errors[] = "hooks.{$index}.script 不在允许目录内或包含符号链接: {$script}";
                continue;
            }

            $args = $item['args'] ?? [];
            if (is_string($args)) {
                $args = [$args];
            }
            if (!is_array($args)) {
                $errors[] = "hooks.{$index}.args 必须是数组";
                continue;
            }
            if (count($args) > self::MAX_ARGS) {
                $errors[] = "hooks.{$index}.args 最多 " . self::MAX_ARGS . ' 个';
                continue;
            }
            $argv = [];
            $bad = false;
            foreach ($args as $arg) {
                if (!is_scalar($arg)) {
                    $bad = true;
                    break;
                }
                $value = (string)$arg;
                if (strlen($value) > self::MAX_ARG_LENGTH || str_contains($value, "\0") || str_contains($value, "\n")) {
                    $bad = true;
                    break;
                }
                $argv[] = $value;
            }
            if ($bad) {
                $errors[] = "hooks.{$index}.args 含非法参数（超长/换行/非标量）";
                continue;
            }

            $hooks[] = [
                'phase' => $phase,
                'script' => $resolved,
                'args' => $argv,
                'timeout' => $this->parseTimeout($item['timeout'] ?? '10s'),
                'fatal' => filter_var($item['fatal'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }
        return $hooks;
    }

    /**
     * 执行某个阶段的所有钩子；fatal 失败时立即返回失败（后续钩子不再执行）。
     *
     * @param list<array{phase:string,script:string,args:list<string>,timeout:int,fatal:bool}> $hooks
     * @return array{ok:bool,results:list<array<string,mixed>>,failed:array<string,mixed>|null}
     */
    public function run(array $hooks, string $phase, string $channel, ?string $taskId = null): array
    {
        if ($this->store === null) {
            throw new \RuntimeException('HookRunner 未绑定状态库，不能执行钩子');
        }
        $results = [];
        foreach ($hooks as $hook) {
            if (($hook['phase'] ?? '') !== $phase) {
                continue;
            }
            $result = $this->execute($hook, $channel);
            $result['phase'] = $phase;
            $result['script'] = $hook['script'];
            $detail = sprintf(
                'phase=%s script=%s exit=%s%s',
                $phase,
                basename($hook['script']),
                $result['exit_code'] ?? 'null',
                $result['timed_out'] ? ' timeout=1' : ''
            );
            $this->store->addEvent(
                $taskId,
                $channel,
                $result['ok'] ? 'hook.ok' : 'hook.failed',
                null,
                $result['ok'] ? 'ok' : 'failed',
                mb_substr($result['output'], 0, 2000),
                $detail
            );
            $results[] = $result;
            if (!$result['ok'] && (bool)$hook['fatal']) {
                $this->store->addEvent($taskId, $channel, 'hook.fatal', null, 'failed', $result['error'], $detail);
                return ['ok' => false, 'results' => $results, 'failed' => $result];
            }
        }
        return ['ok' => true, 'results' => $results, 'failed' => null];
    }

    /**
     * @param array{phase:string,script:string,args:list<string>,timeout:int,fatal:bool} $hook
     * @return array{ok:bool,exit_code:?int,exit_signal:?int,timed_out:bool,output:string,error:string}
     */
    private function execute(array $hook, string $channel): array
    {
        $script = (string)$hook['script'];
        $security = $this->checkPermissions($script);
        if ($security !== null) {
            return ['ok' => false, 'exit_code' => null, 'exit_signal' => null, 'timed_out' => false, 'output' => '', 'error' => $security];
        }

        $argv = array_merge([$script], $hook['args']);
        $setsid = DIRECTORY_SEPARATOR === '/' && is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : null;
        if ($setsid !== null) {
            array_unshift($argv, $setsid);
        }
        $descriptors = [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes, $this->hooksDir(), ['PATH' => '/usr/bin:/bin', 'LANG' => 'C']);
        if (!is_resource($process)) {
            return ['ok' => false, 'exit_code' => null, 'exit_signal' => null, 'timed_out' => false, 'output' => '', 'error' => '无法执行钩子脚本'];
        }

        $status = proc_get_status($process);
        $pid = (int)($status['pid'] ?? 0);
        $deadline = microtime(true) + max(1, (int)$hook['timeout']);
        $output = '';
        $timedOut = false;
        foreach ([1, 2] as $fd) {
            stream_set_blocking($pipes[$fd], false);
        }
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ($open !== []) {
            if (microtime(true) > $deadline) {
                $timedOut = true;
                $this->kill($process, $pid);
                break;
            }
            $read = array_values($open);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 100000);
            if ($ready === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = (string)fread($stream, 8192);
                if ($chunk === '' && feof($stream)) {
                    foreach ($open as $key => $candidate) {
                        if ($candidate === $stream) {
                            unset($open[$key]);
                        }
                    }
                    continue;
                }
                if (strlen($output) < self::MAX_OUTPUT) {
                    $output .= $chunk;
                }
            }
        }
        foreach ([1, 2] as $fd) {
            if (is_resource($pipes[$fd])) {
                $tail = (string)stream_get_contents($pipes[$fd]);
                if ($tail !== '' && strlen($output) < self::MAX_OUTPUT) {
                    $output .= $tail;
                }
                fclose($pipes[$fd]);
            }
        }
        if ($timedOut) {
            proc_terminate($process, 9);
        }
        $exitCode = proc_close($process);
        $signal = null;
        $output = trim($output);
        if ($output === '') {
            $output = '';
        }
        $ok = !$timedOut && $exitCode === 0;
        $error = $ok ? '' : ($timedOut ? '钩子执行超时' : "钩子退出码 {$exitCode}");
        if ($output !== '') {
            $error = $error !== '' ? $error . '：' . mb_substr($output, 0, 500) : mb_substr($output, 0, 500);
        }
        return [
            'ok' => $ok,
            'exit_code' => $exitCode >= 0 ? $exitCode : null,
            'exit_signal' => $signal,
            'timed_out' => $timedOut,
            'output' => $output,
            'error' => $error,
        ];
    }

    /**
     * @param resource $process
     */
    private function kill($process, int $pid): void
    {
        if ($pid > 0 && function_exists('posix_kill')) {
            @posix_kill(-$pid, 9);
            @posix_kill($pid, 9);
        }
        @proc_terminate($process, 9);
    }

    private function checkPermissions(string $script): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return null;
        }
        $stat = @stat($script);
        if (!is_array($stat)) {
            return '无法读取脚本属性';
        }
        $owner = (int)$stat['uid'];
        $euid = function_exists('posix_geteuid') ? (int)posix_geteuid() : $owner;
        if ($owner !== 0 && $owner !== $euid) {
            return '脚本属主必须是 root 或守护进程用户';
        }
        if (((int)$stat['mode'] & 0022) !== 0) {
            return '脚本不能允许组/其他用户写入（权限需 0750 或更严）';
        }
        return null;
    }

    private function resolveScript(string $script): ?string
    {
        $base = realpath($this->hooksDir());
        if ($base === false) {
            $base = $this->hooksDir();
        }
        $base = rtrim($base, '/\\');

        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $script) === 1) {
            return null;
        }
        $candidate = preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $script) === 1
            ? $script
            : $base . DIRECTORY_SEPARATOR . $script;
        if (is_link($candidate)) {
            return null;
        }
        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            return null;
        }
        $prefix = rtrim($base, '/\\') . DIRECTORY_SEPARATOR;
        if (!str_starts_with($real, $prefix)) {
            return null;
        }
        return $real;
    }

    private function parseTimeout(mixed $value): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return max(1, min(600, (int)$value));
        }
        if (is_string($value) && preg_match('/^(\d+)([smh])$/', $value, $m) === 1) {
            $seconds = (int)$m[1] * match ($m[2]) {
                's' => 1,
                'm' => 60,
                'h' => 3600,
                default => 1,
            };
            return max(1, min(600, $seconds));
        }
        return 10;
    }
}
