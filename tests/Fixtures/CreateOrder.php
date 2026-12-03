<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

use Lyxvo\Validation\Input;
use Lyxvo\Validation\Rule\Email;
use Lyxvo\Validation\Rule\Length;
use Lyxvo\Validation\Rule\NotBlank;
use Lyxvo\Validation\Rule\Range;

final class CreateOrder implements Input
{
    /** @param list<string> $tags */
    public function __construct(
        #[NotBlank, Length(max: 20)] public string $item,
        #[Range(min: 1, max: 99)] public int $qty = 1,
        #[Email] public ?string $email = null,
        public OrderStatus $status = OrderStatus::Paid,
        public bool $gift = false,
        #[Length(max: 3)] public array $tags = [],
        public ?Address $address = null,
    ) {
    }
}
