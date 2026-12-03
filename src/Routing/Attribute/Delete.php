<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Delete extends Route
{
    /** @param list<class-string> $middleware */
    public function __construct(string $path, ?string $name = null, array $middleware = [])
    {
        parent::__construct($path, ['DELETE'], $name, $middleware);
    }
}
