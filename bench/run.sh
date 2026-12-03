#!/usr/bin/env bash
# Lyxvo benchmark: runs Lyxvo Server on a copy of the starter app and
# measures a few endpoints with oha (https://github.com/hatoo/oha).
#
#   bench/run.sh [server-binary] [seconds] [connections]
#
# Uses the `hybrid` example (Rust + PHP routes) when built, else lyxvo-server.
# Prints a Markdown table. Numbers depend on the machine; compare runs on
# the same machine only. The load generator shares the CPU with the server.
set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
DEFAULT="$REPO/target/release/examples/hybrid"
[ -x "$DEFAULT" ] || DEFAULT="$REPO/target/release/lyxvo-server"
SERVER="${1:-}"; [ -n "$SERVER" ] || SERVER="$DEFAULT"
SECONDS_PER_RUN="${2:-8}"
CONNECTIONS="${3:-64}"
PORT="${LYXVO_BENCH_PORT:-18190}"
OHA="${OHA:-oha}"
EXTRA="${LYXVO_BENCH_ARGS:-}"

command -v "$OHA" >/dev/null || { echo "oha not found (cargo install oha)" >&2; exit 1; }
[ -x "$SERVER" ] || { echo "no server binary at $SERVER (cargo build -p lyxvo-server --release)" >&2; exit 1; }

APP="$(mktemp -d)"
trap 'kill "${PID:-0}" 2>/dev/null || true; rm -rf "$APP"' EXIT
cp -r "$REPO/skeleton/." "$APP/"
rm -rf "$APP/storage/"* "$APP/.env"
mkdir -p "$APP/vendor"
cat > "$APP/vendor/autoload.php" <<PHP
<?php
require '$REPO/vendor/autoload.php';
spl_autoload_register(static function (string \$c): void {
    if (str_starts_with(\$c, 'App\\\\')) {
        \$f = __DIR__ . '/../app/' . str_replace('\\\\', '/', substr(\$c, 4)) . '.php';
        if (is_file(\$f)) { require \$f; }
    }
}, prepend: true);
PHP
echo '{"ok":true}' > "$APP/public/small.json"
for i in $(seq 1 400); do echo ".c$i { color: #$((i % 9))$((i % 7))$((i % 5)); margin: ${i}px; }"; done > "$APP/public/app.css"

# shellcheck disable=SC2086
APP_DEBUG=false "$SERVER" --listen "127.0.0.1:$PORT" --root "$APP" --workers "$(nproc)" $EXTRA >"$APP/server.log" 2>&1 &
PID=$!
for _ in $(seq 1 80); do curl -fs -o /dev/null "http://127.0.0.1:$PORT/health" && break; sleep 0.25; done

run() { # name path [header]
    local args=(-z "${SECONDS_PER_RUN}s" -c "$CONNECTIONS" --no-tui --output-format json)
    [ -n "${3:-}" ] && args+=(-H "$3")
    "$OHA" "${args[@]}" "http://127.0.0.1:$PORT$2" | php -r '
        $r = json_decode(stream_get_contents(STDIN), true);
        $ok = array_sum(array_filter($r["statusCodeDistribution"] ?? [], fn ($k) => $k < 400, ARRAY_FILTER_USE_KEY));
        printf("| %s | %s | %s | %.2f | %.2f |\n", $argv[1], number_format($r["summary"]["requestsPerSec"]), number_format($ok),
            $r["latencyPercentiles"]["p50"] * 1000, $r["latencyPercentiles"]["p99"] * 1000);' "$1"
}

echo "| Endpoint | Req/s | 2xx/3xx | p50 ms | p99 ms |"
echo "|---|---:|---:|---:|---:|"
run "static small.json (Rust)" /small.json
run "static app.css, br (Rust)" /app.css "accept-encoding: br"
if [ "$(basename "$SERVER")" = hybrid ]; then
    run "/api/rust/7 JSON (Rust route, same app)" /api/rust/7
fi
run "/health JSON (PHP worker)" /health
run "/ page, rendered by PHP every time" / "cookie: lyxvo_session=$(printf 'a%.0s' $(seq 64))"
run "/ page with #[Cache] (Lyxvo Edge Cache)" /
run "404 (PHP worker)" /nope
