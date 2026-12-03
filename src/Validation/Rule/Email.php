<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Email implements Rule
{
    public function check(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false ? 'Must be a valid email address.' : null;
    }
}
