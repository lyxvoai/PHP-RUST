<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

use Attribute;

/** An absolute URL; http and https only by default. */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Url implements Rule
{
    /** @param list<string> $schemes */
    public function __construct(public readonly array $schemes = ['https', 'http'])
    {
    }

    public function check(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        $ok = filter_var($value, FILTER_VALIDATE_URL) !== false && in_array($scheme, $this->schemes, true);
        return $ok ? null : 'Must be a valid URL (' . implode(', ', $this->schemes) . ').';
    }
}
