<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

use Attribute;

/**
 * Marks a controller method as a route.
 *
 *     #[Route('/orders/{id:int}', methods: ['GET', 'HEAD'], name: 'orders.show')]
 *
 * Shorthands: #[Get], #[Post], #[Put], #[Patch], #[Delete], #[Any].
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Route
{
    /**
     * @param list<string> $methods
     * @param list<class-string> $middleware
     */
    public function __construct(
        public readonly string $path,
        public readonly array $methods = ['GET'],
        public readonly ?string $name = null,
        public readonly array $middleware = [],
    ) {
    }
}
