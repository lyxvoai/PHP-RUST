<?php

declare(strict_types=1);

namespace Lyxvo\Database\Attribute;

/** A public property that is not a column. */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Ignore
{
}
