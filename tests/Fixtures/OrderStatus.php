<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

enum OrderStatus: string
{
    case New = 'new';
    case Paid = 'paid';
    case Shipped = 'shipped';
}
