<?php

declare(strict_types=1);

namespace Lyxvo\Database\Attribute;

/** Maps a property to a column with a different name. */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    public function __construct(public string $name)
    {
    }
}
