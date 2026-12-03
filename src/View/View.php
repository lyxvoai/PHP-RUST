<?php

declare(strict_types=1);

namespace Lyxvo\View;

use Lyxvo\Http\Response;

/**
 * Lyxvo View: renders `.lyxvo` templates from `resources/views`.
 *
 *     #[Get('/')]
 *     public function home(View $view): Response
 *     {
 *         return $view->response('home', ['name' => 'Lyxvo']);
 *     }
 *
 * Templates compile to PHP once and are cached in `bootstrap/cache/views`.
 * In debug mode a changed template is recompiled automatically.
 */
final class View
{
    public const string EXTENSION = '.lyxvo';

    /** @var array<string, mixed> */
    private array $shared = [];

    public function __construct(
        private readonly string $viewsPath,
        private readonly string $cachePath,
        private readonly bool $checkForChanges = true,
        private readonly Compiler $compiler = new Compiler(),
    ) {
    }

    /** Data available to every template (app name, current year, …). */
    public function share(string $key, mixed $value): void
    {
        self::assertKey($key);
        $this->shared[$key] = $value;
    }

    /** @param array<string, mixed> $data */
    public function render(string $name, array $data = []): string
    {
        return new Renderer($this)->render($name, [...$this->shared, ...$data]);
    }

    /** @param array<string, mixed> $data */
    public function response(string $name, array $data = [], int $status = 200): Response
    {
        return Response::html($this->render($name, $data), $status);
    }

    public function exists(string $name): bool
    {
        return is_file($this->sourcePath($name));
    }

    /** @internal Path of the compiled PHP file, compiling when needed. */
    public function compiled(string $name): string
    {
        $source = $this->sourcePath($name);
        if (!is_file($source)) {
            throw new ViewException("View \"{$name}\" not found (looked for {$source}).");
        }
        $target = rtrim($this->cachePath, '/') . '/' . sha1($source) . '.php';
        if (is_file($target) && (!$this->checkForChanges || filemtime($target) >= filemtime($source))) {
            return $target;
        }
        $php = $this->compiler->compile((string) file_get_contents($source), $name);
        if (!is_dir($this->cachePath) && !@mkdir($this->cachePath, 0o755, true) && !is_dir($this->cachePath)) {
            throw new ViewException("Cannot create the view cache directory {$this->cachePath}.");
        }
        $tmp = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
        file_put_contents($tmp, $php);
        rename($tmp, $target);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($target, true);
        }
        return $target;
    }

    /** Delete compiled templates. */
    public function clearCache(): int
    {
        $n = 0;
        foreach (glob(rtrim($this->cachePath, '/') . '/*.php') ?: [] as $file) {
            $n += (int) unlink($file);
        }
        return $n;
    }

    /** @internal */
    public static function assertKey(string $key): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1 || str_starts_with($key, '__')) {
            throw new ViewException("Invalid view variable name \"{$key}\".");
        }
    }

    private function sourcePath(string $name): string
    {
        if (preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#D', $name) !== 1) {
            throw new ViewException("Invalid view name \"{$name}\": use letters, digits, - and _ separated by /.");
        }
        return rtrim($this->viewsPath, '/') . '/' . $name . self::EXTENSION;
    }
}
