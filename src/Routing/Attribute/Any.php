<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

use Attribute;

/** Answers every HTTP method (webhooks, catch-all handlers). */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Any extends Route
{
    /** @param list<class-string> $middleware */
    public function __construct(string $path, ?string $name = null, array $middleware = [])
    {
        parent::__construct($path, ['*'], $name, $middleware);
    }
}
