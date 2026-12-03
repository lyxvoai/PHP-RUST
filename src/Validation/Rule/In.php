<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

/** One of the listed values. For fixed sets, a backed enum type also works. */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class In implements Rule
{
    /** @param list<string|int> $values */
    public function __construct(public readonly array $values)
    {
    }

    public function check(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return in_array($value, $this->values, true) ? null : 'Must be one of: ' . implode(', ', $this->values) . '.';
    }
}
