<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Routing;

use Lyxvo\Routing\Matcher\Matcher;
use Lyxvo\Routing\Matcher\NativeMatcher;
use Lyxvo\Routing\Matcher\PhpMatcher;
use Lyxvo\Routing\RouteException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The PHP matcher and Lyxvo Native must agree on every case in the shared
 * fixture (the Rust crate runs the same file in `cargo test`).
 */
final class MatcherParityTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): Matcher}> */
    public static function matchers(): iterable
    {
        yield 'php' => [static fn (): Matcher => new PhpMatcher()];
        yield 'native' => [static fn (): Matcher => new NativeMatcher()];
    }

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/routes.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param \Closure(): Matcher $make */
    #[DataProvider('matchers')]
    public function testFixtureCases(\Closure $make): void
    {
        $this->skipIfNativeMissing($make);
        $m = $make();
        $fx = self::fixture();
        foreach ($fx['routes'] as $i => [$method, $pattern]) {
            $m->add($method, $pattern, $i);
        }
        foreach ($fx['cases'] as $case) {
            $label = "{$case['method']} {$case['path']}";
            $r = $m->find($case['method'], $case['path']);
            $expect = $case['expect'];
            if ($expect === null) {
                self::assertSame(404, $r->status, $label);
            } elseif (isset($expect['allowed'])) {
                self::assertSame(405, $r->status, $label);
                self::assertSame($expect['allowed'], $r->allowed, $label);
            } else {
                self::assertSame(200, $r->status, $label);
                self::assertSame($expect['id'], $r->id, $label);
                $want = $expect['params'] ?? [];
                $got = $r->params;
                ksort($want);
                ksort($got);
                self::assertSame($want, $got, $label);
            }
        }
    }

    /** @param \Closure(): Matcher $make */
    #[DataProvider('matchers')]
    public function testInvalidPatternsThrow(\Closure $make): void
    {
        $this->skipIfNativeMissing($make);
        foreach (self::fixture()['invalid'] as $routes) {
            $m = $make();
            $thrown = false;
            try {
                foreach ($routes as [$method, $pattern]) {
                    $m->add($method, $pattern, 0);
                }
            } catch (RouteException) {
                $thrown = true;
            }
            self::assertTrue($thrown, 'expected an error for ' . json_encode($routes));
        }
    }

    /** @param \Closure(): Matcher $make */
    private function skipIfNativeMissing(\Closure $make): void
    {
        $probe = new \ReflectionFunction($make);
        if (str_contains((string) $probe->getReturnType(), 'Matcher') && $this->dataName() === 'native' && !NativeMatcher::available()) {
            self::markTestSkipped('Lyxvo Native (ext-lyxvo) is not loaded.');
        }
    }
}
