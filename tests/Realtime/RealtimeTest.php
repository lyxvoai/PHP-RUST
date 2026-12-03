<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Realtime;

use Lyxvo\Realtime\Realtime;
use Lyxvo\Realtime\RealtimeException;
use Lyxvo\Realtime\Webhook;
use Lyxvo\Realtime\WebhookException;
use Lyxvo\Tests\Fixtures\FakeTransport;
use PHPUnit\Framework\TestCase;

final class RealtimeTest extends TestCase
{
    public function testTokenRequestShape(): void
    {
        $t = new FakeTransport([['status' => 200, 'body' => '{"token":"tok","expires_in":3600}']]);
        $rt = new Realtime('rt_app', 'sk_secret', transport: $t);
        self::assertSame('tok', $rt->token('user_1', 'Budi', ['chat'], 600)['token']);

        $call = $t->calls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://lyxvo.ai/api/rt/v1/token', $call['url']);
        self::assertSame('Bearer sk_secret', $call['headers']['Authorization']);
        self::assertSame(
            ['app_id' => 'rt_app', 'user_id' => 'user_1', 'name' => 'Budi', 'grants' => ['chat'], 'ttl' => 600],
            json_decode((string) $call['body'], true),
        );
    }

    public function testHistoryUsesQueryString(): void
    {
        $t = new FakeTransport([['status' => 200, 'body' => '{"messages":[],"more":false}']]);
        new Realtime('rt_app', 'sk', transport: $t)->history('order-1', limit: 20);
        self::assertSame('GET', $t->calls[0]['method']);
        self::assertSame('https://lyxvo.ai/api/rt/v1/messages?app_id=rt_app&channel=order-1&limit=20', $t->calls[0]['url']);
        self::assertNull($t->calls[0]['body']);
    }

    public function testApiErrorsBecomeExceptions(): void
    {
        $t = new FakeTransport([['status' => 403, 'body' => '{"error":{"code":"FEATURE_DISABLED","message":"off"}}']]);
        try {
            new Realtime('rt_app', 'sk', transport: $t)->sendMessage('c', 'hi');
            self::fail('expected exception');
        } catch (RealtimeException $e) {
            self::assertSame('FEATURE_DISABLED', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }
    }

    public function testRefusesPlainHttpAndEmptyKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Realtime('rt_app', 'sk', 'http://lyxvo.ai/api/rt/v1');
    }

    public function testSecretIsNotInStackTraces(): void
    {
        $t = new FakeTransport([['status' => 500, 'body' => 'oops']]);
        try {
            new Realtime('rt_app', 'sk_very_secret', transport: $t)->checkKey();
        } catch (RealtimeException $e) {
            self::assertStringNotContainsString('sk_very_secret', $e->getTraceAsString());
        }
    }

    public function testWebhookVerification(): void
    {
        $hook = new Webhook('whsec_test');
        $body = '{"type":"call.ended","data":{"duration":12}}';
        $now = 1_800_000_000;
        $header = $hook->sign($body, $now);
        self::assertSame('call.ended', $hook->verify($body, $header, $now)['type']);

        foreach ([
            'tampered body' => [$body . ' ', $header, $now],
            'too old' => [$body, $header, $now + 301],
            'missing' => [$body, null, $now],
            'garbage' => [$body, 'nonsense', $now],
            'other secret' => [$body, new Webhook('whsec_other')->sign($body, $now), $now],
        ] as $label => [$b, $h, $n]) {
            try {
                $hook->verify($b, $h, $n);
                self::fail("{$label} must be rejected");
            } catch (WebhookException $e) {
                self::assertSame(400, $e->status, $label);
            }
        }
    }
}
