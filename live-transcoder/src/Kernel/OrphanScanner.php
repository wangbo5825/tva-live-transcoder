<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 孤儿进程检测（T4-19 诊断）：本安装目录下已不被任务表跟踪的转码进程。
 *
 * 只统计带本安装路径标记的进程（transcoderd / 媒体输出 / 实例日志），避免把
 * Web 服务进程也算进去；仅 Linux（/proc）可用，其他平台返回空列表。
 */
final class OrphanScanner
{
    private const MARKERS = ['/bin/transcoderd', '/var/media/', '/var/log/instances'];
    /** R3：控制面辅助脚本不是转码子进程，即使命令行带 media 路径也不能当孤儿。 */
    private const CONTROL_HELPERS = ['tva-publish-finalize', 'tva-plugin', 'tvatask'];

    /**
     * @param list<int> $trackedPids 任务表里记录的 pid（存活与否由调用方决定）
     * @return list<array{pid:int,cmd:string,program:string,script:string}>
     */
    public static function scan(string $root, array $trackedPids, int $selfPid, string $procRoot = '/proc'): array
    {
        $root = rtrim($root, '/\\');
        if ($root === '' || !is_dir($procRoot)) {
            return [];
        }
        $tracked = [];
        foreach ($trackedPids as $pid) {
            $tracked[(int)$pid] = true;
        }
        $tracked[$selfPid] = true;

        $orphans = [];
        foreach (glob($procRoot . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
            $pid = (int)basename($dir);
            if ($pid <= 0 || isset($tracked[$pid])) {
                continue;
            }
            $raw = @file_get_contents($dir . '/cmdline');
            if ($raw === false || $raw === '') {
                continue;
            }
            $tokens = self::tokens($raw);
            if ($tokens === [] || self::isControlHelperTokens($tokens)) {
                continue;
            }
            $cmd = trim(str_replace("\0", ' ', $raw));
            if ($cmd === '' || !str_contains($cmd, $root)) {
                continue;
            }
            $marked = false;
            foreach (self::MARKERS as $marker) {
                if (str_contains($cmd, $root . $marker)) {
                    $marked = true;
                    break;
                }
            }
            if (!$marked) {
                continue;
            }
            [$program, $script] = self::programAndScript($tokens);
            $orphans[] = [
                'pid' => $pid,
                'cmd' => mb_substr($cmd, 0, 300),
                'program' => $program,
                'script' => $script,
            ];
        }
        return $orphans;
    }

    /**
     * R3：只有真正的转码子进程（可执行 ffmpeg / 批处理 tva-sprite）才由回收器终止；
     * 控制面辅助进程（tva-publish-finalize 等）与其它普通进程不回收。
     *
     * @param array<string,mixed> $orphan
     * @param list<string> $allowedPrograms 额外允许的可执行路径（如配置的 ffmpeg 路径）
     */
    public static function isTranscodeOrphan(array $orphan, array $allowedPrograms = []): bool
    {
        $program = strtolower((string)($orphan['program'] ?? ''));
        $script = strtolower((string)($orphan['script'] ?? ''));
        if ($program === '' && $script === '') {
            $cmd = trim((string)($orphan['cmd'] ?? ''));
            $tokens = $cmd === '' ? [] : (preg_split('/\s+/', $cmd) ?: []);
            if (self::isControlHelperTokens($tokens)) {
                return false;
            }
            [$program, $script] = self::programAndScript($tokens);
        }
        if (in_array($program, self::CONTROL_HELPERS, true) || in_array($script, self::CONTROL_HELPERS, true)) {
            return false;
        }
        $allowed = ['ffmpeg'];
        foreach ($allowedPrograms as $candidate) {
            $base = strtolower(basename((string)$candidate));
            if ($base !== '') {
                $allowed[] = $base;
            }
        }
        if (in_array($program, $allowed, true)) {
            return true;
        }
        // 包装脚本形式的转码引擎（如名为 ffmpeg 的 shell 包装器）按脚本名同样视为转码子进程。
        return $script !== '' && (in_array($script, $allowed, true) || in_array($script, ['tva-sprite'], true));
    }

    public static function isControlHelperCommand(string $cmd): bool
    {
        $tokens = preg_split('/\s+/', trim($cmd)) ?: [];
        return self::isControlHelperTokens($tokens);
    }

    /**
     * @return list<string>
     */
    private static function tokens(string $raw): array
    {
        $parts = explode("\0", rtrim($raw, "\0"));
        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param list<string> $tokens
     */
    private static function isControlHelperTokens(array $tokens): bool
    {
        foreach ($tokens as $token) {
            $base = strtolower(basename((string)$token));
            if (in_array($base, self::CONTROL_HELPERS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 解析实际可执行程序与解释器脚本名（php/frankenphp/sh 包装脚本均兼容）。
     *
     * @param list<string> $tokens
     * @return array{0:string,1:string} [program, script]
     */
    private static function programAndScript(array $tokens): array
    {
        $program = strtolower(basename((string)($tokens[0] ?? '')));
        $isInterp = in_array($program, ['sh', 'bash', 'dash', 'ash', 'env', 'frankenphp'], true)
            || preg_match('/^php\d*(?:\.\d+)*$/', $program) === 1;
        if (!$isInterp) {
            return [$program, ''];
        }
        $script = '';
        for ($i = 1, $n = count($tokens); $i < $n; $i++) {
            $token = (string)$tokens[$i];
            if ($token === '' || str_starts_with($token, '-')) {
                continue;
            }
            $base = strtolower(basename($token));
            if ($base === 'php-cli' || in_array($base, ['php', 'php-cli', 'frankenphp', 'sh', 'bash', 'dash', 'ash', 'env'], true)
                || preg_match('/^php\d*(?:\.\d+)*$/', $base) === 1) {
                continue;
            }
            $script = $base;
            break;
        }
        return [$program, $script];
    }
}
