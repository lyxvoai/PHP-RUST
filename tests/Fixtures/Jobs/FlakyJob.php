<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures\Jobs;

use Lyxvo\Queue\Attribute\Retry;
use Lyxvo\Queue\Job;

#[Retry(times: 3, backoff: 0)]
final class FlakyJob implements Job
{
    public static int $calls = 0;

    public function __construct(public int $failTimes)
    {
    }

    public function handle(): void
    {
        if (++self::$calls <= $this->failTimes) {
            throw new \RuntimeException('flaky ' . self::$calls);
        }
    }
}
