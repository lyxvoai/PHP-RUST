<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Http;

use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use PHPUnit\Framework\TestCase;

final class RequestResponseTest extends TestCase
{
    public function testFromWire(): void
    {
        $r = Request::fromWire([
            'method' => 'post',
            'path' => '/a',
            'query' => 'x=1&y[]=2',
            'headers' => [['Content-Type', 'application/x-www-form-urlencoded'], ['cookie', 'sid=abc; theme=dark%20mode'], ['X-Multi', 'a'], ['x-multi', 'b']],
            'remote_addr' => '[::1]:5000',
            'scheme' => 'https',
        ], 'name=Budi&qty=2');
        self::assertSame('POST', $r->method);
        self::assertSame(['x' => '1', 'y' => ['2']], $r->query);
        self::assertSame('Budi', $r->input('name'));
        self::assertSame('1', $r->input('x'));
        self::assertSame('dark mode', $r->cookie('theme'));
        self::assertSame(['a', 'b'], $r->headers['x-multi']);
        self::assertSame('::1', $r->ip());
        self::assertTrue($r->isSecure());
    }

    public function testImmutability(): void
    {
        $a = new Request('GET', '/');
        $b = $a->withAttribute('k', 1);
        self::assertNull($a->attribute('k'));
        self::assertSame(1, $b->attribute('k'));

        $r = Response::text('x');
        $r2 = $r->withStatus(201)->withHeader('X-A', '1');
        self::assertSame(200, $r->status);
        self::assertNull($r->header('x-a'));
        self::assertSame(201, $r2->status);
    }

    public function testHeaderInjectionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (void) Response::text('x')->withHeader('X-A', "ok\r\nSet-Cookie: evil=1");
    }

    public function testRedirectRefusesDangerousTargets(): void
    {
        self::assertSame('/home', Response::redirect('/home')->header('location'));
        self::assertSame('https://lyxvo.ai/', Response::redirect('https://lyxvo.ai/')->header('location'));
        foreach (['javascript:alert(1)', '//evil.example', '/\\evil.example', 'data:text/html,x'] as $bad) {
            try {
                Response::redirect($bad);
                self::fail("redirect to {$bad} must be refused");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCookieDefaultsAreSecure(): void
    {
        $r = Response::text('x')->withCookie('sid', 'a b', maxAge: 60);
        $cookie = (string) $r->header('set-cookie');
        self::assertStringStartsWith('sid=a%20b; Path=/; Max-Age=60', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
    }

    public function testToWire(): void
    {
        $wire = Response::json(['a' => 'é/'], 201)->withAddedHeader('set-cookie', 'a=1')->withAddedHeader('set-cookie', 'b=2')->toWire();
        self::assertSame(201, $wire['status']);
        self::assertContains(['set-cookie', 'a=1'], $wire['headers']);
        self::assertContains(['set-cookie', 'b=2'], $wire['headers']);
        self::assertSame('{"a":"é/"}', Response::json(['a' => 'é/'])->body);
    }
}
