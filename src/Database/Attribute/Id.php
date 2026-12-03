<?php

declare(strict_types=1);

namespace Lyxvo\Database\Attribute;

/** The primary key property of a model. Default: `$id`. */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Id
{
}
