<?php

// Signatures of Lyxvo Native (crates/lyxvo-native) for static analysis.

namespace Lyxvo\Native {
    final class Router
    {
        public function __construct() {}

        /** @throws \Exception on an invalid or duplicate pattern */
        public function add(string $method, string $pattern, int $id): void {}

        /**
         * @return array{status: 200, id: int, params: array<string, string>}|array{status: 405, allowed: list<string>}|array{status: 404}
         */
        public function find(string $method, string $path): array {}

        public function count(): int {}
    }
}

namespace {
    function lyxvo_native_version(): string {}
}
