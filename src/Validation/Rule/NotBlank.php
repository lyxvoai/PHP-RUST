<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

/** Not empty after trimming whitespace (strings) and not an empty list. */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class NotBlank implements Rule
{
    public function check(mixed $value): ?string
    {
        return (is_string($value) && trim($value) === '') || $value === [] ? 'Must not be empty.' : null;
    }
}
