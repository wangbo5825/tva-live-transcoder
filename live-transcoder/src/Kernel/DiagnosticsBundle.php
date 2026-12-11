<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 诊断包（T4-19）：doctor 结果 + JSON 摘要 + 日志尾部，日志内容脱敏后打包。
 */
final class DiagnosticsBundle
{
    private const MAX_LOG_BYTES = 262144;

    /**
     * @param array<string,mixed> $doctor DoctorReport::collect() 的结果
     * @param list<array{pid:int,cmd:string}> $orphans
     * @param array<string,string> $logs 文件名 => 内容（只允许纯文件名）
     * @return string 生成的 zip 临时文件路径
     */
    public static function build(array $doctor, array $orphans, array $logs): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tva-diag-');
        if ($file === false) {
            throw new \RuntimeException('无法创建诊断包');
        }
        @unlink($file);
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($file);
            throw new \RuntimeException('无法创建诊断包');
        }

        $summary = $doctor;
        $summary['orphan_processes'] = $orphans;
        $summary['generated_at'] = time();
        $zip->addFromString(
            'summary.json',
            (string)json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        $zip->addFromString('doctor.txt', implode("\n", DoctorReport::lines($doctor)) . "\n");
        foreach ($logs as $name => $content) {
            $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$name) ?: 'log.txt';
            $tail = self::tail($content, self::MAX_LOG_BYTES);
            $zip->addFromString('logs/' . $safe, IncidentRecorder::sanitize($tail));
        }
        $zip->close();
        return $file;
    }

    private static function tail(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        return substr($text, -$maxBytes);
    }
}
