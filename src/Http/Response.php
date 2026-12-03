<?php

declare(strict_types=1);

namespace Lyxvo\Http;

/**
 * Immutable HTTP response. Header names and values are validated, so a
 * value taken from user input can never split the response (CR/LF).
 */
final class Response
{
    private const array REASONS = [
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
        301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
        307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 409 => 'Conflict', 413 => 'Content Too Large', 415 => 'Unsupported Media Type',
        419 => 'Page Expired', 422 => 'Unprocessable Content', 429 => 'Too Many Requests',
        500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout',
    ];

    /** @var array<string, list<string>> lower-case name => values */
    public private(set) array $headers = [];

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public private(set) string $body = '',
        public private(set) int $status = 200,
        array $headers = [],
    ) {
        self::assertStatus($status);
        foreach ($headers as $name => $value) {
            $name = self::headerName((string) $name);
            foreach ((array) $value as $v) {
                $this->headers[$name][] = self::headerValue((string) $v);
            }
        }
    }

    public static function json(mixed $data, int $status = 200, int $flags = 0): self
    {
        $body = json_encode($data, $flags | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return new self($body, $status, ['content-type' => 'application/json']);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['content-type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['content-type' => 'text/plain; charset=utf-8']);
    }

    public static function noContent(): self
    {
        return new self('', 204);
    }

    /**
     * Redirect. Only relative paths and http(s) URLs are accepted, which
     * blocks `javascript:` and other scheme tricks.
     */
    public static function redirect(string $to, int $status = 302): self
    {
        if (!in_array($status, [301, 302, 303, 307, 308], true)) {
            throw new \InvalidArgumentException("{$status} is not a redirect status.");
        }
        $relative = str_starts_with($to, '/') && !str_starts_with($to, '//') && !str_starts_with($to, '/\\');
        if (!$relative && preg_match('~^https?://~i', $to) !== 1) {
            throw new \InvalidArgumentException('Redirect target must be a relative path or an http(s) URL.');
        }
        return new self('', $status, ['location' => $to]);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function withStatus(int $status): self
    {
        self::assertStatus($status);
        return clone($this, ['status' => $status]);
    }

    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function withHeader(string $name, string $value): self
    {
        return clone($this, ['headers' => [...$this->headers, self::headerName($name) => [self::headerValue($value)]]]);
    }

    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function withAddedHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[self::headerName($name)][] = self::headerValue($value);
        return clone($this, ['headers' => $headers]);
    }

    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function withoutHeader(string $name): self
    {
        $headers = $this->headers;
        unset($headers[strtolower($name)]);
        return clone($this, ['headers' => $headers]);
    }

    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function withBody(string $body): self
    {
        return clone($this, ['body' => $body]);
    }

    /**
     * Add a cookie with safe defaults: HttpOnly, Secure, SameSite=Lax.
     *
     * @param string $sameSite Lax, Strict or None
     */
    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function withCookie(
        string $name,
        string $value,
        int $maxAge = 0,
        string $path = '/',
        ?string $domain = null,
        bool $secure = true,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
    ): self {
        if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid cookie name \"{$name}\".");
        }
        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            throw new \InvalidArgumentException('SameSite must be Lax, Strict or None.');
        }
        if ($sameSite === 'None' && !$secure) {
            throw new \InvalidArgumentException('SameSite=None requires Secure.');
        }
        $parts = [$name . '=' . rawurlencode($value), 'Path=' . $path];
        if ($maxAge !== 0) {
            $parts[] = 'Max-Age=' . $maxAge;
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', time() + $maxAge);
        }
        if ($domain !== null) {
            $parts[] = 'Domain=' . $domain;
        }
        if ($secure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }
        $parts[] = 'SameSite=' . $sameSite;
        return $this->withAddedHeader('set-cookie', implode('; ', $parts));
    }

    /**
     * Let Lyxvo Edge Cache keep this answer for $ttl seconds (see the
     * #[Cache] attribute). Ignored for private answers.
     *
     * @param list<string> $tags
     * @param list<string> $vary request headers the answer depends on
     */
    #[\NoDiscard('Response is immutable; use the returned copy.')]
    public function cacheAtEdge(int $ttl, array $tags = [], array $vary = []): self
    {
        if ($ttl < 1) {
            throw new \InvalidArgumentException('Edge cache ttl must be at least 1 second.');
        }
        foreach ([...$tags, ...$vary] as $item) {
            if (preg_match('/^[A-Za-z0-9_.:-]+$/D', $item) !== 1) {
                throw new \InvalidArgumentException("Invalid edge cache tag or header \"{$item}\".");
            }
        }
        $directive = "ttl={$ttl}";
        if ($tags !== []) {
            $directive .= '; tags=' . implode(',', $tags);
        }
        if ($vary !== []) {
            $directive .= '; vary=' . implode(',', $vary);
        }
        $response = $this->withHeader('x-lyxvo-cache', $directive);
        if ($response->header('cache-control') === null) {
            $response = $response->withHeader('cache-control', "public, max-age=0, s-maxage={$ttl}");
        }
        if ($vary !== []) {
            $response = $response->withAddedHeader('vary', implode(', ', $vary));
        }
        return $response;
    }

    /**
     * @return array{status: int, headers: list<array{0: string, 1: string}>}
     */
    public function toWire(): array
    {
        $headers = [];
        foreach ($this->headers as $name => $values) {
            foreach ($values as $v) {
                $headers[] = [$name, $v];
            }
        }
        return ['status' => $this->status, 'headers' => $headers];
    }

    /** Emit through the PHP SAPI (PHP-FPM or the built-in server). */
    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header_remove('X-Powered-By');
            foreach ($this->headers as $name => $values) {
                foreach ($values as $i => $v) {
                    header(self::displayName($name) . ': ' . $v, $i === 0 && $name !== 'set-cookie');
                }
            }
        }
        echo $this->body;
    }

    public static function reason(int $status): string
    {
        return self::REASONS[$status] ?? 'HTTP ' . $status;
    }

    private static function assertStatus(int $status): void
    {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException("Invalid HTTP status {$status}.");
        }
    }

    private static function headerName(string $name): string
    {
        if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid header name \"{$name}\".");
        }
        return strtolower($name);
    }

    private static function headerValue(string $value): string
    {
        if (strpbrk($value, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('Header values must not contain CR, LF or NUL.');
        }
        return $value;
    }

    private static function displayName(string $name): string
    {
        return implode('-', array_map(ucfirst(...), explode('-', $name)));
    }
}
