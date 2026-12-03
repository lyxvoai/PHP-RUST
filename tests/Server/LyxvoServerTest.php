<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Server;

use Lyxvo\Tests\TestCase;

/**
 * End to end: the real Lyxvo Server binary with PHP workers running the
 * starter app. Skipped when the binary has not been built
 * (`cargo build -p lyxvo-server --release`).
 */
final class LyxvoServerTest extends TestCase
{
    /** @var resource|null */
    private static $proc = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $bin = getenv('LYXVO_SERVER') ?: __DIR__ . '/../../target/release/lyxvo-server';
        if (!is_executable($bin)) {
            return;
        }
        $port = self::freePort();
        self::$base = "http://127.0.0.1:{$port}";
        self::$proc = proc_open(
            [$bin, '--root', realpath(self::SKELETON), '--listen', "127.0.0.1:{$port}", '--workers', '2', '--php', PHP_BINARY, '--max-requests', '5'],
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
            self::markTestSkipped('Lyxvo Server binary not built.');
        }
    }

    public function testServesThroughWorkersAndRecyclesThem(): void
    {
        // max-requests is 5, so 30 requests replace each worker several times.
        for ($i = 0; $i < 30; $i++) {
            [$status, , $body] = self::get('/hello/lyxvo');
            self::assertSame(200, $status);
            self::assertSame('{"message":"Hello, lyxvo!"}', $body);
        }
    }

    public function testClientsThatHangUpDoNotKillWorkers(): void
    {
        // Send requests and close the connection before the answer arrives.
        // Each one must leave its worker in the pool.
        $address = parse_url(self::$base, PHP_URL_HOST) . ':' . parse_url(self::$base, PHP_URL_PORT);
        for ($round = 0; $round < 5; $round++) {
            $sockets = [];
            for ($i = 0; $i < 20; $i++) {
                $s = stream_socket_client('tcp://' . $address, $errno, $error, 2);
                self::assertNotFalse($s, $error);
                fwrite($s, "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
                $sockets[] = $s;
            }
            array_map(fclose(...), $sockets);
        }
        for ($i = 0; $i < 10; $i++) {
            [$status] = self::get('/health');
            self::assertSame(200, $status, 'server still answers after clients hung up');
        }
    }

    public function testSecurityHeadersAndLimits(): void
    {
        [$status, $headers] = self::get('/health');
        self::assertSame(200, $status);
        self::assertSame('nosniff', $headers['x-content-type-options'] ?? null);
        self::assertSame('lyxvo', $headers['server'] ?? null);
        self::assertSame(404, self::get('/index.php')[0]);
        self::assertSame(404, self::get('/.env')[0]);
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function get(string $path): array
    {
        $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
        $body = (string) file_get_contents(self::$base . $path, false, $ctx);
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
        return [$status, $headers, $body];
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($s);
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);
        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
