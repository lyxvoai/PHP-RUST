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
     */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : Response::reason($status), $status, $previous);
    }
}
