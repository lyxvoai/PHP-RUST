<?php

declare(strict_types=1);

namespace Lyxvo\Http\Middleware;

use Closure;
use Lyxvo\Config\Config;
use Lyxvo\Http\HttpException;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

/**
 * CSRF protection without tokens or sessions.
 *
 * Browsers send `Sec-Fetch-Site` (and `Origin`) with every request. A
 * state-changing request (POST, PUT, PATCH, DELETE) that comes from another
 * site is refused with 403. Requests without these headers come from
 * non-browser clients (curl, server-to-server, mobile apps) and pass, since
 * they cannot carry a victim's cookies.
 *
 * Trusted origins: `config/security.php` → `trusted_origins`.
 * Per-route opt-out: #[AllowCrossOrigin] (for signed webhooks).
 */
final class CrossOriginProtection implements Middleware
{
    private const array SAFE = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private readonly Config $config)
    {
    }

    public function process(Request $request, Closure $next): Response
    {
        if (in_array($request->method, self::SAFE, true) || $request->route()?->allowCrossOrigin === true) {
            return $next($request);
        }
        $origin = $request->header('origin');
        if ($origin !== null && $origin !== 'null' && in_array(rtrim($origin, '/'), $this->trusted(), true)) {
            return $next($request);
        }
        $site = $request->header('sec-fetch-site');
        if ($site !== null) {
            if ($site === 'same-origin' || $site === 'none') {
                return $next($request);
            }
            throw new HttpException(403, 'Cross-origin request blocked.');
        }
        if ($origin !== null) {
            $host = $request->header('host');
            $originHost = parse_url($origin, PHP_URL_HOST);
            $originPort = parse_url($origin, PHP_URL_PORT);
            $originAuthority = is_string($originHost) ? $originHost . (is_int($originPort) ? ':' . $originPort : '') : null;
            if ($host === null || $originAuthority === null || strcasecmp($originAuthority, $host) !== 0) {
                throw new HttpException(403, 'Cross-origin request blocked.');
            }
        }
        return $next($request);
    }

    /** @return list<string> */
    private function trusted(): array
    {
        $out = [];
        foreach ((array) $this->config->get('security.trusted_origins', []) as $origin) {
            if (is_string($origin) && $origin !== '') {
                $out[] = rtrim($origin, '/');
            }
        }
        return $out;
    }
}
