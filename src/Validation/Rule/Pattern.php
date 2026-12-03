<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

/** Must match a regular expression, e.g. #[Pattern('/^[A-Z]{3}$/')] */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Pattern implements Rule
{
    public function __construct(public readonly string $regex, public readonly string $message = 'Has an invalid format.')
    {
    }

    public function check(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $result = preg_match($this->regex, $value);
        if ($result === false) {
            throw new \LogicException("Invalid #[Pattern] regex {$this->regex}.");
        }
        return $result === 1 ? null : $this->message;
    }
}
