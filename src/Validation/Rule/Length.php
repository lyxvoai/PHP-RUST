<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

/** String length in characters (or array size). */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Length implements Rule
{
    public function __construct(public readonly ?int $min = null, public readonly ?int $max = null)
    {
    }

    public function check(mixed $value): ?string
    {
        $n = is_array($value) ? count($value) : (is_string($value) ? mb_strlen($value) : null);
        if ($n === null) {
            return null;
        }
        $unit = is_array($value) ? 'items' : 'characters';
        if ($this->min !== null && $n < $this->min) {
            return "Must have at least {$this->min} {$unit}.";
        }
        if ($this->max !== null && $n > $this->max) {
            return "Must have at most {$this->max} {$unit}.";
        }
        return null;
    }
}
