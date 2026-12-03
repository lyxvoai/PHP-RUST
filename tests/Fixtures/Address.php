<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

use Lyxvo\Validation\Input;
use Lyxvo\Validation\Rule\Length;

final class Address implements Input
{
    public function __construct(
        #[Length(min: 2)] public string $city,
        public string $country = 'ID',
    ) {
    }
}
