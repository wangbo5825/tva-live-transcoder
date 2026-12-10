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
