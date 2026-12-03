<?php

declare(strict_types=1);

namespace Lyxvo\Validation\Rule;

/** A validation rule attribute. Return null when valid, else a message. */
interface Rule
{
    public function check(mixed $value): ?string;
}
