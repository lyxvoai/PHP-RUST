<?php

declare(strict_types=1);

namespace Lyxvo\Http;

use Lyxvo\Routing\RouteDefinition;

/**
 * Immutable HTTP request.
 *
 * Built from the Rust server's wire format in worker mode, or from PHP
 * superglobals under PHP-FPM / the built-in server. `with*()` methods return
 * a copy (PHP 8.5 `clone with`).
 */
final class Request
{
    /** @var array<string, list<string>> lower-case name => values */
    public private(set) array $headers;

    /** @var array<string, string> */
    public private(set) array $cookies;

    /** @var array<string, mixed> */
    public private(set) array $attributes = [];

    private mixed $parsedBody = null;
    private bool $bodyParsed = false;

    /**
     * @param array<array-key, mixed> $query
     * @param array<string, string|list<string>> $headers
     * @param array{remote_addr?: string, scheme?: string, version?: string} $server
     */
    public function __construct(
        public private(set) string $method,
        public private(set) string $path,
        public private(set) array $query = [],
        array $headers = [],
        public private(set) string $body = '',
        public private(set) array $server = [],
    ) {
        $this->method = strtoupper($method);
        $this->path = '/' . ltrim($path, '/');
        $normalized = [];
        foreach ($headers as $name => $value) {
            $key = strtolower((string) $name);
            foreach ((array) $value as $v) {
                $normalized[$key][] = (string) $v;
            }
        }
        $this->headers = $normalized;
        $this->cookies = self::parseCookies($normalized['cookie'] ?? []);
    }

    /**
     * @param array{method: string, path: string, query?: string, headers?: list<array{0: string, 1: string}>, remote_addr?: string, scheme?: string, version?: string} $meta
     */
    public static function fromWire(array $meta, string $body): self
    {
        parse_str($meta['query'] ?? '', $query);
        $headers = [];
        foreach ($meta['headers'] ?? [] as [$k, $v]) {
            $headers[strtolower($k)][] = $v;
        }
        return new self(
            method: $meta['method'],
            path: $meta['path'],
            query: $query,
            headers: $headers,
            body: $body,
            server: [
                'remote_addr' => $meta['remote_addr'] ?? '',
                'scheme' => $meta['scheme'] ?? 'http',
                'version' => $meta['version'] ?? 'HTTP/1.1',
            ],
        );
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', strtolower(substr($key, 5)))] = (string) $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[str_replace('_', '-', strtolower($key))] = (string) $value;
            }
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        return new self(
            method: (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            path: is_string($path) ? $path : '/',
            query: $_GET,
            headers: $headers,
            body: (string) file_get_contents('php://input'),
            server: [
                'remote_addr' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                'scheme' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http',
                'version' => (string) ($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1'),
            ],
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)][0] ?? $default;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function isJson(): bool
    {
        $type = strtolower($this->header('content-type') ?? '');
        return str_starts_with($type, 'application/json') || str_contains($type, '+json');
    }

    public function wantsJson(): bool
    {
        $accept = strtolower($this->header('accept') ?? '');
        return $this->isJson() || str_contains($accept, '/json') || str_contains($accept, '+json');
    }

    public function isSecure(): bool
    {
        return ($this->server['scheme'] ?? 'http') === 'https';
    }

    public function ip(): string
    {
        $addr = $this->server['remote_addr'] ?? '';
        // "ip:port" or "[v6]:port" from the Rust server
        if (preg_match('/^\[(.+)\]:\d+$/', $addr, $m) === 1) {
            return $m[1];
        }
        if (substr_count($addr, ':') === 1) {
            return explode(':', $addr, 2)[0];
        }
        return $addr;
    }

    /**
     * Decoded body: JSON for JSON requests, fields for url-encoded forms.
     *
     * @throws HttpException 400 on malformed JSON
     */
    public function parsedBody(): mixed
    {
        if ($this->bodyParsed) {
            return $this->parsedBody;
        }
        $this->bodyParsed = true;
        if ($this->body === '') {
            return $this->parsedBody = null;
        }
        if ($this->isJson()) {
            try {
                return $this->parsedBody = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException) {
                throw new HttpException(400, 'Malformed JSON body.');
            }
        }
        $type = strtolower($this->header('content-type') ?? '');
        if (str_starts_with($type, 'application/x-www-form-urlencoded')) {
            parse_str($this->body, $fields);
            return $this->parsedBody = $fields;
        }
        return $this->parsedBody = null;
    }

    /** A field from the body, falling back to the query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        $body = $this->parsedBody();
        if (is_array($body) && array_key_exists($key, $body)) {
            return $body[$key];
        }
        return $this->query[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $body = $this->parsedBody();
        return [...$this->query, ...(is_array($body) ? $body : [])];
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    #[\NoDiscard('Request is immutable; use the returned copy.')]
    public function withAttribute(string $key, mixed $value): self
    {
        return clone($this, ['attributes' => [...$this->attributes, $key => $value]]);
    }

    /** The visitor's session (needs the Lyxvo\Session\StartSession middleware). */
    public function session(): \Lyxvo\Session\Session
    {
        $session = $this->attributes['_session'] ?? null;
        return $session instanceof \Lyxvo\Session\Session
            ? $session
            : throw new \LogicException('No session: add Lyxvo\Session\StartSession to app.middleware.');
    }

    public function hasSession(): bool
    {
        return ($this->attributes['_session'] ?? null) instanceof \Lyxvo\Session\Session;
    }

    /** Route parameter by name (always a string; controllers get typed values). */
    public function param(string $name, ?string $default = null): ?string
    {
        return $this->attributes['_params'][$name] ?? $default;
    }

    public function route(): ?RouteDefinition
    {
        $route = $this->attributes['_route'] ?? null;
        return $route instanceof RouteDefinition ? $route : null;
    }

    /**
     * @param list<string> $values
     * @return array<string, string>
     */
    private static function parseCookies(array $values): array
    {
        $out = [];
        foreach ($values as $line) {
            foreach (explode(';', $line) as $pair) {
                $parts = explode('=', trim($pair), 2);
                if (count($parts) === 2 && $parts[0] !== '' && !isset($out[$parts[0]])) {
                    $out[$parts[0]] = urldecode($parts[1]);
                }
            }
        }
        return $out;
    }
}
