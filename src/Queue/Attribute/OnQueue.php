<?php

declare(strict_types=1);

namespace Lyxvo\Queue\Attribute;

/** The queue a job goes to unless push() names one. Default: "default". */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class OnQueue
{
    public function __construct(public string $name)
    {
    }
}
