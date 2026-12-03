<?php

declare(strict_types=1);

namespace Lyxvo\Realtime;

/**
 * An error from Lyxvo Realtime. `$errorCode` is the API's code, for example
 * SERVICE_UNAVAILABLE, TOKEN_INVALID, FEATURE_DISABLED or RATE_LIMITED.
 */
final class RealtimeException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 0,
    ) {
        parent::__construct($message, $httpStatus);
    }
}
