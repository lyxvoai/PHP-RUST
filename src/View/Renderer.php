<?php

declare(strict_types=1);

namespace Lyxvo\View;

/**
 * @internal One render of a template and its layouts. Exposed to compiled
 * templates as `$__view`.
 */
final class Renderer
{
    /** @var array<string, string> block name => HTML (the most specific wins) */
    private array $blocks = [];

    /** @var list<string> */
    private array $open = [];

    private ?string $layout = null;

    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly View $view)
    {
    }

    /** @param array<string, mixed> $data */
    public function render(string $name, array $data): string
    {
        foreach (array_keys($data) as $key) {
            View::assertKey((string) $key);
        }
        $this->data = $data;
        $html = $this->evaluate($name);
        $seen = [$name => true];
        while ($this->layout !== null) {
            $layout = $this->layout;
            if (isset($seen[$layout])) {
                throw new ViewException("Layout loop: {$layout} extends itself.");
            }
            $seen[$layout] = true;
            $this->layout = null;
            $html = $this->evaluate($layout);
        }
        return $html;
    }

    public function escape(mixed $value): string
    {
        return match (true) {
            $value instanceof Html => $value->html,
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value), $value instanceof \Stringable => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $value instanceof \BackedEnum => htmlspecialchars((string) $value->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            default => throw new ViewException('Cannot print a value of type ' . get_debug_type($value) . '.'),
        };
    }

    public function raw(mixed $value): string
    {
        return $value instanceof Html ? $value->html : (is_scalar($value) || $value instanceof \Stringable ? (string) $value : $this->escape($value));
    }

    public function extend(string $layout): void
    {
        $this->layout = $layout;
    }

    public function startBlock(string $name): void
    {
        $this->open[] = $name;
        ob_start();
    }

    public function endBlock(bool $print): void
    {
        $content = (string) ob_get_clean();
        $name = array_pop($this->open) ?? throw new ViewException('endblock without block.');
        $this->blocks[$name] ??= $content;
        if ($print || $this->open !== []) { // nested blocks always print into their parent
            echo $this->blocks[$name];
        }
    }

    /** @param array<string, mixed> $data */
    public function include(string $name, array $data = []): string
    {
        return new self($this->view)->render($name, [...$this->data, ...$data]);
    }

    private function evaluate(string $name): string
    {
        $file = $this->view->compiled($name);
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__data, Renderer $__view): void {
                extract($__data, EXTR_SKIP);
                $__loop = [];
                require $__file;
            })($file, $this->data, $this);
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
        return (string) ob_get_clean();
    }
}
