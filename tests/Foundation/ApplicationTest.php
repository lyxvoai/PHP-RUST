<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Foundation;

use Lyxvo\Tests\TestCase;

final class ApplicationTest extends TestCase
{
    public function testTypedIntParameter(): void
    {
        $r = self::call(self::app(), 'GET', '/orders/42');
        self::assertSame(200, $r->status);
        self::assertSame(['id' => 42, 'type' => 'int'], self::json($r));
    }

    public function testBackedEnumParameter(): void
    {
        $app = self::app();
        self::assertSame(['status' => 'paid'], self::json(self::call($app, 'GET', '/orders/status/paid')));
        self::assertSame(404, self::call($app, 'GET', '/orders/status/lost')->status);
    }

    public function testNotFoundAndMethodNotAllowed(): void
    {
        $app = self::app();
        self::assertSame(404, self::call($app, 'GET', '/missing')->status);
        $r = self::call($app, 'PATCH', '/orders/1');
        self::assertSame(405, $r->status);
        self::assertSame('DELETE, GET, HEAD', $r->header('allow'));
    }

    public function testJsonBodyAndValidationError(): void
    {
        $app = self::app();
        $ok = self::call($app, 'POST', '/orders', ['content-type' => 'application/json'], '{"name":"Kopi"}');
        self::assertSame(201, $ok->status);
        self::assertSame('Kopi', self::json($ok)['name']);

        $bad = self::call($app, 'POST', '/orders', ['content-type' => 'application/json', 'accept' => 'application/json'], '{}');
        self::assertSame(422, $bad->status);
        self::assertSame('name is required', self::json($bad)['error']['message']);

        $malformed = self::call($app, 'POST', '/orders', ['content-type' => 'application/json', 'accept' => 'application/json'], '{nope');
        self::assertSame(400, $malformed->status);
    }

    public function testServicesPersistAcrossRequestsInOneWorker(): void
    {
        $app = self::app();
        $h = ['content-type' => 'application/json'];
        self::call($app, 'POST', '/orders', $h, '{"name":"a"}');
        self::assertSame(2, self::json(self::call($app, 'POST', '/orders', $h, '{"name":"b"}'))['count']);
    }

    public function testRouteMiddleware(): void
    {
        $app = self::app();
        self::assertSame(401, self::call($app, 'DELETE', '/orders/5')->status);
        $r = self::call($app, 'DELETE', '/orders/5', ['authorization' => 'Bearer good']);
        self::assertSame(204, $r->status);
        self::assertSame('yes', $r->header('x-token-checked'));
    }

    public function testSecurityHeadersAreOnErrorsToo(): void
    {
        $r = self::call(self::app(), 'GET', '/missing');
        self::assertSame('nosniff', $r->header('x-content-type-options'));
        self::assertStringContainsString("default-src 'self'", (string) $r->header('content-security-policy'));
    }

    public function testCrossSiteWritesAreBlocked(): void
    {
        $app = self::app();
        $json = ['content-type' => 'application/json'];
        self::assertSame(403, self::call($app, 'POST', '/orders', [...$json, 'sec-fetch-site' => 'cross-site'], '{"name":"x"}')->status);
        self::assertSame(403, self::call($app, 'POST', '/orders', [...$json, 'origin' => 'https://evil.example'], '{"name":"x"}')->status);
        self::assertSame(201, self::call($app, 'POST', '/orders', [...$json, 'sec-fetch-site' => 'same-origin'], '{"name":"x"}')->status);
        self::assertSame(201, self::call($app, 'POST', '/orders', [...$json, 'origin' => 'http://localhost'], '{"name":"x"}')->status);
        // No browser headers: server-to-server client.
        self::assertSame(201, self::call($app, 'POST', '/orders', $json, '{"name":"x"}')->status);
    }

    public function testTrustedOrigin(): void
    {
        $app = self::app(['security.trusted_origins' => ['https://app.example.com']]);
        $r = self::call($app, 'POST', '/orders', ['content-type' => 'application/json', 'origin' => 'https://app.example.com', 'sec-fetch-site' => 'cross-site'], '{"name":"x"}');
        self::assertSame(201, $r->status);
    }

    public function testErrorDetailsHiddenUnlessDebug(): void
    {
        $prev = ini_set('error_log', '/dev/null');
        try {
            $prod = self::call(self::app(), 'GET', '/orders/boom', ['accept' => 'application/json']);
            self::assertSame(500, $prod->status);
            self::assertStringNotContainsString('secret detail', $prod->body);

            $debug = self::call(self::app(['app.debug' => true]), 'GET', '/orders/boom', ['accept' => 'application/json']);
            self::assertStringContainsString('secret detail', $debug->body);
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    public function testHtmlErrorPageEscapes(): void
    {
        $r = self::call(self::app(), 'GET', '/hello/%3Cscript%3E');
        self::assertSame('{"message":"Hello, <script>!"}', $r->body);
        self::assertSame('application/json', $r->header('content-type'));
    }

    public function testUrlGeneration(): void
    {
        $app = self::app();
        self::assertSame('/orders/7', $app->router->url('orders.show', ['id' => 7]));
        self::assertSame('/hello/a%20b', $app->router->url('hello', ['name' => 'a b']));
    }

    public function testRealtimeNotConfiguredIs503(): void
    {
        $prev = ini_set('error_log', '/dev/null');
        try {
            $r = self::call(self::app(['realtime.app_id' => '', 'realtime.secret' => '']), 'POST', '/realtime/token', ['accept' => 'application/json']);
            self::assertSame(503, $r->status);
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }
}
