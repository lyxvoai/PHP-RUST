<?php

declare(strict_types=1);

namespace Lyxvo\Tests;

use Lyxvo\Foundation\Application;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    public const string SKELETON = __DIR__ . '/../skeleton';

    /** @param array<string, mixed> $overrides */
    protected static function app(array $overrides = []): Application
    {
        return Application::boot(self::SKELETON, [
            'app.env' => 'testing',
            'app.debug' => false,
            'app.controllers' => [
                'App\\Http\\Controllers' => 'app/Http/Controllers',
                'Lyxvo\\Tests\\Fixtures\\Controllers' => __DIR__ . '/Fixtures/Controllers',
            ],
            ...$overrides,
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    protected static function call(Application $app, string $method, string $path, array $headers = [], string $body = '', array $query = []): Response
    {
        return $app->handle(new Request($method, $path, $query, ['host' => 'localhost', ...$headers], $body));
    }

    /** @return array<string, mixed> */
    protected static function json(Response $r): array
    {
        return json_decode($r->body, true, flags: JSON_THROW_ON_ERROR);
    }
}
