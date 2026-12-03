<?php

declare(strict_types=1);

namespace Lyxvo\Realtime;

/**
 * Verifies webhooks from Lyxvo Realtime.
 *
 * Header `X-Lyxvo-Signature: t=<unix>,v1=<hex>` where
 * v1 = HMAC-SHA256(secret, t + "." + raw body).
 *
 *     #[Post('/lyxvo/webhook'), AllowCrossOrigin]
 *     public function webhook(Request $request, Webhook $webhook): Response
 *     {
 *         $event = $webhook->verify($request->body, $request->header('x-lyxvo-signature'));
 *         // $event['type']: call.ended, message.created, ...
 *         return Response::noContent();
 *     }
 */
final class Webhook
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $secret,
        private readonly int $tolerance = 300,
    ) {
        if ($secret === '') {
            throw new \InvalidArgumentException('Webhook secret is empty; set LYXVO_REALTIME_WEBHOOK_SECRET.');
        }
    }

    /**
     * @return array<string, mixed> the decoded event
     * @throws WebhookException when the signature is missing, wrong or too old
     */
    public function verify(string $payload, ?string $signatureHeader, ?int $now = null): array
    {
        if ($signatureHeader === null || $signatureHeader === '') {
            throw new WebhookException('Missing X-Lyxvo-Signature header.');
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $timestamp = (int) $v;
            } elseif ($k === 'v1' && $v !== '') {
                $signatures[] = strtolower($v);
            }
        }
        if ($timestamp === null || $signatures === []) {
            throw new WebhookException('Malformed X-Lyxvo-Signature header.');
        }
        if (abs(($now ?? time()) - $timestamp) > $this->tolerance) {
            throw new WebhookException('Webhook timestamp is outside the allowed window.');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $this->secret);
        $valid = false;
        foreach ($signatures as $sig) {
            $valid = hash_equals($expected, $sig) || $valid;
        }
        if (!$valid) {
            throw new WebhookException('Webhook signature does not match.');
        }
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new WebhookException('Webhook body is not a JSON object.');
        }
        return $event;
    }

    /** Build a signature header (for tests and local tools). */
    public function sign(string $payload, ?int $timestamp = null): string
    {
        $t = $timestamp ?? time();
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $this->secret);
    }
}
