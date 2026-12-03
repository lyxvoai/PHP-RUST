<?php

declare(strict_types=1);

namespace Lyxvo\Queue;

/** A reserved job as the worker sees it. */
final readonly class Envelope
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public int|string $id,
        public string $queue,
        public string $class,
        public array $data,
        public int $attempts,
    ) {
    }
}
