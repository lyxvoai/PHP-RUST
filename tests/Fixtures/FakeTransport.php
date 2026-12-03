<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures;

use Lyxvo\Realtime\Transport\Transport;

final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $calls = [];

    /** @param list<array{status: int, body: string}> $responses */
    public function __construct(public array $responses = [])
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $this->calls[] = compact('method', 'url', 'headers', 'body');
        return array_shift($this->responses) ?? ['status' => 200, 'body' => '{}'];
    }
}
