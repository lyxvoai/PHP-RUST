<?php

declare(strict_types=1);

namespace Lyxvo\Database\Attribute;

/** A column left out of toArray() and JSON output (password hashes, secrets). */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Hidden
{
}
