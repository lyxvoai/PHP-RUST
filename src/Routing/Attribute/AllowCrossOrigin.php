<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Attribute;

use Attribute;

/**
 * Opt a route out of cross-origin request protection. Use it only for
 * endpoints that authenticate requests in another way, such as signed
 * webhooks (see `Lyxvo\Realtime\Webhook`).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class AllowCrossOrigin
{
}
