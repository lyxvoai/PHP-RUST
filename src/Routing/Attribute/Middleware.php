<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

use Attribute;

/**
 * Middleware for one route (on a method) or a whole controller (on the class).
 *
 *     #[Middleware(RequireLogin::class)]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Middleware
{
    /** @var list<class-string> */
    public readonly array $classes;

    /** @param class-string ...$classes */
    public function __construct(string ...$classes)
    {
        $this->classes = array_values($classes);
    }
}
