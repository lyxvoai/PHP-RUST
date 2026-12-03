<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Lyxvo\Http\HttpException;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Realtime\Realtime;
use Lyxvo\Realtime\Webhook;
use Lyxvo\Routing\Attribute\AllowCrossOrigin;
use Lyxvo\Routing\Attribute\Post;
use Lyxvo\Routing\Attribute\RateLimit;
use Lyxvo\Routing\Attribute\Prefix;

/**
 * Lyxvo Realtime endpoints. Fill LYXVO_REALTIME_* in .env first.
 */
#[Prefix('/realtime', name: 'realtime.')]
final class RealtimeController
{
    /**
     * Issues a realtime token to the signed-in user. Replace the user lookup
     * with your own authentication: never trust a user id sent by the client.
     */
    /** @return array<string, mixed> */
    #[Post('/token', name: 'token')]
    #[RateLimit(max: 30, per: 60)]
    public function token(Request $request, Realtime $realtime): array
    {
        $userId = $request->attribute('user_id');
        if (!is_string($userId) || $userId === '') {
            throw new HttpException(401, 'Sign in first.');
        }
        return $realtime->token($userId, grants: ['chat', 'presence']);
    }

    /** Signed webhook from Lyxvo Realtime (call states, new messages). */
    #[Post('/webhook', name: 'webhook'), AllowCrossOrigin]
    public function webhook(Request $request, Webhook $webhook): Response
    {
        $event = $webhook->verify($request->body, $request->header('x-lyxvo-signature'));
        error_log('lyxvo realtime event: ' . ($event['type'] ?? 'unknown'));
        return Response::noContent();
    }
}
