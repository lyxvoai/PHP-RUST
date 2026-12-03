<?php

declare(strict_types=1);

namespace Lyxvo\Queue\Attribute;

/**
 * How often a failing job is tried and how long to wait between tries
 * (seconds; the last value repeats). Default: 1 try.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Retry
{
    /** @param int|list<int> $backoff */
    public function __construct(public int $times = 3, public int|array $backoff = [10, 60, 300])
    {
    }
}
