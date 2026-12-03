<?php

declare(strict_types=1);

namespace Lyxvo\View;

/**
 * Trusted HTML that Lyxvo View prints without escaping:
 * `{{ raw($article->bodyHtml) }}`. Only wrap HTML you produced or sanitized.
 */
final class Html implements \Stringable
{
    public function __construct(public readonly string $html)
    {
    }

    public function __toString(): string
    {
        return $this->html;
    }
}
