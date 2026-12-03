<?php

declare(strict_types=1);

namespace Lyxvo\Database\Attribute;

/** The table of a model. Default: snake_case class name plus "s" (OrderItem → order_items). */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Table
{
    public function __construct(public string $name)
    {
    }
}
