<?php

declare(strict_types=1);

namespace Lyxvo\Session;

/** Where session data lives between requests. */
interface SessionStore
{
    /** @return array<string, mixed>|null null when missing or expired */
    public function read(string $id): ?array;

    /** @param array<string, mixed> $data */
    public function write(string $id, array $data, int $lifetime): void;

    public function destroy(string $id): void;

    /** Remove expired sessions; returns how many. */
    public function gc(): int;
}
