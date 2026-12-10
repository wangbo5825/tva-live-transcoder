<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Infrastructure\StateStore;

/**
 * 故障日志快照（T4-29）。
 *
 * 只抓首 50 行 + 末 200 行，单段不超过 32KB；不整份读日志（实例日志可达 500MB，
 * 出故障时整读会把 daemon 读 OOM）。落库前对 URL 凭据与 token/password/secret 做掩码。
 * 记录 log_bytes（原日志大小）与 snapshot_bytes（实际抓到的字节数）。
 */
final class IncidentRecorder
{
    private const HEAD_LINES = 50;
    private const TAIL_LINES = 200;
    private const TAIL_WINDOW = 65536;
    private const MAX_SEGMENT_BYTES = 32768;

    public function __construct(private readonly StateStore $store)
    {
    }

    public function capture(
        string $channel,
        array $task,
        string $reason,
        ?int $exitCode = null,
        ?int $exitSignal = null,
    ): int {
        $taskId = (string)($task['id'] ?? '');
        $run = $taskId !== '' ? $this->store->latestRun($taskId) : null;
        $logPath = (string)($run['log_path'] ?? '');
        [$head, $tail, $snapshotBytes, $logBytes] = $this->snapshot($logPath);
        // C6：日志缺失或为空时不再落 0 字节快照（会让人误以为抓到了空日志），
        // 只记一条 incident.skipped 事件说明原因。
        if ($logBytes <= 0 || ($head === '' && $tail === '')) {
            $this->store->addEvent(
                $taskId !== '' ? $taskId : null,
                $channel,
                'incident.skipped',
                null,
                $reason,
                'log_missing',
                'log_missing log_path=' . ($logPath !== '' ? $logPath : '(none)') . ' log_bytes=' . $logBytes,
            );
            return 0;
        }
        $id = $this->store->addIncident(
            $channel,
            $reason,
            $taskId,
            (string)($run['id'] ?? ($task['run_id'] ?? '')),
            $exitCode,
            $exitSignal,
            $logPath,
            $head,
            $tail,
            $logBytes,
            $snapshotBytes,
        );
        $this->store->addEvent(
            $taskId !== '' ? $taskId : null,
            $channel,
            'incident.captured',
            null,
            $reason,
            'snapshot',
            'id=' . $id . ' log_bytes=' . $logBytes . ' snapshot_bytes=' . $snapshotBytes,
        );
        return $id;
    }

    /**
     * @return array{0:string,1:string,2:int,3:int} [head, tail, snapshot_bytes, log_bytes]
     */
    private function snapshot(string $logPath): array
    {
        if ($logPath === '' || !is_file($logPath)) {
            return ['', '', 0, 0];
        }
        $size = (int)(@filesize($logPath) ?: 0);
        if ($size <= 0) {
            return ['', '', 0, 0];
        }

        [$head, $tail] = $this->readEnds($logPath, $size);
        $head = self::truncate(self::sanitize($head), self::MAX_SEGMENT_BYTES);
        $tail = self::truncate(self::sanitize($tail), self::MAX_SEGMENT_BYTES);
        return [$head, $tail, strlen($head) + strlen($tail), $size];
    }

    /**
     * 头 50 行 + 末 200 行；文件小于 64KB 时按总行数切分，避免 head/tail 重复。
     *
     * @return array{0:string,1:string}
     */
    private function readEnds(string $logPath, int $size): array
    {
        $handle = @fopen($logPath, 'rb');
        if (!is_resource($handle)) {
            return ['', ''];
        }

        $windowStart = max(0, $size - self::TAIL_WINDOW);
        if ($windowStart === 0) {
            // 小文件：一次读取后按总行数切分，head 只取 tail 之前的行，避免重复。
            $raw = (string)stream_get_contents($handle);
            fclose($handle);
            $lines = $this->splitLines($raw);
            $total = count($lines);
            $tailLines = $total > self::TAIL_LINES ? array_slice($lines, -self::TAIL_LINES) : $lines;
            $headCount = max(0, $total - self::TAIL_LINES);
            if ($headCount > self::HEAD_LINES) {
                $headCount = self::HEAD_LINES;
            }
            $headLines = $headCount > 0 ? array_slice($lines, 0, $headCount) : [];
            return [implode("\n", $headLines), implode("\n", $tailLines)];
        }

        $headLines = [];
        while (count($headLines) < self::HEAD_LINES && ($line = fgets($handle)) !== false) {
            $headLines[] = rtrim($line, "\r\n");
        }
        if (@fseek($handle, $windowStart) !== 0) {
            fclose($handle);
            return [implode("\n", $headLines), ''];
        }
        $chunk = (string)fread($handle, $size - $windowStart);
        fclose($handle);

        $lines = $this->splitLines($chunk);
        // 窗口起点可能落在行中间：第一行是半行，丢掉。
        if ($lines !== [] && $windowStart > 0) {
            array_shift($lines);
        }
        $tailLines = count($lines) > self::TAIL_LINES ? array_slice($lines, -self::TAIL_LINES) : $lines;
        return [implode("\n", $headLines), implode("\n", $tailLines)];
    }

    /**
     * @return list<string>
     */
    private function splitLines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }
        return $lines;
    }

    private static function truncate(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        return function_exists('mb_strcut')
            ? (string)mb_strcut($text, 0, $maxBytes, 'UTF-8')
            : substr($text, 0, $maxBytes);
    }

    /**
     * 只读日志尾部 N 行（不整读大文件），供快照与日志页复用。
     *
     * @return list<string>
     */
    public static function readTailLines(string $logPath, int $lines = 200, int $window = self::TAIL_WINDOW): array
    {
        $lines = max(1, $lines);
        if ($logPath === '' || !is_file($logPath)) {
            return [];
        }
        $size = (int)(@filesize($logPath) ?: 0);
        if ($size <= 0) {
            return [];
        }
        $handle = @fopen($logPath, 'rb');
        if (!is_resource($handle)) {
            return [];
        }
        $start = max(0, $size - max(1024, $window));
        if ($start > 0) {
            @fseek($handle, $start);
        }
        $chunk = (string)fread($handle, $size - $start);
        fclose($handle);
        $split = preg_split('/\r\n|\n|\r/', $chunk) ?: [];
        if ($split !== [] && end($split) === '') {
            array_pop($split);
        }
        if ($start > 0 && $split !== []) {
            array_shift($split); // 窗口起点可能落在行中间
        }
        return array_values(array_slice($split, -$lines));
    }

    /**
     * 掩码：`scheme://user:pass@host` → `scheme://***:***@host`；token/password/secret 等键值。
     */
    public static function sanitize(string $text): string
    {
        $text = preg_replace(
            '#([a-zA-Z][a-zA-Z0-9+.-]*://)([^/\s:@]+):([^/\s@]*)@#',
            '$1***:***@',
            $text
        ) ?? $text;
        $text = preg_replace(
            '#\b(token|password|passwd|secret|authorization|api[_-]?key)\s*[=:]\s*[^\s&,"\']+#i',
            '$1=***',
            $text
        ) ?? $text;
        return $text;
    }
}
