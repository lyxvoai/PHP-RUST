<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Auth;

use Lyxvo\Console\Console;
use Lyxvo\Foundation\Application;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * The whole sign-in story on a fresh copy of the starter app:
 * make:auth → migrate → register → sign in → dashboard → API tokens → sign out.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class AuthFlowTest extends TestCase
{
    private static string $dir;

    private static Application $app;

    /** @var array<string, string> */
    private array $jar = [];

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/lyxvo-auth-' . bin2hex(random_bytes(4));
        self::copy(self::SKELETON, self::$dir);
        @unlink(self::$dir . '/.env');
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, 'App\\')) {
                $file = self::$dir . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $console = new Console(self::$dir, $out, $out);
        self::assertSame(0, $console->run(['make:auth']));
        self::assertSame(0, $console->run(['migrate']));
        rewind($out);
        $log = (string) stream_get_contents($out);
        self::assertStringContainsString('created app/Models/User.php', $log);
        self::assertStringContainsString('create_users_and_auth', $log);
        self::$app = Application::boot(self::$dir, ['app.debug' => false]);
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$dir);
    }

    public function testBrowserFlow(): void
    {
        $r = $this->send('GET', '/dashboard');
        self::assertSame(302, $r->status);
        self::assertSame('/login', $r->header('location'));

        self::assertStringContainsString('<h1>Create an account</h1>', $this->send('GET', '/register')->body);

        $r = $this->form('/register', ['name' => 'Ann <b>', 'email' => 'Ann@Example.com', 'password' => 'correct horse battery']);
        self::assertSame(303, $r->status, $r->body);
        self::assertSame('/dashboard', $r->header('location'));
        $r = $this->send('GET', '/dashboard');
        self::assertSame(200, $r->status);
        self::assertStringContainsString('Hello, Ann &lt;b&gt;', $r->body);
        self::assertStringContainsString('ann@example.com', $r->body);

        $before = $this->jar['lyxvo_session'];
        $this->form('/logout', []);
        self::assertSame(302, $this->send('GET', '/dashboard')->status);

        // An old session id is useless after sign-out.
        $r = self::$app->handle(new Request('GET', '/dashboard', [], ['host' => 'localhost', 'cookie' => 'lyxvo_session=' . $before]));
        self::assertSame(302, $r->status);

        $r = $this->form('/login', ['email' => 'ann@example.com', 'password' => 'wrong password!!']);
        self::assertSame('/login', $r->header('location'));
        self::assertStringContainsString('Email or password is wrong.', $this->send('GET', '/login')->body);
        // Flash data is gone on the next request.
        self::assertStringNotContainsString('Email or password is wrong.', $this->send('GET', '/login')->body);

        $sessionBefore = $this->jar['lyxvo_session'] ?? '';
        $r = $this->form('/login', ['email' => 'ANN@example.com', 'password' => 'correct horse battery']);
        self::assertSame('/dashboard', $r->header('location'));
        self::assertNotSame($sessionBefore, $this->jar['lyxvo_session'], 'session id renewed on sign-in');
        self::assertSame(200, $this->send('GET', '/dashboard')->status);
    }

    public function testApiFlow(): void
    {
        $json = ['accept' => 'application/json', 'content-type' => 'application/json'];
        $r = $this->send('GET', '/api/me', $json);
        self::assertSame(401, $r->status);
        self::assertSame('Bearer', $r->header('www-authenticate'));

        $r = $this->send('POST', '/register', $json, json_encode(['name' => 'Bo', 'email' => 'bo@example.com', 'password' => 'short']) ?: '');
        self::assertSame(422, $r->status);
        self::assertArrayHasKey('password', self::json($r)['error']['fields']);

        $r = $this->send('POST', '/register', $json, json_encode(['name' => 'Bo', 'email' => 'bo@example.com', 'password' => 'a long enough secret']) ?: '');
        self::assertSame(201, $r->status, $r->body);
        self::assertArrayNotHasKey('password', self::json($r)['user'], 'password hash never leaves the server');

        $r = $this->send('POST', '/register', $json, json_encode(['name' => 'Bo', 'email' => 'bo@example.com', 'password' => 'a long enough secret']) ?: '');
        self::assertSame(422, $r->status);

        $r = $this->send('POST', '/api/tokens', $json, json_encode(['name' => 'cli']) ?: '');
        self::assertSame(201, $r->status, $r->body);
        $token = self::json($r)['token'];
        self::assertMatchesRegularExpression('/^lyxvo_\d+_[a-f0-9]{64}$/', $token);

        // The token works without any cookie.
        $this->jar = [];
        $bearer = ['accept' => 'application/json', 'authorization' => 'Bearer ' . $token];
        $r = $this->send('GET', '/api/me', $bearer);
        self::assertSame(200, $r->status, $r->body);
        self::assertSame('bo@example.com', self::json($r)['user']['email']);
        self::assertArrayNotHasKey('set-cookie', array_change_key_case(self::headers($r)), 'API calls stay cookie-free');

        $tampered = substr($token, 0, -1) . ($token[-1] === 'a' ? 'b' : 'a');
        self::assertSame(401, $this->send('GET', '/api/me', ['accept' => 'application/json', 'authorization' => 'Bearer ' . $tampered])->status);

        $id = (int) explode('_', $token)[1];
        self::assertSame(204, $this->send('DELETE', '/api/tokens/' . $id, $bearer)->status);
        self::assertSame(401, $this->send('GET', '/api/me', $bearer)->status);
    }

    public function testSignInIsRateLimited(): void
    {
        $json = ['accept' => 'application/json', 'content-type' => 'application/json'];
        $statuses = [];
        for ($i = 0; $i < 7; $i++) {
            $statuses[] = $this->send('POST', '/login', $json, json_encode(['email' => 'nobody@example.com', 'password' => 'guess ' . $i]) ?: '')->status;
        }
        self::assertSame([422, 422, 422, 422, 422, 429, 429], $statuses);
    }

    /** @param array<string, string> $fields */
    private function form(string $path, array $fields): Response
    {
        return $this->send('POST', $path, ['content-type' => 'application/x-www-form-urlencoded', 'sec-fetch-site' => 'same-origin'], http_build_query($fields));
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $path, array $headers = [], string $body = ''): Response
    {
        if ($this->jar !== []) {
            $headers['cookie'] = implode('; ', array_map(static fn (string $k, string $v): string => "{$k}={$v}", array_keys($this->jar), $this->jar));
        }
        $r = self::$app->handle(new Request($method, $path, [], ['host' => 'localhost', ...$headers], $body, ['remote_addr' => '192.0.2.1:5000']));
        foreach (self::headers($r)['set-cookie'] ?? [] as $cookie) {
            [$pair] = explode(';', $cookie, 2);
            [$name, $value] = explode('=', $pair, 2);
            if ($value === '' || str_contains($cookie, 'Max-Age=-')) {
                unset($this->jar[$name]);
            } else {
                $this->jar[$name] = rawurldecode($value);
            }
        }
        return $r;
    }

    /** @return array<string, list<string>> */
    private static function headers(Response $r): array
    {
        $out = [];
        foreach ($r->toWire()['headers'] as [$name, $value]) {
            $out[strtolower($name)][] = $value;
        }
        return $out;
    }

    private static function copy(string $from, string $to): void
    {
        mkdir($to, 0o777, true);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            $target = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
            if (str_contains($target, '/storage/') || str_contains($target, '/bootstrap/cache/') || str_ends_with($target, '.sqlite')) {
                continue;
            }
            $f->isDir() ? @mkdir($target, 0o777, true) : copy($f->getPathname(), $target);
        }
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
