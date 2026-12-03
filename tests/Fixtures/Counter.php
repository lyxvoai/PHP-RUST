<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

final class Counter
{
    private int $n = 0;

    public function next(): int
    {
        return ++$this->n;
    }
}
