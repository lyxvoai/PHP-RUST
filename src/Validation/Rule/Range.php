<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

/** Numeric range, inclusive. */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Range implements Rule
{
    public function __construct(public readonly int|float|null $min = null, public readonly int|float|null $max = null)
    {
    }

    public function check(mixed $value): ?string
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        if ($this->min !== null && $value < $this->min) {
            return "Must be at least {$this->min}.";
        }
        if ($this->max !== null && $value > $this->max) {
            return "Must be at most {$this->max}.";
        }
        return null;
    }
}
