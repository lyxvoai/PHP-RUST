<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Config;

use Lyxvo\Config\Config;
use Lyxvo\Config\Env;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    public function testParse(): void
    {
        $env = Env::parse(<<<'ENV'
            # comment
            APP_NAME=Lyxvo
            export APP_DEBUG=true
            QUOTED="line\nnext" # trailing comment
            SINGLE='raw $value'
            SPACED = hello world  # comment
            EMPTY=
            ENV);
        self::assertSame([
            'APP_NAME' => 'Lyxvo',
            'APP_DEBUG' => 'true',
            'QUOTED' => "line\nnext",
            'SINGLE' => 'raw $value',
            'SPACED' => 'hello world',
            'EMPTY' => '',
        ], $env);
    }

    public function testRejectsMalformedLines(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Env::parse("NOT A PAIR");
    }

    public function testConfigDotAccess(): void
    {
        $c = new Config(['app' => ['debug' => 'false', 'workers' => '4', 'name' => 'Lyxvo']]);
        self::assertFalse($c->bool('app.debug', true));
        self::assertSame(4, $c->int('app.workers'));
        self::assertSame('Lyxvo', $c->string('app.name'));
        self::assertNull($c->get('app.missing'));
        $c->set('app.nested.key', 1);
        self::assertSame(1, $c->get('app.nested.key'));
    }
}
