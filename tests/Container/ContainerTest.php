<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Container;

use Lyxvo\Container\Container;
use Lyxvo\Container\ContainerException;
use Lyxvo\Container\NotFoundException;
use Lyxvo\Tests\Fixtures\Counter;
use PHPUnit\Framework\TestCase;

interface Clock
{
    public function now(): int;
}

final class FixedClock implements Clock
{
    public function now(): int
    {
        return 42;
    }
}

final class Service
{
    public function __construct(public readonly Clock $clock, public readonly Counter $counter, public readonly int $retries = 3)
    {
    }
}

final class LoopA
{
    public function __construct(LoopB $b)
    {
    }
}

final class LoopB
{
    public function __construct(LoopA $a)
    {
    }
}

final class ContainerTest extends TestCase
{
    public function testAutowiringAndBindings(): void
    {
        $c = new Container();
        $c->bind(Clock::class, FixedClock::class);
        $s = $c->get(Service::class);
        self::assertSame(42, $s->clock->now());
        self::assertSame(3, $s->retries);
        self::assertSame($s, $c->get(Service::class), 'get() shares');
        self::assertNotSame($s, $c->make(Service::class), 'make() builds new');
        self::assertSame(9, $c->make(Service::class, ['retries' => 9])->retries);
    }

    public function testFactoriesAndNonShared(): void
    {
        $c = new Container();
        $c->set('n', static fn (): Counter => new Counter(), shared: false);
        self::assertNotSame($c->get('n'), $c->get('n'));
    }

    public function testCircularDependencyIsReported(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency');
        new Container()->get(LoopA::class);
    }

    public function testUnknownIdThrowsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        new Container()->get('nothing.here');
    }

    public function testInterfaceWithoutBindingFails(): void
    {
        $this->expectException(ContainerException::class);
        new Container()->get(Clock::class);
    }
}
