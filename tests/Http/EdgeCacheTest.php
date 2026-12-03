<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Http;

use Lyxvo\Http\EdgeCache;
use Lyxvo\Http\Response;
use Lyxvo\Routing\Router;
use Lyxvo\Tests\TestCase;

final class EdgeCacheTest extends TestCase
{
    public function testRoutesMarkTheirAnswersForLyxvoServer(): void
    {
        $app = self::app(['edge.enabled' => true]);
        $r = self::call($app, 'GET', '/edge/list');
        self::assertSame('ttl=30; tags=catalog', $r->header('x-lyxvo-cache'));
        self::assertSame('public, max-age=0, s-maxage=30', $r->header('cache-control'));

        $r = self::call($app, 'GET', '/edge/lang');
        self::assertSame('ttl=5; tags=lang; vary=accept-language', $r->header('x-lyxvo-cache'), 'method attribute wins');
        self::assertSame('accept-language', $r->header('vary'));

        self::assertSame('ttl=10; tags=m', self::call($app, 'GET', '/edge/manual')->header('x-lyxvo-cache'));
        self::assertNull(self::call($app, 'GET', '/health')->header('x-lyxvo-cache'), 'no attribute, no caching');
        self::assertNull(self::call($app, 'GET', '/edge/nope')->header('x-lyxvo-cache'), '404 is not cached');
    }

    public function testPurgeTravelsWithTheResponse(): void
    {
        $app = self::app(['edge.enabled' => true]);
        $r = self::call($app, 'POST', '/edge/save', ['sec-fetch-site' => 'same-origin']);
        self::assertSame('saved', $r->body);
        self::assertSame('catalog,lang', $r->header('x-lyxvo-purge'));
        self::assertNull(self::call($app, 'GET', '/edge/list')->header('x-lyxvo-purge'), 'purges do not leak into the next request');
    }

    public function testNothingLeaksWithoutLyxvoServer(): void
    {
        $app = self::app(['edge.enabled' => false]);
        self::assertNull(self::call($app, 'GET', '/edge/list')->header('x-lyxvo-cache'));
        self::assertNull(self::call($app, 'GET', '/edge/manual')->header('x-lyxvo-cache'));
        self::assertNull(self::call($app, 'POST', '/edge/save', ['sec-fetch-site' => 'same-origin'])->header('x-lyxvo-purge'));
    }

    public function testCacheSettingsSurviveTheRouteCache(): void
    {
        $router = self::app()->router;
        $copy = new Router();
        $copy->import($router->export());
        [, $route] = $copy->match('GET', '/edge/lang');
        self::assertSame(['ttl' => 5, 'tags' => ['lang'], 'vary' => ['accept-language']], $route?->cache);
    }

    public function testRejectsBadInput(): void
    {
        foreach ([fn () => Response::text('x')->cacheAtEdge(0), fn () => Response::text('x')->cacheAtEdge(5, ['a b']), fn () => new EdgeCache('/nonexistent')->purge("x\r\ny")] as $fn) {
            try {
                $fn();
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertNull(new EdgeCache('/nonexistent')->purge('x'), 'no server: nothing to do');
    }
}
