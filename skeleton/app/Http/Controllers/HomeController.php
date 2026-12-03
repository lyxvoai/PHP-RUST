<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Lyxvo\Foundation\Application;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Routing\Attribute\Cache;
use Lyxvo\Routing\Attribute\Get;
use Lyxvo\View\View;

final class HomeController
{
    /** Same page for every visitor: Lyxvo Server serves it from memory for 60 seconds. */
    #[Get('/', name: 'home')]
    #[Cache(ttl: 60, tags: ['home'])]
    public function index(View $view): Response
    {
        return $view->response('home', [
            'title' => 'Lyxvo is running',
            'links' => ['Health check' => '/health', 'Say hello' => '/hello/world'],
        ]);
    }

    /** @return array<string, mixed> */
    #[Get('/health', name: 'health')]
    public function health(Request $request): array
    {
        return ['ok' => true, 'lyxvo' => Application::VERSION, 'php' => PHP_VERSION];
    }

    /** @return array<string, string> */
    #[Get('/hello/{name}', name: 'hello')]
    public function hello(string $name): array
    {
        return ['message' => "Hello, {$name}!"];
    }
}
