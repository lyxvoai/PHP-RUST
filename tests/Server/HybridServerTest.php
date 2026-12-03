<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Server;

use Lyxvo\Tests\TestCase;

/**
 * End to end: one app, routes in Rust and in PHP. Runs the `hybrid`
 * example of lyxvo-server with the starter app. Skipped when it has not
 * been built (`cargo build -p lyxvo-server --release --example hybrid`).
 */
final class HybridServerTest extends TestCase
{
    /** @var resource|null */
    private static $proc = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $bin = __DIR__ . '/../../target/release/examples/hybrid';
        if (!is_executable($bin)) {
            return;
        }
        $s = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($s);
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        self::$base = "http://127.0.0.1:{$port}";
        self::$proc = proc_open(
            [$bin, '--root', realpath(self::SKELETON), '--listen', "127.0.0.1:{$port}", '--workers', '2', '--php', PHP_BINARY],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['LYXVO_LOG' => 'warn', 'APP_ENV' => 'testing', 'PATH' => (string) getenv('PATH')],
        ) ?: null;
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port) !== false) {
                return;
            }
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc !== null) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
            self::$proc = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$proc === null) {
            self::markTestSkipped('The hybrid example is not built.');
        }
    }

    public function testRustAndPhpRoutesShareOneServer(): void
    {
        [$status, $headers, $body] = self::request('GET', '/api/rust/12');
        self::assertSame(200, $status);
        self::assertEquals(['id' => 12, 'square' => 144, 'from' => 'rust'], json_decode($body, true));
        self::assertSame('nosniff', $headers['x-content-type-options'] ?? null, 'security headers on Rust routes');
        self::assertSame('lyxvo', $headers['server'] ?? null);

        [$status, , $body] = self::request('POST', '/api/rust/sum', '[1, 2, 39]');
        self::assertSame(200, $status);
        self::assertSame(['sum' => 42], json_decode($body, true));
        self::assertSame(422, self::request('POST', '/api/rust/sum', 'nope')[0]);

        // Not a Rust route (typed param, other paths): the PHP app answers.
        [$status, , $body] = self::request('GET', '/health');
        self::assertSame(200, $status);
        self::assertSame(true, json_decode($body, true)['ok'] ?? null);
        self::assertSame(404, self::request('GET', '/api/rust/abc')[0]);
    }

    /** @return array{int, array<string, string>, string} */
    private static function request(string $method, string $path, string $body = ''): array
    {
        $ctx = stream_context_create(['http' => ['method' => $method, 'content' => $body, 'ignore_errors' => true, 'timeout' => 5]]);
        $out = (string) file_get_contents(self::$base . $path, false, $ctx);
        $status = 0;
        $headers = [];
        foreach (http_get_last_response_headers() ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m) === 1) {
                $status = (int) $m[1];
            } elseif (str_contains($h, ':')) {
                [$k, $v] = explode(':', $h, 2);
                $headers[strtolower($k)] = trim($v);
            }
        }
        return [$status, $headers, $out];
    }
}
