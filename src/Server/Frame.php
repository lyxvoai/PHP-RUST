<?php

declare(strict_types=1);

namespace Lyxvo\Server;

/**
 * Length-prefixed frames shared with Lyxvo Server:
 * `[u32 big-endian length][bytes]`. See docs/PROTOCOL.md.
 */
final class Frame
{
    public const int MAX_META = 4 * 1024 * 1024;
    public const int MAX_BODY = 512 * 1024 * 1024;

    /**
     * @param resource $stream
     * @return string|null null at end of stream (the server closed the pipe)
     */
    public static function read($stream, int $max): ?string
    {
        $head = self::readExact($stream, 4, allowEof: true);
        if ($head === null) {
            return null;
        }
        $unpacked = unpack('N', $head);
        $len = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : throw new \RuntimeException('Malformed frame header.');
        if ($len > $max) {
            throw new \RuntimeException("Frame of {$len} bytes exceeds the limit of {$max}.");
        }
        return $len === 0 ? '' : self::readExact($stream, $len, allowEof: false);
    }

    /** @param resource $stream */
    public static function write($stream, string $data): void
    {
        self::writeAll($stream, pack('N', strlen($data)) . $data);
    }

    /**
     * Several frames in one write (one system call, one wake-up on the other side).
     *
     * @param resource $stream
     */
    public static function writeMany($stream, string ...$frames): void
    {
        $out = '';
        foreach ($frames as $data) {
            $out .= pack('N', strlen($data)) . $data;
        }
        self::writeAll($stream, $out);
    }

    /** @param resource $stream */
    private static function readExact($stream, int $len, bool $allowEof): ?string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = fread($stream, max(1, $len - strlen($buf)));
            if ($chunk === false || ($chunk === '' && feof($stream))) {
                if ($buf === '' && $allowEof) {
                    return null;
                }
                throw new \RuntimeException('Connection to Lyxvo Server closed mid-frame.');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /** @param resource $stream */
    private static function writeAll($stream, string $data): void
    {
        $offset = 0;
        $total = strlen($data);
        while ($offset < $total) {
            $n = fwrite($stream, substr($data, $offset, 1 << 20));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('Cannot write to Lyxvo Server.');
            }
            $offset += $n;
        }
        fflush($stream);
    }
}
