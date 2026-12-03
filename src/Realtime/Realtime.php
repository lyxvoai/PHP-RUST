<?php

declare(strict_types=1);

namespace Lyxvo\Realtime;

use Lyxvo\Realtime\Transport\CurlTransport;
use Lyxvo\Realtime\Transport\StreamTransport;
use Lyxvo\Realtime\Transport\Transport;

/**
 * Lyxvo Realtime: chat, presence, live location, calls and push through the
 * Lyxvo Realtime API (https://lyxvo.ai/docs/realtime/).
 *
 * Server side only: it uses the app's secret key. Your app (browser, Flutter,
 * Android) connects with a short user token that this class issues.
 *
 *     #[Post('/realtime/token')]
 *     public function token(Realtime $rt, Request $request): array
 *     {
 *         $user = ...; // the signed-in user
 *         return $rt->token((string) $user->id, $user->name, ['chat', 'presence']);
 *     }
 *
 * Configure in `.env`: LYXVO_REALTIME_APP_ID, LYXVO_REALTIME_SECRET.
 */
final class Realtime
{
    public const string DEFAULT_BASE_URL = 'https://lyxvo.ai/api/rt/v1';

    private readonly Transport $transport;

    public function __construct(
        public readonly string $appId,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
        ?Transport $transport = null,
        private readonly float $timeout = 10.0,
    ) {
        if ($appId === '' || $secret === '') {
            throw new \InvalidArgumentException('Lyxvo Realtime needs an app id and a secret key.');
        }
        if (!str_starts_with($baseUrl, 'https://')) {
            throw new \InvalidArgumentException('Lyxvo Realtime must be called over HTTPS.');
        }
        $this->transport = $transport ?? (extension_loaded('curl') ? new CurlTransport() : new StreamTransport());
    }

    /**
     * Issue a user token for the app to connect with.
     *
     * @param list<'call'|'chat'|'presence'|'location'>|null $grants
     * @return array<string, mixed> the API's answer; `token` is always a non-empty string
     */
    public function token(string $userId, ?string $name = null, ?array $grants = null, ?int $ttl = null): array
    {
        $r = $this->post('/token', self::filter([
            'user_id' => $userId,
            'name' => $name,
            'grants' => $grants,
            'ttl' => $ttl,
        ]));
        if (!is_string($r['token'] ?? null) || $r['token'] === '') {
            throw new RealtimeException('BAD_RESPONSE', 'Lyxvo Realtime did not return a token.');
        }
        return $r;
    }

    /**
     * Send a kept message to a channel as the app (or as a named sender).
     *
     * @param array<string, mixed>|null $data at most 8 KB
     * @param array{id: string, name?: string}|null $from
     * @return array<string, mixed> the API's `message`
     */
    public function sendMessage(string $channel, ?string $text = null, ?array $data = null, ?array $from = null): array
    {
        if ($text === null && $data === null) {
            throw new \InvalidArgumentException('A message needs text or data.');
        }
        $r = $this->post('/messages', self::filter(['channel' => $channel, 'text' => $text, 'data' => $data, 'from' => $from]));
        return (array) ($r['message'] ?? $r);
    }

    /**
     * @return array<string, mixed> `messages` (oldest first), `more`, `marks`
     */
    public function history(string $channel, ?string $before = null, int $limit = 50): array
    {
        return $this->request('GET', '/messages?' . http_build_query(self::filter([
            'app_id' => $this->appId,
            'channel' => $channel,
            'before' => $before,
            'limit' => $limit,
        ])), null);
    }

    /**
     * @param list<string> $userIds
     * @return list<array{id: string, online: bool, status?: string, last_seen?: mixed}>
     */
    public function presence(array $userIds): array
    {
        return array_values((array) ($this->post('/presence', ['users' => $userIds])['users'] ?? []));
    }

    /**
     * Ring users (their open app at once, a closed phone through push).
     *
     * @param array{id: string, name?: string} $from
     * @param list<string> $to
     * @param array<string, mixed>|null $metadata
     * @return array<string, mixed> the API's `call`
     */
    public function startCall(array $from, array $to, bool $video = false, ?array $metadata = null): array
    {
        $r = $this->post('/calls', self::filter(['from' => $from, 'to' => $to, 'video' => $video, 'metadata' => $metadata]));
        return (array) ($r['call'] ?? $r);
    }

    /** @return array<string, mixed> */
    public function getCall(string $callId): array
    {
        $r = $this->post('/calls', ['action' => 'get', 'call' => $callId]);
        return (array) ($r['call'] ?? $r);
    }

    /** @return array<string, mixed> */
    public function endCall(string $callId): array
    {
        return $this->post('/calls', ['action' => 'end', 'call' => $callId]);
    }

    /** @param 'android'|'ios'|'web' $platform */
    public function registerPush(string $userId, string $token, string $platform): void
    {
        $this->post('/push/register', ['user_id' => $userId, 'token' => $token, 'platform' => $platform]);
    }

    /**
     * @param list<string>|string $to user ids, or "all"
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>
     */
    public function sendPush(array|string $to, string $title, string $body, ?array $data = null, bool $urgent = false): array
    {
        if (is_string($to) && $to !== 'all') {
            throw new \InvalidArgumentException('Push target must be a list of user ids or "all".');
        }
        return $this->post('/push/send', self::filter(['to' => $to, 'title' => $title, 'body' => $body, 'data' => $data, 'urgent' => $urgent ?: null]));
    }

    /** Sign a user out of realtime everywhere (their tokens stop working). */
    public function revokeUser(string $userId): void
    {
        $this->post('/revoke', ['user_id' => $userId]);
    }

    public function revokeAll(): void
    {
        $this->post('/revoke', ['all' => true]);
    }

    /** Whether the configured secret key works. */
    public function checkKey(): bool
    {
        try {
            $this->post('/key', []);
            return true;
        } catch (RealtimeException $e) {
            if ($e->httpStatus === 401 || $e->httpStatus === 403) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        return $this->request('POST', $path, json_encode(['app_id' => $this->appId, ...$payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param 'GET'|'POST' $method
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?string $body): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->secret,
            'Accept' => 'application/json',
            'User-Agent' => 'lyxvo-framework/' . \Lyxvo\Foundation\Application::VERSION,
        ];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $res = $this->transport->send($method, rtrim($this->baseUrl, '/') . $path, $headers, $body, $this->timeout);
        $data = json_decode($res['body'], true);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            [$code, $message] = self::errorOf($data, $res['status']);
            throw new RealtimeException($code, $message, $res['status']);
        }
        if (!is_array($data)) {
            throw new RealtimeException('BAD_RESPONSE', 'Lyxvo Realtime returned a response that is not JSON.', $res['status']);
        }
        return $data;
    }

    /** @return array{0: string, 1: string} */
    private static function errorOf(mixed $data, int $status): array
    {
        $err = is_array($data) ? ($data['error'] ?? $data) : [];
        if (is_string($err)) {
            return [strtoupper((string) preg_replace('/\W+/', '_', $err)), $err];
        }
        $code = is_array($err) && is_string($err['code'] ?? null) ? $err['code'] : 'HTTP_' . $status;
        $message = is_array($err) && is_string($err['message'] ?? null) ? $err['message'] : "Lyxvo Realtime answered HTTP {$status}.";
        return [$code, $message];
    }

    /**
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private static function filter(array $a): array
    {
        return array_filter($a, static fn (mixed $v): bool => $v !== null);
    }
}
