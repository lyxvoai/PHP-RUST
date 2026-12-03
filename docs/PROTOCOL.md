# Lyxvo Server ↔ PHP worker protocol

Lyxvo Server starts each worker as `php lyxvo worker` (in the app root) with
`stdin` and `stdout` as pipes. `stderr` is passed through to the server's
log, so `error_log()` output appears there.

## Frames

Every frame is a 4-byte **big-endian** unsigned length followed by that many
bytes. Limits: 4 MiB for a JSON frame, 512 MiB for a body frame. A frame
over the limit closes the worker.

## Start-up

The worker boots the application and writes one JSON frame:

```json
{"ready": true, "php": "8.6.0", "lyxvo": "0.1.0", "native": true, "warnings": []}
```

`warnings` holds PHP security notices (missing patch release, risky
`php.ini`), which the server logs. A worker that does not report ready
within `--boot-timeout` (20 s) is treated as failed.

## Request (server → worker)

Two frames: JSON meta, then the raw body (may be empty).

```json
{
  "method": "POST",
  "uri": "/orders?page=2",
  "path": "/orders",
  "query": "page=2",
  "version": "HTTP/1.1",
  "scheme": "http",
  "headers": [["host", "example.com"], ["content-type", "application/json"]],
  "remote_addr": "203.0.113.7:51234"
}
```

Header names are lower-case; repeated headers appear as repeated pairs.
Header values that are not valid UTF-8 are dropped.

## Response (worker → server)

Two frames: JSON meta, then the raw body.

```json
{"status": 201, "headers": [["content-type", "application/json"], ["set-cookie", "a=1"]]}
```

The server drops hop-by-hop headers (`connection`, `transfer-encoding`,
`content-length`, …), refuses header values containing CR/LF, sets
`content-length` itself, and adds missing security headers.

## Lifecycle

- One request at a time per worker.
- A worker is replaced after `--max-requests` requests, when a request runs
  past `--timeout`, or when it exits or sends a malformed frame (the client
  gets 504 or 502).
- Closing the worker's `stdin` ends it cleanly.
