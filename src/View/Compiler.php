<?php

declare(strict_types=1);

namespace Lyxvo\View;

/**
 * Compiles Lyxvo View templates (`.lyxvo`) to plain PHP.
 *
 *   {{ $expr }}                 print, HTML-escaped
 *   {{ raw($html) }}            print trusted HTML (Html objects are not escaped)
 *   {# comment #}               removed
 *   {% if $a %} {% elseif $b %} {% else %} {% endif %}
 *   {% for $items as $item %} {% empty %} {% endfor %}   ({% empty %} is optional)
 *   {% layout 'layouts/app' %}  inherit a layout
 *   {% block content %}…{% endblock %}   define or override a block
 *   {% include 'partials/nav' %} or {% include 'card', ['item' => $item] %}
 *   {% php %} … {% endphp %}    plain PHP (use sparingly)
 *
 * Expressions are PHP expressions; templates are trusted code written by
 * the developer, never by users.
 */
final class Compiler
{
    public function compile(string $source, string $name): string
    {
        $source = (string) preg_replace('/\{#.*?#\}/s', '', $source);
        $hasLayout = preg_match('/\{%\s*layout\s/', $source) === 1;
        $stack = [];

        $out = preg_replace_callback(
            '/\{\{(.+?)\}\}|\{%\s*(.+?)\s*%\}/s',
            function (array $m) use (&$stack, $hasLayout, $name): string {
                if ($m[1] !== '') {
                    $expr = trim($m[1]);
                    if ($expr === '') {
                        throw new ViewException("Empty {{ }} in {$name}.");
                    }
                    if (preg_match('/^raw\((.*)\)$/sD', $expr, $raw) === 1) {
                        return '<?php echo $__view->raw(' . $raw[1] . '); ?>';
                    }
                    return '<?php echo $__view->escape(' . $expr . '); ?>';
                }
                return $this->tag(trim($m[2]), $stack, $hasLayout, $name);
            },
            $source,
        );
        if ($out === null) {
            throw new ViewException("Cannot compile {$name}: " . preg_last_error_msg());
        }
        if ($stack !== []) {
            throw new ViewException("Unclosed {% " . end($stack) . " %} in {$name}.");
        }
        $header = "<?php /* Compiled from {$name} by Lyxvo View. Do not edit. */ ?>\n";
        return $header . $out;
    }

    /** @param list<string> $stack */
    private function tag(string $tag, array &$stack, bool $hasLayout, string $name): string
    {
        [$word, $rest] = array_pad(preg_split('/\s+/', $tag, 2) ?: [], 2, '');
        $rest = trim($rest);
        $open = function (string $kind) use (&$stack): void {
            $stack[] = $kind;
        };
        $close = function (string $kind) use (&$stack, $name): void {
            $top = array_pop($stack);
            if ($top !== $kind) {
                throw new ViewException("{% end{$kind} %} without a matching {% {$kind} %} in {$name}.");
            }
        };

        switch ($word) {
            case 'if':
                $open('if');
                return '<?php if (' . $this->expr($rest, 'if', $name) . '): ?>';
            case 'elseif':
                $this->expectTop($stack, 'if', 'elseif', $name);
                return '<?php elseif (' . $this->expr($rest, 'elseif', $name) . '): ?>';
            case 'else':
                $this->expectTop($stack, 'if', 'else', $name);
                return '<?php else: ?>';
            case 'endif':
                $close('if');
                return '<?php endif; ?>';
            case 'for':
                if (preg_match('/^(.+?)\s+as\s+(.+)$/s', $rest, $m) !== 1) {
                    throw new ViewException("Use {% for \$items as \$item %} in {$name}.");
                }
                $open('for');
                return '<?php $__loop[] = false; foreach (' . $m[1] . ' as ' . $m[2] . '): $__loop[array_key_last($__loop)] = true; ?>';
            case 'empty':
                $this->expectTop($stack, 'for', 'empty', $name);
                array_pop($stack);
                $stack[] = 'for-empty';
                return '<?php endforeach; if (!array_pop($__loop)): ?>';
            case 'endfor':
                $top = array_pop($stack);
                if ($top === 'for') {
                    return '<?php endforeach; array_pop($__loop); ?>';
                }
                if ($top === 'for-empty') {
                    return '<?php endif; ?>';
                }
                throw new ViewException("{% endfor %} without a matching {% for %} in {$name}.");
            case 'layout':
                return '<?php $__view->extend(' . $this->expr($rest, 'layout', $name) . '); ?>';
            case 'block':
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/D', $rest) !== 1) {
                    throw new ViewException("Invalid block name \"{$rest}\" in {$name}.");
                }
                $open('block');
                return '<?php $__view->startBlock(' . var_export($rest, true) . '); ?>';
            case 'endblock':
                $close('block');
                return '<?php $__view->endBlock(' . ($hasLayout ? 'false' : 'true') . '); ?>';
            case 'include':
                return '<?php echo $__view->include(' . $this->expr($rest, 'include', $name) . '); ?>';
            case 'php':
                $open('php');
                return '<?php ';
            case 'endphp':
                $close('php');
                return ' ?>';
            default:
                throw new ViewException("Unknown tag {% {$word} %} in {$name}.");
        }
    }

    /** @param list<string> $stack */
    private function expectTop(array $stack, string $kind, string $tag, string $name): void
    {
        if (end($stack) !== $kind) {
            throw new ViewException("{% {$tag} %} outside {% {$kind} %} in {$name}.");
        }
    }

    private function expr(string $expr, string $tag, string $name): string
    {
        if ($expr === '') {
            throw new ViewException("{% {$tag} %} needs an expression in {$name}.");
        }
        return $expr;
    }
}
