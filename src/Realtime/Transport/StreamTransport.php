<?php

declare(strict_types=1);

namespace Lyxvo\Realtime\Transport;

use Lyxvo\Realtime\RealtimeException;

/** HTTPS through PHP streams, for hosts without ext-curl. */
final class StreamTransport implements Transport
{
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new RealtimeException('INSECURE_URL', 'Lyxvo Realtime must be called over HTTPS.');
        }
        $lines = '';
        foreach ($headers as $k => $v) {
            $lines .= $k . ': ' . $v . "\r\n";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => $lines,
                'content' => $body ?? '',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $response = @file_get_contents($url, false, $ctx);
        if (!is_string($response)) {
            throw new RealtimeException('NETWORK_ERROR', 'Lyxvo Realtime is unreachable.');
        }
        $status = 0;
        foreach (http_get_last_response_headers() ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return ['status' => $status, 'body' => $response];
    }
}
