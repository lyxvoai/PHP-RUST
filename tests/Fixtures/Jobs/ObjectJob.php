<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures\Jobs;

use Lyxvo\Queue\Job;

final class ObjectJob implements Job
{
    public function __construct(public \stdClass $thing)
    {
    }

    public function handle(): void
    {
    }
}
