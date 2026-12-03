<?php

declare(strict_types=1);

namespace Lyxvo\Http\Middleware;

use Closure;
use Lyxvo\Config\Config;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * Secure response headers on every response. Values come from
 * `config/security.php` (`headers`); a header the handler already set wins.
 * Lyxvo Server adds the basic ones too, so they are present even for
 * static files.
 */
final class SecurityHeaders implements Middleware
{
    public const array DEFAULTS = [
        'x-content-type-options' => 'nosniff',
        'x-frame-options' => 'SAMEORIGIN',
        'referrer-policy' => 'strict-origin-when-cross-origin',
        'cross-origin-opener-policy' => 'same-origin',
        'permissions-policy' => 'camera=(), microphone=(), geolocation=()',
        'content-security-policy' => "default-src 'self'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'; object-src 'none'",
    ];

    public function __construct(private readonly Config $config)
    {
    }

    public function process(Request $request, Closure $next): Response
    {
        $response = $next($request);
        /** @var array<string, string|null> $headers */
        $headers = [...self::DEFAULTS, ...(array) $this->config->get('security.headers', [])];
        if ($request->isSecure() && $this->config->get('security.hsts', true)) {
            $headers['strict-transport-security'] ??= 'max-age=31536000; includeSubDomains';
        }
        foreach ($headers as $name => $value) {
            if ($value !== null && $value !== '' && $response->header($name) === null) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $response->withoutHeader('x-powered-by');
    }
}
