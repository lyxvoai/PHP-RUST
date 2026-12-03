# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 0.1.x | ✅ |

Lyxvo runs only on PHP 8.6 or newer. Keep PHP on the latest patch release of
your branch: `php lyxvo security:check` tells you when it is not.

## Reporting a vulnerability

Please **do not open a public issue**. Report it privately through
[GitHub security advisories](https://github.com/lyxvoai/PHP-RUST/security/advisories/new)
with steps to reproduce and the affected version. We aim to acknowledge
reports within 3 working days and to ship a fix or mitigation as soon as it
is verified, crediting you unless you prefer otherwise.

## What Lyxvo does by default

- Security headers (CSP, nosniff, frame, referrer, permissions, HSTS on HTTPS)
- Token-less CSRF protection based on `Sec-Fetch-Site` / `Origin`
- Request body limit, timeouts and safe static file serving in Lyxvo Server
- Header-injection-safe responses, safe redirects, secure cookie defaults
- Error details hidden unless `APP_DEBUG=true`
- Argon2id password hashing
- Constant-time verification of Lyxvo Realtime webhook signatures
- Secrets marked `#[\SensitiveParameter]` so they never appear in stack traces
