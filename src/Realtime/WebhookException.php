<?php

declare(strict_types=1);

namespace Lyxvo\Realtime;

use Lyxvo\Http\HttpException;

/** A webhook that failed verification; answers 400 if not caught. */
final class WebhookException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(400, $message);
    }
}
