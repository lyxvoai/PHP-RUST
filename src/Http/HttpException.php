<?php

declare(strict_types=1);

namespace Lyxvo\Http;

/**
 * Throw from anywhere to answer with an HTTP status. The message is shown to
 * the client, so never put secrets in it.
 */
class HttpException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $details extra data for the JSON error body (shown to clients)
     */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $headers = [],
        ?\Throwable $previous = null,
        public readonly array $details = [],
    ) {
        parent::__construct($message !== '' ? $message : Response::reason($status), $status, $previous);
    }
}
