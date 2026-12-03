<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Lyxvo\Foundation\Application;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Routing\Attribute\Get;

final class HomeController
{
    #[Get('/', name: 'home')]
    public function index(): Response
    {
        return Response::html(<<<HTML
            <!doctype html>
            <html lang="en">
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Lyxvo</title>
            <body style="font-family:system-ui,sans-serif;max-width:640px;margin:15vh auto;padding:0 16px">
              <h1>Lyxvo is running</h1>
              <p>Edit <code>app/Http/Controllers/HomeController.php</code> to change this page.</p>
            </body>
            </html>
            HTML);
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
