<?php

declare(strict_types=1);

namespace Lyxvo\Realtime;

use Lyxvo\Http\HttpException;

/** Lyxvo Realtime keys are missing; answers 503 and names the setting in the log. */
final class NotConfiguredException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(503, $message);
    }
}
