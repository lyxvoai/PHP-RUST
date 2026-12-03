<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

use Attribute;

/**
 * Path prefix (and optional name prefix) for every route in a controller.
 *
 *     #[Prefix('/api/orders', name: 'orders.')]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Prefix
{
    public function __construct(
        public readonly string $path,
        public readonly string $name = '',
    ) {
    }
}
