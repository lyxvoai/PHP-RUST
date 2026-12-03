<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Server;

use Lyxvo\Server\Frame;
use Lyxvo\Server\Worker;
use Lyxvo\Tests\TestCase;

final class WorkerTest extends TestCase
{
    public function testServesRequestsOverFrames(): void
    {
        $in = fopen('php://memory', 'w+b');
        $out = fopen('php://memory', 'w+b');
        self::assertIsResource($in);
        self::assertIsResource($out);
        foreach ([['GET', '/orders/9', ''], ['GET', '/orders/echo', '']] as [$method, $path, $body]) {
            Frame::write($in, json_encode(['method' => $method, 'path' => $path, 'query' => '', 'headers' => [['host', 'localhost']], 'remote_addr' => '127.0.0.1:1'], JSON_THROW_ON_ERROR));
            Frame::write($in, $body);
        }
        rewind($in);

        $prev = ini_get('display_errors');
        self::assertSame(0, new Worker(self::app(), $in, $out)->run());
        ini_set('display_errors', (string) $prev);

        rewind($out);
        $ready = json_decode((string) Frame::read($out, Frame::MAX_META), true);
        self::assertTrue($ready['ready']);
        self::assertSame(PHP_VERSION, $ready['php']);

        $meta = json_decode((string) Frame::read($out, Frame::MAX_META), true);
        self::assertSame(200, $meta['status']);
        self::assertSame('{"id":9,"type":"int"}', Frame::read($out, Frame::MAX_BODY));

        Frame::read($out, Frame::MAX_META);
        self::assertSame('printed returned', Frame::read($out, Frame::MAX_BODY), 'echo output is kept');
        self::assertNull(Frame::read($out, Frame::MAX_META));
    }

    public function testOversizedFrameIsRefused(): void
    {
        $s = fopen('php://memory', 'w+b');
        self::assertIsResource($s);
        Frame::write($s, str_repeat('x', 100));
        rewind($s);
        $this->expectException(\RuntimeException::class);
        Frame::read($s, 10);
    }
}
