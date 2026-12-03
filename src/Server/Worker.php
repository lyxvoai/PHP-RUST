<?php

declare(strict_types=1);

namespace Lyxvo\Server;

use Lyxvo\Foundation\Application;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Routing\Matcher\NativeMatcher;
use Lyxvo\Security\PhpVersionGuard;

/**
 * A persistent PHP worker for Lyxvo Server. Started by the server as
 * `php lyxvo worker`; reads requests from stdin and writes responses to
 * stdout, one at a time, for its whole life.
 */
final class Worker
{
    /** Collect garbage cycles every N requests. */
    private const int GC_EVERY = 100;

    /**
     * @param resource $in
     * @param resource $out
     */
    public function __construct(
        private readonly Application $app,
        private $in = STDIN,
        private $out = STDOUT,
    ) {
    }

    public function run(): int
    {
        // Anything printed by PHP itself must not corrupt the protocol stream.
        ini_set('display_errors', 'stderr');
        stream_set_blocking($this->in, true);

        Frame::write($this->out, json_encode([
            'ready' => true,
            'php' => PHP_VERSION,
            'lyxvo' => Application::VERSION,
            'native' => NativeMatcher::available(),
            'guards' => $this->app->guards(),
            'warnings' => [
                ...PhpVersionGuard::check(),
                ...PhpVersionGuard::iniProblems($this->app->isProduction()),
            ],
        ], JSON_THROW_ON_ERROR));

        $served = 0;
        while (true) {
            $meta = Frame::read($this->in, Frame::MAX_META);
            if ($meta === null) {
                return 0;
            }
            $body = Frame::read($this->in, Frame::MAX_BODY) ?? '';
            $response = $this->serve($meta, $body);
            Frame::writeMany($this->out, json_encode($response->toWire(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $response->body);
            if (++$served % self::GC_EVERY === 0) {
                gc_collect_cycles();
            }
        }
    }

    private function serve(string $meta, string $body): Response
    {
        ob_start();
        try {
            $request = Request::fromWire(json_decode($meta, true, 32, JSON_THROW_ON_ERROR), $body);
            $response = $this->app->handle($request);
        } catch (\Throwable $e) {
            // handle() renders errors itself; reaching here means the request
            // could not even be parsed.
            error_log('lyxvo worker: ' . $e->getMessage());
            $response = Response::text("400 Bad Request\n", 400);
        } finally {
            $echoed = (string) ob_get_clean();
        }
        // Output printed with echo (instead of returned) still reaches the client.
        return $echoed === '' ? $response : $response->withBody($echoed . $response->body);
    }
}
