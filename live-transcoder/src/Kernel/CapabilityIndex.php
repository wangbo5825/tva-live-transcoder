<?php

declare(strict_types=1);

namespace Streaming\Kernel;

final class CapabilityIndex
{
    /**
     * @param array<string,true> $encoders
     * @param array<string,true> $filters
     * @param array<string,true> $protocols
     * @param array<string,true> $muxers
     * @param array<string,true> $demuxers
     */
    public function __construct(
        public readonly array $encoders = [],
        public readonly array $filters = [],
        public readonly array $protocols = [],
        public readonly array $muxers = [],
        public readonly array $demuxers = [],
        public readonly string $version = '',
        public readonly bool $available = false,
        public readonly string $error = '',
    ) {}

    public function hasEncoder(string $name): bool
    {
        return isset($this->encoders[$name]);
    }

    public function hasFilter(string $name): bool
    {
        return isset($this->filters[$name]);
    }

    public function hasProtocol(string $name): bool
    {
        return isset($this->protocols[$name]);
    }

    public function hasMuxer(string $name): bool
    {
        return isset($this->muxers[$name]);
    }

    public function hasDemuxer(string $name): bool
    {
        return isset($this->demuxers[$name]);
    }

    public function summary(): array
    {
        return [
            'available' => $this->available,
            'version' => $this->version,
            'error' => $this->error,
            'encoders' => count($this->encoders),
            'filters' => count($this->filters),
            'protocols' => count($this->protocols),
            'muxers' => count($this->muxers),
            'demuxers' => count($this->demuxers),
        ];
    }
}
