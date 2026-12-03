# Lyxvo performance

Lyxvo puts Rust in front of PHP and moves every request it can out of PHP.
How a request is answered decides how fast it is:

| Path | Who answers | Typical cost |
|---|---|---|
| Static file in `public/` | Rust, from memory (with brotli/gzip) | no PHP, no disk |
| Route with `#[Cache]` (Lyxvo Edge Cache) | Rust, from memory | no PHP |
| Flood on a `#[RateLimit]` route, or a signed-out request to a page behind `Authenticate` | Rust guard | no PHP |
| Route written in Rust (`php lyxvo make:rust`) | Rust, in the same app | no PHP |
| Any other route | a PHP 8.6 worker that is already booted (OPcache + JIT) | one hop Rust → PHP |

## Numbers

`bench/run.sh` on a 4-CPU cloud VM; the load generator (oha, 64
connections) runs on the same 4 CPUs, so absolute numbers are lower than on
a dedicated server. Compare rows, not machines.

| Endpoint | Req/s | 2xx/3xx | p50 ms | p99 ms |
|---|---:|---:|---:|---:|
| static small.json (Rust) | 138,370 | 1,107,807 | 0.41 | 1.35 |
| static app.css, br (Rust) | 149,447 | 1,196,610 | 0.37 | 1.28 |
| /api/rust/7 JSON (Rust route, same app) | 150,792 | 1,207,507 | 0.35 | 1.45 |
| /health JSON (PHP worker) | 14,514 | 116,110 | 2.77 | 27.85 |
| / page, rendered by PHP every time | 9,535 | 76,278 | 4.49 | 38.87 |
| / page with #[Cache] (Lyxvo Edge Cache) | 102,574 | 821,046 | 0.58 | 1.49 |
| 404 (PHP worker) | 13,449 | 0 | 2.90 | 33.32 |

Before this work the same machine served static files at about 13,000
req/s, and every PHP route stopped answering after a burst of clients
that hung up (fixed: the worker now finishes the request and returns to
the pool).

## Where the PHP time goes

Measured inside one worker, without the network:

- `/health` (JSON): **11 µs** per request in `Application::handle()`; 17 µs
  including the worker loop (frames, JSON meta). About 60,000 req/s per core.
- `/` (Lyxvo View page): 59 µs without OPcache, **21 µs** with OPcache +
  tracing JIT, which Lyxvo Server turns on for its workers.
- With one connection, a PHP route answers as fast as a static file
  (0.13 ms round trip): the Rust → PHP hop itself is cheap. Under load,
  throughput is bounded by how many workers run at once, so the default is
  2 workers per CPU.

## Honest comparison with all-Rust frameworks

For code that does heavy computation on every request, a framework where
everything is compiled Rust is faster than PHP, and Lyxvo does not claim
otherwise. Lyxvo's answer is to not make you choose:

1. Pages that are the same for everyone: `#[Cache]` serves them at Rust speed.
2. Abuse and anonymous requests to protected pages: rejected in Rust.
3. The few endpoints where per-request compute matters: write them in Rust
   inside the same app (`php lyxvo make:rust`).
4. Everything else, usually waiting on a database: plain PHP, which is
   quick to write and change.

## Run it yourself

```bash
composer install
cargo build -p lyxvo-server --release --bin lyxvo-server --example hybrid
cargo install oha
bench/run.sh            # [server-binary] [seconds] [connections]
```

The **Benchmark** workflow runs the same script on GitHub Actions and
writes the table to the run summary (shared runners vary; treat it as a
trend, not a record).
