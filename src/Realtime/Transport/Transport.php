<?php

declare(strict_types=1);

namespace Lyxvo\Realtime\Transport;

interface Transport
{
    /**
     * @param non-empty-string $method
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array;
}
